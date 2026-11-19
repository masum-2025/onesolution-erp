<?php

namespace Modules\FactoryErp\Services;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\StageMove;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * Where an order's pieces are along its style's stages, per variant:
 *
 *     in   = good pieces of the stage before (the first stage: the order
 *            quantity, plus the over-cut allowance)
 *     good, rejects = what finished the stage
 *     wip  = in − good − rejects (never below 0: a stage may be skipped)
 *
 * A stage's own numbers come from the step that reports into it (cut =
 * lays, sew = sewing output, receive = finished goods received), or from
 * stage moves for every other stage (wash, print, assemble …).
 */
class StageWip
{
    /** Steps that keep their own records; stage moves are written for every other stage. */
    public const OWN_RECORDS = ['cut', 'sew', 'receive'];

    public function __construct(
        private Floor $floor,
        private Progress $progress,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return Collection<int, Stage> The order's stages in their order (none when its style has no template). */
    public function stages(Organization $company, Order $order): Collection
    {
        $templateId = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->value('stage_template_id');

        return $templateId === null ? collect()
            : $this->floor->query(Stage::class, $company)->where('stage_template_id', $templateId)->orderBy('sort_order')->get();
    }

    /** Pieces written by stage moves can be written at this stage (no other step reports into it). */
    public static function takesMoves(Stage $stage): bool
    {
        return ! in_array($stage->counts_as, self::OWN_RECORDS, true);
    }

    /**
     * @return array{stages: list<array<string, mixed>>, variants: list<string>}
     */
    public function of(Organization $company, Order $order): array
    {
        $stages = $this->stages($company, $order);
        $progress = $this->progress->of($company, $order);
        $moves = $this->floor->query(StageMove::class, $company)->where('order_id', $order->getKey())->whereNull('voided_at')
            ->get(['stage_id', 'variant_key', 'good', 'rejects'])->groupBy('stage_id');
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->first();
        $keys = array_map('strval', array_keys($progress));
        $keys = $style !== null ? VariantKey::sort($style, $keys) : $keys;
        $overCut = (int) $this->rules->get('factory_erp.over_cut_bp', $this->contexts->forOrganization($company));

        $rows = [];
        $before = null;
        foreach ($stages as $stage) {
            $done = [];
            foreach ($keys as $key) {
                $done[$key] = match ($stage->counts_as) {
                    'cut' => ['good' => $progress[$key]['cut'], 'rejects' => 0],
                    'sew' => ['good' => $progress[$key]['good'], 'rejects' => $progress[$key]['rejects']],
                    'receive' => ['good' => $progress[$key]['received'], 'rejects' => 0],
                    default => ['good' => 0, 'rejects' => 0],
                };
            }
            if (self::takesMoves($stage)) {
                foreach ($moves[$stage->getKey()] ?? [] as $move) {
                    $done[$move->variant_key] ??= ['good' => 0, 'rejects' => 0];
                    $done[$move->variant_key]['good'] += $move->good;
                    $done[$move->variant_key]['rejects'] += $move->rejects;
                }
            }
            $cells = [];
            foreach ($done as $key => $cell) {
                $in = $before === null ? intdiv(($progress[$key]['ordered'] ?? 0) * (10000 + $overCut), 10000) : ($before[$key]['good'] ?? 0);
                $cells[$key] = ['in' => $in, ...$cell, 'wip' => max(0, $in - $cell['good'] - $cell['rejects'])];
            }
            $rows[] = [
                'id' => $stage->getKey(), 'code' => $stage->code, 'name' => $stage->textIn('name'), 'counts_as' => $stage->counts_as,
                'is_qc_point' => $stage->is_qc_point, 'takes_moves' => self::takesMoves($stage),
                'cells' => $cells,
                'totals' => array_reduce($cells, fn (array $sum, array $cell) => [
                    'in' => $sum['in'] + $cell['in'], 'good' => $sum['good'] + $cell['good'], 'rejects' => $sum['rejects'] + $cell['rejects'], 'wip' => $sum['wip'] + $cell['wip'],
                ], ['in' => 0, 'good' => 0, 'rejects' => 0, 'wip' => 0]),
            ];
            $before = $cells;
        }

        return ['stages' => $rows, 'variants' => array_values(array_unique([...$keys, ...array_keys($before ?? [])]))];
    }

    /**
     * Pieces of each variant a stage can still take (in − good − rejects).
     *
     * @return array<string, int>
     */
    public function left(Organization $company, Order $order, Stage $stage): array
    {
        foreach ($this->of($company, $order)['stages'] as $row) {
            if ($row['id'] === $stage->getKey()) {
                return array_map(fn (array $cell) => $cell['in'] - $cell['good'] - $cell['rejects'], $row['cells']);
            }
        }

        return [];
    }
}
