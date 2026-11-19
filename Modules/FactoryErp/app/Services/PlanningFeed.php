<?php

namespace Modules\FactoryErp\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\FactoryErp\Models\Line;
use Modules\FactoryErp\Models\Output;

/**
 * What production planning reads from the factory floor (its public
 * service; planning never reads fac_* tables): the lines (work centres) of
 * some units, and the good pieces each line made for each order per day
 * (outputs not voided).
 */
class PlanningFeed
{
    public function __construct(private Floor $floor) {}

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $ids
     * @return list<array{id: string, unit_id: string, code: string, name: string, machines: int, is_active: bool}>
     */
    public function lines(Organization $company, array $unitIds, ?array $ids = null, bool $activeOnly = false): array
    {
        return $this->floor->query(Line::class, $company)->whereIn('unit_id', $unitIds)
            ->when($ids !== null, fn ($query) => $query->whereKey($ids))
            ->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('code')->get()
            ->map(fn (Line $line) => [
                'id' => $line->getKey(), 'unit_id' => $line->unit_id, 'code' => $line->code, 'name' => $line->name,
                'machines' => (int) $line->machines, 'is_active' => (bool) $line->is_active,
            ])->values()->all();
    }

    /**
     * Good pieces per line, order and day between two days (both included).
     *
     * @param  list<string>  $lineIds
     * @param  list<string>|null  $orderIds
     * @return list<array{line_id: string, order_id: string, day: string, good: int}>
     */
    public function produced(Organization $company, array $lineIds, ?array $orderIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($lineIds === []) {
            return [];
        }

        return $this->floor->query(Output::class, $company)->whereIn('line_id', $lineIds)
            ->when($orderIds !== null, fn ($query) => $query->whereIn('order_id', $orderIds))
            ->whereNull('voided_at')
            ->whereBetween('worked_on', [$from->toDateString(), $to->toDateString()])
            ->get(['line_id', 'order_id', 'worked_on', 'good'])
            ->groupBy(fn (Output $output) => $output->line_id.'|'.$output->order_id.'|'.$output->worked_on->toDateString())
            ->map(function ($outputs) {
                $first = $outputs->first();

                return ['line_id' => $first->line_id, 'order_id' => $first->order_id, 'day' => $first->worked_on->toDateString(), 'good' => (int) $outputs->sum('good')];
            })->values()->all();
    }
}
