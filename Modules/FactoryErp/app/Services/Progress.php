<?php

namespace Modules\FactoryErp\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\OutputLine;
use Modules\FactoryErp\Models\ReceiptLine;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\Style;

/**
 * Where an order's pieces are, per variant: ordered, cut (lays
 * not voided), sewn good and rejected (output not voided), and received
 * into the store as finished goods. Each stage is limited by the one
 * before it: good + rejects never above cut, received never above good.
 *
 * A product whose stages have no cutting (a plastic, food or any "make and
 * pack" factory) starts from the order itself: its "cut" is the quantity
 * ordered, so making is limited by the order, not by lays it never has.
 */
class Progress
{
    public function __construct(private Floor $floor, private Cuttings $cuttings) {}

    /**
     * @return array<string, array{ordered: int, cut: int, good: int, rejects: int, received: int}> keyed by variant key
     */
    public function of(Organization $company, Order $order): array
    {
        $cells = [];
        $add = function (string $key, string $stage, int $value) use (&$cells) {
            $cells[$key] ??= ['ordered' => 0, 'cut' => 0, 'good' => 0, 'rejects' => 0, 'received' => 0];
            $cells[$key][$stage] += $value;
        };
        foreach ($this->floor->query(OrderLine::class, $company)->where('order_id', $order->getKey())->get() as $line) {
            $add($line->variant_key, 'ordered', $line->quantity);
        }
        if ($this->cuts($company, $order)) {
            foreach ($this->cuttings->cut($company, $order) as $key => $quantity) {
                $add((string) $key, 'cut', $quantity);
            }
        } else {
            foreach ($cells as $key => $cell) {
                $add((string) $key, 'cut', $cell['ordered']);
            }
        }
        $sewn = $this->floor->query(OutputLine::class, $company)->where('fac_output_lines.order_id', $order->getKey())
            ->join('fac_outputs', 'fac_outputs.id', '=', 'fac_output_lines.output_id')->whereNull('fac_outputs.voided_at')
            ->get(['fac_output_lines.variant_key', 'fac_output_lines.good', 'fac_output_lines.rejects']);
        foreach ($sewn as $line) {
            $add($line->variant_key, 'good', $line->good);
            $add($line->variant_key, 'rejects', $line->rejects);
        }
        foreach ($this->floor->query(ReceiptLine::class, $company)->where('order_id', $order->getKey())->get() as $line) {
            $add($line->variant_key, 'received', $line->quantity);
        }

        return $cells;
    }

    /**
     * Totals of every stage.
     *
     * @param  array<string, array<string, int>>  $cells
     * @return array{ordered: int, cut: int, good: int, rejects: int, received: int}
     */
    public static function totals(array $cells): array
    {
        $totals = ['ordered' => 0, 'cut' => 0, 'good' => 0, 'rejects' => 0, 'received' => 0];
        foreach ($cells as $cell) {
            foreach ($totals as $stage => $sum) {
                $totals[$stage] = $sum + $cell[$stage];
            }
        }

        return $totals;
    }

    /** The order's product is cut before it is made: it has no stage template (the cutting room's own way) or one with a cutting stage. */
    public function cuts(Organization $company, Order $order): bool
    {
        $templateId = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->value('stage_template_id');

        return $templateId === null
            || $this->floor->query(Stage::class, $company)->where('stage_template_id', $templateId)->where('counts_as', 'cut')->exists();
    }
}
