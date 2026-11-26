<?php

namespace Modules\FactoryErp\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Accounting\Services\Bills;
use Modules\FactoryErp\Models\DefectType;
use Modules\FactoryErp\Models\IncomingDefect;
use Modules\FactoryErp\Models\IncomingInspection;
use Modules\FactoryErp\Models\InlineCheck;
use Modules\FactoryErp\Models\InlineDefect;
use Modules\FactoryErp\Models\Inspection;
use Modules\FactoryErp\Models\InspectionDefect;
use Modules\FactoryErp\Models\Line;

/**
 * Quality reports for a period at the units (voided records left out):
 *
 * - Defect Pareto: defects by kind, most first, with each kind's share and
 *   the running share (the few kinds that make most defects). On the floor
 *   (end-line, stage and final inspections plus inline checks; by order or
 *   line) or on incoming material (by supplier).
 * - Supplier pass rate: incoming lots checked, passed, failed and rejected
 *   per supplier.
 * - DHU trend: end-line pieces checked, defects and DHU per line per day.
 *
 * Shares are basis points (10000 = 100%). Sums run in the database.
 */
class QualityReports
{
    public function __construct(private Floor $floor, private Bills $bills) {}

    /**
     * @param  list<string>  $units
     * @param  array{order_id?: string|null, line_id?: string|null, supplier_party_id?: string|null}  $filters
     * @return array{total: int, rows: list<array{defect_type_id: string, code: string|null, name: string|null, severity: string|null, count: int, share_bp: int, cumulative_bp: int}>}
     */
    public function pareto(Organization $company, array $units, CarbonImmutable $from, CarbonImmutable $to, string $place, array $filters): array
    {
        $totals = [];
        $add = function (Builder $defects, string $key, Builder $parents) use (&$totals) {
            foreach ($defects->whereIn($key, $parents->select('id'))->toBase()->select(['id', 'defect_type_id', 'count'])->lazyById(1000, 'id') as $row) {
                $totals[$row->defect_type_id] = ($totals[$row->defect_type_id] ?? 0) + (int) $row->count;
            }
        };
        if ($place === 'incoming') {
            $add($this->floor->query(IncomingDefect::class, $company), 'inspection_id', $this->incomingIn($company, $units, $from, $to)
                ->when(isset($filters['supplier_party_id']), fn ($query) => $query->where('supplier_party_id', $filters['supplier_party_id'])));
        } else {
            $add($this->floor->query(InspectionDefect::class, $company), 'inspection_id', $this->floor->query(Inspection::class, $company)->whereIn('unit_id', $units)->whereNull('voided_at')
                ->whereBetween('inspected_on', [$from->toDateString(), $to->toDateString()])
                ->when(isset($filters['order_id']), fn ($query) => $query->where('order_id', $filters['order_id']))
                ->when(isset($filters['line_id']), fn ($query) => $query->where('line_id', $filters['line_id'])));
            $add($this->floor->query(InlineDefect::class, $company), 'inline_check_id', $this->floor->query(InlineCheck::class, $company)->whereIn('unit_id', $units)->whereNull('voided_at')
                ->whereBetween('checked_on', [$from->toDateString(), $to->toDateString()])
                ->when(isset($filters['order_id']), fn ($query) => $query->where('order_id', $filters['order_id']))
                ->when(isset($filters['line_id']), fn ($query) => $query->where('line_id', $filters['line_id'])));
        }
        arsort($totals);
        $total = array_sum($totals);
        $types = $this->floor->query(DefectType::class, $company)->whereKey(array_keys($totals))->get()->keyBy('id');
        $rows = [];
        $running = 0;
        foreach ($totals as $typeId => $count) {
            $running += $count;
            $type = $types[$typeId] ?? null;
            $rows[] = ['defect_type_id' => (string) $typeId, 'code' => $type?->code, 'name' => $type?->textIn('name'), 'severity' => $type?->severity, 'count' => $count,
                'share_bp' => intdiv($count * 10000, max(1, $total)), 'cumulative_bp' => intdiv($running * 10000, max(1, $total))];
        }

        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * @param  list<string>  $units
     * @return list<array{supplier_party_id: string|null, name: string|null, lots: int, passed: int, failed: int, rejected: int, pass_rate_bp: int}>
     */
    public function suppliers(Organization $company, array $units, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $groups = $this->incomingIn($company, $units, $from, $to)->get(['supplier_party_id', 'result', 'decision'])->groupBy(fn ($row) => (string) $row->supplier_party_id);
        $ids = array_values(array_filter($groups->keys()->all()));
        $names = collect($ids === [] || ! $this->bills->available($company) ? [] : $this->bills->vendors($company, $ids))->pluck('name', 'id');

        return $groups->map(function ($lots, $id) use ($names) {
            $passed = $lots->where('result', 'pass')->count();

            return ['supplier_party_id' => $id === '' ? null : $id, 'name' => $id === '' ? null : ($names[$id] ?? null), 'lots' => $lots->count(), 'passed' => $passed,
                'failed' => $lots->count() - $passed, 'rejected' => $lots->where('decision', 'reject')->count(), 'pass_rate_bp' => intdiv($passed * 10000, max(1, $lots->count()))];
        })->sortBy([['pass_rate_bp', 'asc'], ['lots', 'desc']])->values()->all();
    }

    /**
     * @param  list<string>  $units
     * @return list<array{line_id: string, code: string|null, name: string|null, checked: int, defects: int, dhu_bp: int|null, days: list<array{date: string, checked: int, defects: int, dhu_bp: int|null}>}>
     */
    public function dhu(Organization $company, array $units, CarbonImmutable $from, CarbonImmutable $to, ?string $lineId): array
    {
        $rows = collect();
        $this->floor->query(Inspection::class, $company)->whereIn('unit_id', $units)->whereNull('voided_at')->where('kind', 'endline')
            ->whereBetween('inspected_on', [$from->toDateString(), $to->toDateString()])->when($lineId !== null, fn ($query) => $query->where('line_id', $lineId))
            ->toBase()->select(['id', 'line_id', 'inspected_on', 'checked', 'defects'])->lazyById(1000, 'id')
            ->each(function ($row) use ($rows) {
                $key = $row->line_id.'|'.substr((string) $row->inspected_on, 0, 10);
                $day = $rows->get($key) ?? (object) ['line_id' => $row->line_id, 'inspected_on' => substr((string) $row->inspected_on, 0, 10), 'checked' => 0, 'defects' => 0];
                $day->checked += (int) $row->checked;
                $day->defects += (int) $row->defects;
                $rows->put($key, $day);
            });
        $rows = $rows->values();
        $lines = $this->floor->query(Line::class, $company)->whereKey($rows->pluck('line_id')->unique()->values())->get()->keyBy('id');

        return $rows->groupBy('line_id')->map(function ($days, $id) use ($lines) {
            $checked = (int) $days->sum('checked');
            $defects = (int) $days->sum('defects');

            return ['line_id' => (string) $id, 'code' => $lines->get($id)?->code, 'name' => $lines->get($id)?->name, 'checked' => $checked, 'defects' => $defects, 'dhu_bp' => Quality::dhuBp($defects, $checked),
                'days' => $days->sortBy('inspected_on')->map(fn ($day) => ['date' => substr((string) $day->inspected_on, 0, 10), 'checked' => (int) $day->checked, 'defects' => (int) $day->defects,
                    'dhu_bp' => Quality::dhuBp((int) $day->defects, (int) $day->checked)])->values()->all()];
        })->sortBy('code')->values()->all();
    }

    /** @param  list<string>  $units */
    private function incomingIn(Organization $company, array $units, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $this->floor->query(IncomingInspection::class, $company)->whereIn('unit_id', $units)->whereNull('voided_at')
            ->whereBetween('inspected_on', [$from->toDateString(), $to->toDateString()]);
    }
}
