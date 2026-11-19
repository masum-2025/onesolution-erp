<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Events\BundleMoved;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Bundle;
use Modules\FactoryErp\Models\BundleMove;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Stage;

/**
 * A bundle scanned at a stage of its order. It starts at the cutting stage
 * and goes forward: the next stage only, or any later one where the company
 * lets stages be skipped (rule factory_erp.bundle_stage_order), each stage
 * once. The scan writes the pieces where the stage counts them: sewing
 * output at the sew stage (a line is needed), a stage move at a stage
 * nothing else reports into, nothing at a stage that counts elsewhere
 * (finished goods are received in the store). Rejects come off the
 * bundle's pieces. Offline too: the op id makes a scan count once.
 */
class BundleMoves
{
    public function __construct(
        private Floor $floor,
        private Bundles $bundles,
        private StageWip $wip,
        private StageMoves $stageMoves,
        private Outputs $outputs,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** The bundle with that code at the unit (or a unit below it), and its order. */
    public function find(Organization $company, Organization $unit, string $code): array
    {
        $bundle = $this->bundles->byCode($company, $code) ?? throw FactoryException::notFound('bundle');
        $order = $this->floor->query(Order::class, $company)->whereKey($bundle->order_id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('bundle');

        return [$bundle, $order];
    }

    /** @return Collection<int, BundleMove> Where a bundle went, first scan first. */
    public function trail(Organization $company, Bundle $bundle): Collection
    {
        return $this->floor->query(BundleMove::class, $company)->where('bundle_id', $bundle->getKey())->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * The stage a bundle is at now (its last scan; the cutting stage before any) and the stages it may go to next.
     *
     * @param  Collection<int, Stage>  $stages
     * @return array{at: Stage|null, next: list<Stage>}
     */
    public function position(Organization $company, Organization $unit, Bundle $bundle, Collection $stages): array
    {
        $stages = $stages->values();
        $at = $bundle->stage_id !== null ? $stages->search(fn (Stage $stage) => $stage->getKey() === $bundle->stage_id)
            : $stages->search(fn (Stage $stage) => $stage->counts_as === 'cut');
        $at = $at === false ? -1 : $at;
        $strict = (string) $this->rules->get('factory_erp.bundle_stage_order', $this->contexts->forOrganization($unit)) === 'strict';
        $next = [];
        // Skipping passes the pieces through untouched, so a stage that keeps its own records (sewing) is never skipped.
        foreach ($stages->slice($at + 1)->filter(fn (Stage $stage) => $stage->counts_as !== 'cut') as $stage) {
            $next[] = $stage;
            if ($strict || ! StageWip::takesMoves($stage)) {
                break;
            }
        }

        return ['at' => $at >= 0 ? $stages[$at] : null, 'next' => $next];
    }

    /** Pieces a bundle carries now: what its last scan passed as good (all of it before any scan). */
    public function pieces(Organization $company, Bundle $bundle): int
    {
        if ($bundle->stage_id === null) {
            return $bundle->quantity;
        }

        return (int) ($this->floor->query(BundleMove::class, $company)->where('bundle_id', $bundle->getKey())->where('stage_id', $bundle->stage_id)->value('good') ?? $bundle->quantity);
    }

    /**
     * @param  array<string, mixed>  $data  code, stage_id, line_id?, rejects?, hour?, op_id? (checked by BundleMoveRequest or the offline sync).
     */
    public function scan(Organization $company, Organization $unit, array $data, User $actor): BundleMove
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(BundleMove::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        [$bundle, $order] = $this->find($company, $unit, (string) $data['code']);
        $stages = $this->wip->stages($company, $order)->values();
        $stage = $this->stageMoves->stageOf($company, $order, (string) $data['stage_id']);
        if ($stage->counts_as === 'cut') {
            throw FactoryException::notScannable();
        }
        $rejects = (int) ($data['rejects'] ?? 0);
        if ($stage->counts_as === 'sew' && ($data['line_id'] ?? null) === null) {
            throw FactoryException::lineNeeded();
        }

        $move = $this->floor->transaction($company, function () use ($company, $unit, $bundle, $order, $stages, $stage, $rejects, $data, $actor) {
            $bundle = $this->floor->query(Bundle::class, $company)->whereKey($bundle->getKey())->lockForUpdate()->firstOrFail();
            if ($bundle->voided_at !== null) {
                throw FactoryException::bundleVoided();
            }
            $position = $this->position($company, $unit, $bundle, $stages);
            $index = $stages->search(fn (Stage $one) => $one->getKey() === $stage->getKey());
            $atIndex = $position['at'] === null ? -1 : $stages->search(fn (Stage $one) => $one->getKey() === $position['at']->getKey());
            if ($index <= $atIndex) {
                throw FactoryException::bundlePassed($stage->textIn('name'));
            }
            if (! collect($position['next'])->contains(fn (Stage $one) => $one->getKey() === $stage->getKey())) {
                throw FactoryException::bundleSkips($position['next'][0]->textIn('name'));
            }
            $pieces = $this->pieces($company, $bundle);
            if ($rejects > $pieces) {
                throw FactoryException::bundleRejects($pieces);
            }
            // Stages skipped on the way: the pieces pass through them untouched.
            foreach ($stages->slice($atIndex + 1, $index - $atIndex - 1) as $skipped) {
                if ($skipped->counts_as !== 'cut') {
                    $this->stageMoves->record($company, $unit, [
                        'order_id' => $order->getKey(), 'stage_id' => $skipped->getKey(), 'skipped' => true,
                        // The scan's own op id (checked above) keeps these to once.
                        'lines' => [['variant_key' => $bundle->variant_key, 'good' => $pieces, 'rejects' => 0]],
                    ], $actor);
                }
            }
            $good = $pieces - $rejects;
            $lines = [['variant_key' => $bundle->variant_key, 'good' => $good, 'rejects' => $rejects]];
            $written = ['stage_move_id' => null, 'output_id' => null];
            if ($stage->counts_as === 'sew') {
                $byHour = (string) $this->rules->get('factory_erp.output_by', $this->contexts->forOrganization($unit)) === 'hour';
                $hour = $byHour ? ($data['hour'] ?? (int) CarbonImmutable::now()->setTimezone($this->floor->timezone($company))->format('G')) : null;
                $written['output_id'] = $this->outputs->record($company, $unit, [
                    'line_id' => $data['line_id'], 'order_id' => $order->getKey(), 'hour' => $hour, 'lines' => $lines, 'op_id' => $data['op_id'] ?? null,
                ], $actor)->getKey();
            } elseif (StageWip::takesMoves($stage)) {
                $written['stage_move_id'] = $this->stageMoves->record($company, $unit, [
                    'order_id' => $order->getKey(), 'stage_id' => $stage->getKey(), 'line_id' => $data['line_id'] ?? null, 'hour' => $data['hour'] ?? null,
                    'lines' => $lines, 'op_id' => $data['op_id'] ?? null,
                ], $actor)[0]->getKey();
            }
            $move = $this->floor->query(BundleMove::class, $company)->create([
                'organization_id' => $company->getKey(), 'bundle_id' => $bundle->getKey(), 'order_id' => $order->getKey(),
                'stage_id' => $stage->getKey(), 'from_stage_id' => $bundle->stage_id, 'line_id' => $data['line_id'] ?? null,
                'good' => $good, 'rejects' => $rejects, ...$written, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $bundle->forceFill(['stage_id' => $stage->getKey(), 'moved_at' => now(), 'version' => $bundle->version + 1])->save();

            return $move;
        });
        BundleMoved::dispatch($company->getKey(), $bundle->getKey(), $order->getKey(), $stage->getKey(), $move->good, $move->rejects);

        return $move;
    }

    /**
     * Bundles lying at a stage longer than the rule allows (factory_erp.wip_idle_warn_days), per order and stage.
     *
     * @param  list<string>  $orderIds
     * @return array<string, array<string, int>> order id → stage id → bundles
     */
    public function idle(Organization $company, Organization $unit, array $orderIds): array
    {
        $days = (int) $this->rules->get('factory_erp.wip_idle_warn_days', $this->contexts->forOrganization($unit));
        $idle = [];
        $rows = $this->floor->query(Bundle::class, $company)->whereIn('order_id', $orderIds)->whereNull('voided_at')->whereNotNull('stage_id')
            ->where('moved_at', '<', now()->subDays($days))->get(['order_id', 'stage_id']);
        foreach ($rows as $row) {
            $idle[$row->order_id][$row->stage_id] = ($idle[$row->order_id][$row->stage_id] ?? 0) + 1;
        }

        return $idle;
    }
}
