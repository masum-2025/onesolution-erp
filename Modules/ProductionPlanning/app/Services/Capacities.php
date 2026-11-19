<?php

namespace Modules\ProductionPlanning\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Services\PlanningFeed;
use Modules\ProductionPlanning\Exceptions\PlanningException;
use Modules\ProductionPlanning\Models\CalendarDay;
use Modules\ProductionPlanning\Models\Capacity;

/**
 * What a line can do on a day, and the setup behind it.
 *
 * - Capacity rows: people, working minutes a day and efficiency from a day
 *   on; the newest row on or before a day wins. Without any row a line works
 *   by the factory's rules (factory_erp.shift_minutes and
 *   target_efficiency_bp at its unit) with one person per machine.
 * - Calendar days: closed, or other working minutes (a short day, overtime,
 *   work on a weekly day off), for one line or every line of a unit; a
 *   line's own day wins over its unit's.
 * - Weekly days off: rule production_planning.week_off_days at the line's
 *   unit (ISO days, 5 = Friday), unless a calendar day says otherwise.
 *
 * capacity = minutes × people × efficiency, in thousandths of standard
 * minutes. Every change is audited and works the line's plans out again.
 */
class Capacities
{
    public function __construct(
        private Planner $planner,
        private PlanningFeed $feed,
        private AuditLogger $audit,
    ) {}

    /**
     * A line of the company (any status), or 404.
     *
     * @return array{id: string, unit_id: string, code: string, name: string, machines: int, is_active: bool}
     */
    public function line(Organization $company, string $lineId): array
    {
        return $this->feed->lines($company, $this->planner->subtreeIds($company), [$lineId])[0] ?? throw PlanningException::notFound('line');
    }

    /**
     * The line's capacity on any day, as a function (rows, calendar and rules read once).
     *
     * @param  array{id: string, unit_id: string, machines: int}  $line
     * @return Closure(CarbonImmutable): int
     */
    public function forLine(Organization $company, array $line): Closure
    {
        $unit = $this->planner->unit($line['unit_id']);
        $rows = $this->planner->query(Capacity::class, $company)->where('line_id', $line['id'])->orderByDesc('effective_from')->get();
        $calendar = $this->planner->query(CalendarDay::class, $company)->where('unit_id', $line['unit_id'])
            ->where(fn ($query) => $query->whereNull('line_id')->orWhere('line_id', $line['id']))->get()
            ->sortBy(fn (CalendarDay $day) => $day->line_id === null ? 1 : 0)
            ->unique(fn (CalendarDay $day) => $day->day->toDateString())->keyBy(fn (CalendarDay $day) => $day->day->toDateString());
        $weekOff = array_map('intval', (array) $this->planner->rule('week_off_days', $unit));
        $shift = (int) $this->planner->factoryRule('shift_minutes', $unit);
        $efficiency = (int) $this->planner->factoryRule('target_efficiency_bp', $unit);
        $machines = (int) $line['machines'];

        return function (CarbonImmutable $day) use ($rows, $calendar, $weekOff, $shift, $efficiency, $machines): int {
            $row = $rows->first(fn (Capacity $capacity) => $capacity->effective_from->lte($day));
            $minutes = $row?->minutes_per_day ?? $shift;
            $special = $calendar[$day->toDateString()] ?? null;
            if ($special !== null) {
                $minutes = $special->kind === 'closed' ? 0 : (int) $special->minutes;
            } elseif (in_array($day->dayOfWeekIso, $weekOff, true)) {
                $minutes = 0;
            }

            return intdiv($minutes * ($row?->operators ?? $machines) * ($row?->efficiency_bp ?? $efficiency), 10);
        };
    }

    /**
     * @param  list<string>  $lineIds
     * @return Collection<int, Capacity>
     */
    public function rows(Organization $company, array $lineIds): Collection
    {
        return $this->planner->query(Capacity::class, $company)->whereIn('line_id', $lineIds)->orderBy('line_id')->orderByDesc('effective_from')->get();
    }

    /**
     * @param  list<string>  $unitIds
     * @return Collection<int, CalendarDay>
     */
    public function calendar(Organization $company, array $unitIds, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->planner->query(CalendarDay::class, $company)->whereIn('unit_id', $unitIds)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])->orderBy('day')->get();
    }

    /**
     * A capacity row of a line, new or changed; a line has one row per day.
     *
     * @param  array{id: string, unit_id: string, code: string}  $line
     * @param  array<string, mixed>  $data  Validated by CapacityRequest.
     */
    public function saveCapacity(Organization $company, array $line, ?Capacity $row, array $data, User $actor): Capacity
    {
        return $this->planner->transaction($company, function () use ($company, $line, $row, $data, $actor) {
            $old = [];
            if ($row !== null) {
                $row = $this->planner->locked($company, $row, (int) $data['base_version']);
                $old = $this->capacityValues($row);
                $row->version++;
            } else {
                $row = new Capacity(['organization_id' => $company->getKey(), 'unit_id' => $line['unit_id'], 'line_id' => $line['id'], 'version' => 1]);
            }
            $row->fill([...array_intersect_key($data, array_flip(['effective_from', 'operators', 'minutes_per_day', 'efficiency_bp', 'note'])), 'updated_by' => $actor->getKey()]);
            if ($this->planner->query(Capacity::class, $company)->where('line_id', $line['id'])->where('effective_from', $row->effective_from->toDateString())
                ->when($row->exists, fn ($query) => $query->whereKeyNot($row->getKey()))->exists()) {
                throw ValidationException::withMessages(['effective_from' => __('production_planning::production_planning.validation.capacity_day_used')]);
            }
            $row->save();
            $this->audit->record('production_planning.capacity_'.($old === [] ? 'created' : 'updated'), $row,
                old: $old, new: $this->capacityValues($row), actor: $actor, organizationId: $company->getKey());
            app(Plans::class)->reflow($company, $line['id'], false);

            return $row;
        });
    }

    public function removeCapacity(Organization $company, Capacity $row, int $baseVersion, User $actor): void
    {
        $this->planner->transaction($company, function () use ($company, $row, $baseVersion, $actor) {
            $row = $this->planner->locked($company, $row, $baseVersion);
            $this->audit->record('production_planning.capacity_removed', $row, old: $this->capacityValues($row), actor: $actor, organizationId: $company->getKey());
            $row->delete();
            app(Plans::class)->reflow($company, $row->line_id, false);
        });
    }

    /**
     * A calendar day of a unit (every line) or of one line, new or changed;
     * one per day for the unit and one per day for each line.
     *
     * @param  array<string, mixed>  $data  Validated by CalendarDayRequest.
     * @param  array{id: string, unit_id: string}|null  $line
     */
    public function saveDay(Organization $company, Organization $unit, ?array $line, ?CalendarDay $day, array $data, User $actor): CalendarDay
    {
        return $this->planner->transaction($company, function () use ($company, $unit, $line, $day, $data, $actor) {
            $old = [];
            if ($day !== null) {
                $day = $this->planner->locked($company, $day, (int) $data['base_version']);
                $old = $this->dayValues($day);
                $day->version++;
            } else {
                $day = new CalendarDay(['organization_id' => $company->getKey(), 'unit_id' => $line['unit_id'] ?? $unit->getKey(), 'line_id' => $line['id'] ?? null, 'version' => 1]);
            }
            $day->fill([...array_intersect_key($data, array_flip(['day', 'kind', 'minutes', 'note'])), 'updated_by' => $actor->getKey()]);
            if ($day->kind === 'closed') {
                $day->minutes = null;
            } elseif ($day->minutes === null) {
                throw ValidationException::withMessages(['minutes' => __('production_planning::production_planning.validation.minutes_needed')]);
            }
            if ($this->planner->query(CalendarDay::class, $company)->where('unit_id', $day->unit_id)->where('day', $day->day->toDateString())
                ->where(fn ($query) => $day->line_id === null ? $query->whereNull('line_id') : $query->where('line_id', $day->line_id))
                ->when($day->exists, fn ($query) => $query->whereKeyNot($day->getKey()))->exists()) {
                throw PlanningException::dayTaken();
            }
            $day->save();
            $this->audit->record('production_planning.calendar_day_'.($old === [] ? 'created' : 'updated'), $day,
                old: $old, new: $this->dayValues($day), actor: $actor, organizationId: $company->getKey());
            $this->reflowUnit($company, $day);

            return $day;
        });
    }

    public function removeDay(Organization $company, CalendarDay $day, int $baseVersion, User $actor): void
    {
        $this->planner->transaction($company, function () use ($company, $day, $baseVersion, $actor) {
            $day = $this->planner->locked($company, $day, $baseVersion);
            $this->audit->record('production_planning.calendar_day_removed', $day, old: $this->dayValues($day), actor: $actor, organizationId: $company->getKey());
            $day->delete();
            $this->reflowUnit($company, $day);
        });
    }

    /** The plans of the day's line, or of every line of its unit, worked out again. */
    private function reflowUnit(Organization $company, CalendarDay $day): void
    {
        $lines = $day->line_id !== null ? [$day->line_id] : array_column($this->feed->lines($company, [$day->unit_id]), 'id');
        foreach ($lines as $lineId) {
            app(Plans::class)->reflow($company, $lineId, false);
        }
    }

    /** @return array<string, mixed> */
    private function capacityValues(Capacity $row): array
    {
        return [
            'line_id' => $row->line_id, 'effective_from' => $row->effective_from->toDateString(), 'operators' => $row->operators,
            'minutes_per_day' => $row->minutes_per_day, 'efficiency_bp' => $row->efficiency_bp, 'note' => $row->note,
        ];
    }

    /** @return array<string, mixed> */
    private function dayValues(CalendarDay $day): array
    {
        return ['unit_id' => $day->unit_id, 'line_id' => $day->line_id, 'day' => $day->day->toDateString(), 'kind' => $day->kind, 'minutes' => $day->minutes, 'note' => $day->note];
    }
}
