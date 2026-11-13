<?php

namespace Modules\Timetable\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Timetable\Exceptions\TimetableException;
use Modules\Timetable\Models\BellSchedule;
use Modules\Timetable\Models\Period;
use Modules\Timetable\Models\Room;
use Modules\Timetable\Models\Slot;
use Modules\Timetable\Models\Timetable;

/**
 * Bell schedules (a campus's periods for a shift) and rooms.
 *
 * - A bell schedule is saved whole, with its periods: a period keeps its id
 *   (and its classes) while its number, name or times change; a period left
 *   out goes away, unless a class is put in it (409: move the class first).
 * - Periods run in number order and never overlap; a period with no end
 *   lasts timetable.default_period_minutes.
 * - New times reach the classes in them at once (the clashes list shows any
 *   clash this makes).
 * - A room or bell schedule in use is switched off, never deleted.
 */
class Bells
{
    public function __construct(
        private Campus $campus,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return Collection<int, BellSchedule> */
    public function schedules(Organization $company, array $unitIds): Collection
    {
        return $this->campus->query(BellSchedule::class, $company)->whereIn('unit_id', $unitIds)->orderBy('created_at')->get();
    }

    /** @return Collection<int, Period> Periods of these bell schedules, in number order. */
    public function periods(Organization $company, array $scheduleIds): Collection
    {
        return $scheduleIds === [] ? collect() : $this->campus->query(Period::class, $company)->whereIn('bell_schedule_id', $scheduleIds)->orderBy('number')->get();
    }

    /**
     * Add (schedule null) or change a bell schedule with its periods.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Organization $company, Organization $campus, ?BellSchedule $schedule, array $data, User $actor): BellSchedule
    {
        $minutes = (int) $this->rules->get('timetable.default_period_minutes', $this->contexts->forOrganization($campus));
        $periods = array_key_exists('periods', $data) ? $this->checkedPeriods($data['periods'], $minutes) : null;

        return $this->campus->transaction($company, function () use ($company, $campus, $schedule, $data, $periods, $actor) {
            if ($schedule !== null) {
                $schedule = $this->campus->query(BellSchedule::class, $company)->whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();
                if ($schedule->version !== (int) $data['base_version']) {
                    throw TimetableException::versionConflict(['version' => $schedule->version]);
                }
                $old = $this->facts($company, $schedule);
                $schedule->fill(array_intersect_key($data, array_flip(['shift_id', 'is_active'])));
                $schedule->version++;
            } else {
                $old = [];
                $schedule = new BellSchedule([
                    'organization_id' => $company->getKey(), 'unit_id' => $campus->getKey(),
                    'shift_id' => $data['shift_id'] ?? null, 'is_active' => $data['is_active'] ?? true,
                ]);
            }
            if (array_key_exists('name', $data)) {
                $schedule->putTexts('name', array_filter($data['name'], fn ($text) => $text !== null && $text !== ''));
            }
            $schedule->save();
            if ($periods !== null) {
                $this->replacePeriods($company, $schedule, $periods);
            }
            $this->audit->record($old === [] ? 'timetable.bells_added' : 'timetable.bells_changed', $schedule,
                old: $old, new: $this->facts($company, $schedule), actor: $actor, organizationId: $company->getKey());

            return $schedule;
        });
    }

    /**
     * Add (room null) or change a room.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveRoom(Organization $company, Organization $campus, ?Room $room, array $data, User $actor): Room
    {
        return $this->campus->transaction($company, function () use ($company, $campus, $room, $data, $actor) {
            if ($room !== null) {
                $room = $this->campus->query(Room::class, $company)->whereKey($room->getKey())->lockForUpdate()->firstOrFail();
                if ($room->version !== (int) $data['base_version']) {
                    throw TimetableException::versionConflict(['version' => $room->version]);
                }
                $old = $room->only(['name', 'code', 'kind', 'capacity', 'is_active']);
                $room->fill(array_intersect_key($data, array_flip(['name', 'code', 'kind', 'capacity', 'is_active'])));
                $room->version++;
            } else {
                $old = [];
                $room = new Room([
                    'organization_id' => $company->getKey(), 'unit_id' => $campus->getKey(), 'name' => $data['name'],
                    'code' => $data['code'] ?? null, 'kind' => $data['kind'] ?? 'classroom', 'capacity' => $data['capacity'] ?? null,
                    'is_active' => $data['is_active'] ?? true,
                ]);
            }
            $taken = $this->campus->query(Room::class, $company)->where('unit_id', $room->unit_id)->where('name', $room->name)
                ->when($room->exists, fn ($query) => $query->whereKeyNot($room->getKey()))->exists();
            if ($taken) {
                throw TimetableException::invalid('room_name_taken', 'name');
            }
            $room->save();
            $this->audit->record($old === [] ? 'timetable.room_added' : 'timetable.room_changed', $room,
                old: $old, new: $room->only(['name', 'code', 'kind', 'capacity', 'is_active']), actor: $actor, organizationId: $company->getKey());

            return $room;
        });
    }

    /** Remove a room no class uses; one in use is switched off instead (409 says so). */
    public function removeRoom(Organization $company, Room $room, int $baseVersion, User $actor): void
    {
        $this->campus->transaction($company, function () use ($company, $room, $baseVersion, $actor) {
            $room = $this->campus->query(Room::class, $company)->whereKey($room->getKey())->lockForUpdate()->firstOrFail();
            if ($room->version !== $baseVersion) {
                throw TimetableException::versionConflict(['version' => $room->version]);
            }
            if ($this->campus->query(Slot::class, $company)->where('room_id', $room->getKey())->exists()) {
                throw TimetableException::inUse('room');
            }
            $this->audit->record('timetable.room_removed', $room, old: $room->only(['name', 'code', 'kind']), actor: $actor, organizationId: $company->getKey());
            $room->delete();
        });
    }

    /** Remove a bell schedule no routine uses; one in use is switched off instead. */
    public function remove(Organization $company, BellSchedule $schedule, int $baseVersion, User $actor): void
    {
        $this->campus->transaction($company, function () use ($company, $schedule, $baseVersion, $actor) {
            $schedule = $this->campus->query(BellSchedule::class, $company)->whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();
            if ($schedule->version !== $baseVersion) {
                throw TimetableException::versionConflict(['version' => $schedule->version]);
            }
            if ($this->campus->query(Timetable::class, $company)->where('bell_schedule_id', $schedule->getKey())->exists()) {
                throw TimetableException::inUse('bells');
            }
            $this->audit->record('timetable.bells_removed', $schedule, old: $this->facts($company, $schedule), actor: $actor, organizationId: $company->getKey());
            $this->campus->query(Period::class, $company)->where('bell_schedule_id', $schedule->getKey())->delete();
            $schedule->delete();
        });
    }

    /**
     * Periods in number order, each with an end, none overlapping the next.
     *
     * @param  list<array<string, mixed>>  $periods
     * @return list<array<string, mixed>>
     */
    private function checkedPeriods(array $periods, int $minutes): array
    {
        usort($periods, fn (array $a, array $b) => $a['number'] <=> $b['number']);
        $previous = null;
        foreach ($periods as $index => $period) {
            if ($previous !== null && $previous['number'] === $period['number']) {
                throw TimetableException::invalid('period_number_twice', "periods.{$index}.number", ['number' => (string) $period['number']]);
            }
            if (($period['ends_at'] ?? null) === null) {
                $end = CarbonImmutable::createFromFormat('H:i', $period['starts_at'])->addMinutes($minutes);
                if ($end->format('H:i') <= $period['starts_at']) {
                    throw TimetableException::invalid('period_past_midnight', "periods.{$index}.starts_at");
                }
                $period['ends_at'] = $end->format('H:i');
            }
            if ($period['ends_at'] <= $period['starts_at']) {
                throw TimetableException::invalid('period_ends_before_start', "periods.{$index}.ends_at", ['number' => (string) $period['number']]);
            }
            if ($previous !== null && $period['starts_at'] < $previous['ends_at']) {
                throw TimetableException::invalid('periods_overlap', "periods.{$index}.starts_at", ['number' => (string) $period['number'], 'previous' => (string) $previous['number']]);
            }
            $periods[$index] = $period;
            $previous = $period;
        }

        return $periods;
    }

    /** @param list<array<string, mixed>> $periods */
    private function replacePeriods(Organization $company, BellSchedule $schedule, array $periods): void
    {
        $existing = $this->campus->query(Period::class, $company)->where('bell_schedule_id', $schedule->getKey())->get()->keyBy('id');
        $kept = array_values(array_filter(array_column($periods, 'id')));
        if (array_diff($kept, $existing->keys()->all()) !== []) {
            throw TimetableException::notFound('period');
        }
        $gone = $existing->keys()->diff($kept)->values()->all();
        if ($gone !== [] && $this->campus->query(Slot::class, $company)->whereIn('period_id', $gone)->exists()) {
            throw TimetableException::inUse('period');
        }
        $this->campus->query(Period::class, $company)->whereKey($gone)->delete();
        // Numbers move freely: park the kept ones first, so a swap never meets the unique key.
        foreach ($kept as $index => $id) {
            $existing[$id]->forceFill(['number' => 1000 + $index])->save();
        }
        foreach ($periods as $data) {
            $period = isset($data['id']) ? $existing[$data['id']] : new Period(['organization_id' => $company->getKey(), 'bell_schedule_id' => $schedule->getKey()]);
            $turnsBreak = (bool) ($data['is_break'] ?? false) && ! (bool) $period->is_break;
            if ($turnsBreak && $period->exists && $this->campus->query(Slot::class, $company)->where('period_id', $period->getKey())->exists()) {
                throw TimetableException::inUse('period');
            }
            $period->fill(['number' => $data['number'], 'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'], 'is_break' => (bool) ($data['is_break'] ?? false)]);
            $period->putTexts('name', array_filter($data['name'], fn ($text) => $text !== null && $text !== ''));
            $period->save();
            // Classes in the period move with its times.
            $this->campus->query(Slot::class, $company)->where('period_id', $period->getKey())
                ->update(['starts_at' => $period->starts_at, 'ends_at' => $period->ends_at]);
        }
    }

    /** @return array<string, mixed> What the audit log keeps of a bell schedule. */
    private function facts(Organization $company, BellSchedule $schedule): array
    {
        return [
            'name' => $schedule->texts('name'), 'shift_id' => $schedule->shift_id, 'is_active' => $schedule->is_active,
            'periods' => $this->periods($company, [$schedule->getKey()])->map(fn (Period $period) => "{$period->number} {$period->starts_at}-{$period->ends_at}".($period->is_break ? ' break' : ''))->all(),
        ];
    }
}
