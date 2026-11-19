<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Events\StageMoved;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Line;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\StageMove;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * Pieces through a stage that no other step reports into (wash, print,
 * assemble …): good and rejects per variant, for an order in production.
 * A stage never takes more than came to it from the stage before. Written
 * from a phone on the floor, offline too: the op id makes an entry count
 * once. A wrong entry is voided with a reason, unless the stage after it
 * already took its pieces.
 */
class StageMoves
{
    public function __construct(
        private Floor $floor,
        private StageWip $wip,
        private AuditLogger $audit,
    ) {}

    /** @return list<string> The op id of each variant row of one entry ("op#000", "op#001" …). */
    public static function opIds(string $opId, int $rows): array
    {
        return array_map(fn (int $index) => $opId.'#'.str_pad((string) $index, 3, '0', STR_PAD_LEFT), range(0, max(0, $rows - 1)));
    }

    /** @return Collection<int, StageMove> An order's entries (newest first), or a day's at the unit. */
    public function list(Organization $company, Organization $unit, ?string $orderId, ?CarbonImmutable $day): Collection
    {
        return $this->floor->query(StageMove::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->when($orderId, fn ($query) => $query->where('order_id', $orderId))
            ->when($day, fn ($query) => $query->where('worked_on', $day->toDateString()))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(500)->get();
    }

    /**
     * @param  array<string, mixed>  $data  order_id, stage_id, line_id?, worked_on?, hour?, lines, op_id? (checked by StageMoveRequest or the offline sync).
     * @return list<StageMove> One entry per variant.
     */
    public function record(Organization $company, Organization $unit, array $data, User $actor): array
    {
        $units = $this->floor->subtreeIds($unit);
        $order = $this->floor->query(Order::class, $company)->whereKey($data['order_id'])->whereIn('unit_id', $units)->first()
            ?? throw FactoryException::notFound('order');
        $stage = $this->stageOf($company, $order, (string) $data['stage_id']);
        if (! StageWip::takesMoves($stage)) {
            throw FactoryException::stageCountsElsewhere((string) $stage->counts_as);
        }
        $line = null;
        if (($data['line_id'] ?? null) !== null) {
            $line = $this->floor->query(Line::class, $company)->whereKey($data['line_id'])->whereIn('unit_id', $units)->first();
            if ($line === null || ! $line->is_active) {
                throw FactoryException::lineOff();
            }
        }
        $on = $this->day($company, $data['worked_on'] ?? null);
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->firstOrFail();
        $cells = [];
        foreach ($data['lines'] as $cell) {
            // A key comes only from the server itself (a scanned bundle); people send the variant.
            $key = $cell['variant_key'] ?? VariantKey::of($style, $cell['variant'] ?? []);
            $cells[$key] ??= ['good' => 0, 'rejects' => 0];
            $cells[$key]['good'] += (int) ($cell['good'] ?? 0);
            $cells[$key]['rejects'] += (int) ($cell['rejects'] ?? 0);
        }
        $cells = array_filter($cells, fn (array $cell) => $cell['good'] + $cell['rejects'] > 0);
        if ($cells === []) {
            throw FactoryException::noPieces();
        }
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(StageMove::class, $company)->whereIn('op_id', self::opIds((string) $data['op_id'], count($cells)))->orderBy('op_id')->get();
            if ($done->isNotEmpty()) {
                return $done->all();
            }
        }

        $moves = $this->floor->transaction($company, function () use ($company, $order, $stage, $line, $data, $on, $cells, $actor) {
            // One entry at a time per order: what each stage holds is read and added together.
            $order = $this->floor->query(Order::class, $company)->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($order->status !== 'in_production') {
                throw FactoryException::wrongStatus();
            }
            $left = $this->wip->left($company, $order, $stage);
            foreach ($cells as $key => $cell) {
                if (($left[$key] ?? 0) < $cell['good'] + $cell['rejects']) {
                    throw FactoryException::overStageMove($stage->textIn('name'), (string) $key, $left[$key] ?? 0);
                }
            }
            $moves = [];
            // One op id for the whole entry: each variant's row carries it with its place.
            $opIds = ($data['op_id'] ?? null) === null ? [] : self::opIds((string) $data['op_id'], count($cells));
            foreach (array_keys($cells) as $index => $key) {
                $moves[] = $this->floor->query(StageMove::class, $company)->create([
                    'organization_id' => $company->getKey(), 'unit_id' => $line->unit_id ?? $order->unit_id, 'order_id' => $order->getKey(),
                    'stage_id' => $stage->getKey(), 'line_id' => $line?->getKey(), 'variant_key' => (string) $key,
                    'good' => $cells[$key]['good'], 'rejects' => $cells[$key]['rejects'], 'skipped' => (bool) ($data['skipped'] ?? false), 'worked_on' => $on->toDateString(), 'hour' => $data['hour'] ?? null,
                    'created_by' => $actor->getKey(), 'op_id' => $opIds[$index] ?? null,
                ]);
            }

            return $moves;
        });
        StageMoved::dispatch($company->getKey(), $order->getKey(), $stage->getKey(), $stage->code,
            array_sum(array_column($cells, 'good')), array_sum(array_column($cells, 'rejects')));

        return $moves;
    }

    /** A wrong entry stops counting, unless the stage after it already took its pieces. */
    public function void(Organization $company, StageMove $move, int $baseVersion, string $reason, User $actor): StageMove
    {
        return $this->floor->transaction($company, function () use ($company, $move, $baseVersion, $reason, $actor) {
            $order = $this->floor->query(Order::class, $company)->whereKey($move->order_id)->lockForUpdate()->firstOrFail();
            $move = $this->floor->query(StageMove::class, $company)->whereKey($move->getKey())->lockForUpdate()->firstOrFail();
            if ($move->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $move->version]);
            }
            if ($move->voided_at !== null || $order->status !== 'in_production') {
                throw FactoryException::wrongStatus();
            }
            $stages = $this->wip->stages($company, $order)->values();
            $at = $stages->search(fn (Stage $stage) => $stage->getKey() === $move->stage_id);
            $next = $at === false ? null : $stages->get($at + 1);
            if ($next !== null) {
                // The next stage keeps what it took covered by this stage's good pieces.
                $left = $this->wip->left($company, $order, $next)[$move->variant_key] ?? 0;
                if ($left < $move->good) {
                    throw FactoryException::overStageMove($next->textIn('name'), $move->variant_key, $left);
                }
            }
            $move->forceFill(['voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason, 'version' => $move->version + 1])->save();
            $this->audit->record('factory_erp.stage_move_voided', $move, old: ['good' => $move->good, 'rejects' => $move->rejects], new: ['voided' => true],
                reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $move;
        });
    }

    public function stageOf(Organization $company, Order $order, string $stageId): Stage
    {
        $stages = $this->wip->stages($company, $order);
        if ($stages->isEmpty()) {
            throw FactoryException::noStages();
        }

        return $stages->firstWhere('id', $stageId) ?? throw FactoryException::notFound('stage');
    }

    /** The day an entry is for: today at the company when left out, never in the future. */
    private function day(Organization $company, ?string $date): CarbonImmutable
    {
        $today = $this->floor->today($company);
        $on = $date !== null ? CarbonImmutable::parse($date, 'UTC') : $today;
        if ($on->greaterThan($today)) {
            throw FactoryException::futureDate('worked_on');
        }

        return $on;
    }
}
