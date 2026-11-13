<?php

namespace Modules\Timetable\Services;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Timetable\Models\Slot;
use Modules\Timetable\Models\Timetable;

/**
 * The routine's clash checks, by time (not by period number), so different
 * shifts and bell schedules are compared fairly:
 *
 * - section: the section already has a class then (split groups with
 *   different labels, such as practical A and B, may share the time);
 * - teacher: the teacher is in another class then, in any routine of the
 *   institution whose session runs at the same time (unless the rule
 *   timetable.allow_teacher_double_booking allows it);
 * - room: the room is taken then (unless timetable.allow_room_double_booking);
 * - teacher_day_full: the teacher would have more classes that day than
 *   timetable.max_periods_per_teacher_day (0: no limit).
 *
 * Each clash names who and where, so the person knows what to move.
 */
class Clashes
{
    /** @var array<string, string> */
    private array $sectionNames = [];

    public function __construct(
        private Campus $campus,
        private Names $names,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * Clashes a class would have at this place in a routine.
     *
     * @param  array{day: string, starts_at: string, ends_at: string, teacher_id: ?string, room_id: ?string, group_label: ?string}  $slot
     * @return list<array<string, mixed>>
     */
    public function for(Organization $company, Timetable $timetable, array $slot, ?string $ignoreSlotId = null): array
    {
        $rules = $this->rulesAt($timetable);
        $overlapping = fn () => $this->campus->query(Slot::class, $company)
            ->where('day', $slot['day'])->where('starts_at', '<', $slot['ends_at'])->where('ends_at', '>', $slot['starts_at'])
            ->when($ignoreSlotId !== null, fn ($query) => $query->whereKeyNot($ignoreSlotId));
        $concurrent = $this->concurrent($company, $timetable);
        $clashes = [];

        foreach ($overlapping()->where('timetable_id', $timetable->getKey())->get() as $other) {
            if ($this->groupsClash($slot['group_label'], $other->group_label)) {
                $clashes[] = $this->clash($company, 'section', $other, ['subject' => $this->names->subject($company, $other->subject_id)]);
            }
        }
        if ($slot['teacher_id'] !== null) {
            if (! $rules['teacher_double']) {
                foreach ($overlapping()->whereIn('timetable_id', $concurrent)->where('teacher_id', $slot['teacher_id'])->get() as $other) {
                    $clashes[] = $this->clash($company, 'teacher', $other, ['teacher' => $this->names->teacher($company, $slot['teacher_id'])]);
                }
            }
            if ($rules['max_per_day'] > 0) {
                $count = $this->campus->query(Slot::class, $company)->whereIn('timetable_id', $concurrent)->where('teacher_id', $slot['teacher_id'])
                    ->where('day', $slot['day'])->when($ignoreSlotId !== null, fn ($query) => $query->whereKeyNot($ignoreSlotId))->count();
                if ($count + 1 > $rules['max_per_day']) {
                    $clashes[] = [
                        'kind' => 'teacher_day_full', 'day' => $slot['day'],
                        'message' => __('timetable::timetable.clash.teacher_day_full', [
                            'teacher' => $this->names->teacher($company, $slot['teacher_id']), 'count' => (string) $count,
                            'day' => $this->names->day($slot['day']), 'max' => (string) $rules['max_per_day'],
                        ]),
                    ];
                }
            }
        }
        if ($slot['room_id'] !== null && ! $rules['room_double']) {
            foreach ($overlapping()->whereIn('timetable_id', $concurrent)->where('room_id', $slot['room_id'])->get() as $other) {
                $clashes[] = $this->clash($company, 'room', $other, ['room' => $this->names->room($company, $slot['room_id'])]);
            }
        }

        return $clashes;
    }

    /**
     * Every clash in the routines of these campuses running on a day (for the
     * clashes list): rules changed later, bell times moved, or a double
     * booking the rules allowed then.
     *
     * @param  list<string>  $unitIds
     * @return list<array<string, mixed>>
     */
    public function all(Organization $company, Organization $unit, array $unitIds, string $date): array
    {
        $context = $this->contexts->forOrganization($unit);
        $teacherDouble = (bool) $this->rules->get('timetable.allow_teacher_double_booking', $context);
        $roomDouble = (bool) $this->rules->get('timetable.allow_room_double_booking', $context);
        $maxPerDay = (int) $this->rules->get('timetable.max_periods_per_teacher_day', $context);

        // Teachers cross campuses, so every routine of the institution running that day is read.
        $timetables = $this->campus->query(Timetable::class, $company)->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->get()->keyBy('id');
        $mine = $timetables->filter(fn (Timetable $timetable) => in_array($timetable->unit_id, $unitIds, true))->keys()->all();
        $slots = $this->campus->query(Slot::class, $company)->whereIn('timetable_id', $timetables->keys())->orderBy('starts_at')->get();
        $clashes = [];

        foreach ($slots->groupBy('day') as $day => $daySlots) {
            $list = $daySlots->values();
            for ($i = 0; $i < $list->count(); $i++) {
                for ($j = $i + 1; $j < $list->count() && $list[$j]->starts_at < $list[$i]->ends_at; $j++) {
                    [$a, $b] = [$list[$i], $list[$j]];
                    if (! in_array($a->timetable_id, $mine, true) && ! in_array($b->timetable_id, $mine, true)) {
                        continue;
                    }
                    $kind = match (true) {
                        $a->timetable_id === $b->timetable_id && $this->groupsClash($a->group_label, $b->group_label) => 'section',
                        ! $teacherDouble && $a->teacher_id !== null && $a->teacher_id === $b->teacher_id => 'teacher',
                        ! $roomDouble && $a->room_id !== null && $a->room_id === $b->room_id => 'room',
                        default => null,
                    };
                    if ($kind !== null) {
                        $clashes[] = $this->pair($company, $kind, $day, $a, $b);
                    }
                }
            }
            if ($maxPerDay > 0) {
                foreach ($list->whereNotNull('teacher_id')->groupBy('teacher_id') as $teacherId => $taught) {
                    if ($taught->count() > $maxPerDay && $taught->contains(fn (Slot $slot) => in_array($slot->timetable_id, $mine, true))) {
                        $clashes[] = [
                            'kind' => 'teacher_day_full', 'day' => $day, 'teacher_id' => $teacherId, 'slot_ids' => $taught->pluck('id')->values()->all(),
                            'message' => __('timetable::timetable.clash.teacher_day_full', [
                                'teacher' => $this->names->teacher($company, $teacherId), 'count' => (string) $taught->count(),
                                'day' => $this->names->day($day), 'max' => (string) $maxPerDay,
                            ]),
                        ];
                    }
                }
            }
        }

        return $clashes;
    }

    /** Two classes of one section at once clash unless both are split groups with different labels. */
    private function groupsClash(?string $one, ?string $other): bool
    {
        return $one === null || $other === null || mb_strtolower($one) === mb_strtolower($other);
    }

    /** @return list<string> Routines whose session runs while this one does. */
    private function concurrent(Organization $company, Timetable $timetable): array
    {
        return $this->campus->query(Timetable::class, $company)
            ->where('starts_on', '<=', $timetable->ends_on->toDateString())->where('ends_on', '>=', $timetable->starts_on->toDateString())
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return array{teacher_double: bool, room_double: bool, max_per_day: int} */
    private function rulesAt(Timetable $timetable): array
    {
        $context = $this->contexts->forOrganization(Organization::query()->findOrFail($timetable->unit_id));

        return [
            'teacher_double' => (bool) $this->rules->get('timetable.allow_teacher_double_booking', $context),
            'room_double' => (bool) $this->rules->get('timetable.allow_room_double_booking', $context),
            'max_per_day' => (int) $this->rules->get('timetable.max_periods_per_teacher_day', $context),
        ];
    }

    /** @param array<string, string> $replace */
    private function clash(Organization $company, string $kind, Slot $other, array $replace): array
    {
        return [
            'kind' => $kind, 'day' => $other->day, 'slot_id' => $other->getKey(), 'timetable_id' => $other->timetable_id,
            'message' => __("timetable::timetable.clash.{$kind}", [
                ...$replace,
                'section' => $this->sectionOf($company, $other->timetable_id),
                'day' => $this->names->day($other->day),
                'time' => $this->names->time($other->starts_at, $other->ends_at),
            ]),
        ];
    }

    private function pair(Organization $company, string $kind, string $day, Slot $a, Slot $b): array
    {
        return [
            'kind' => $kind, 'day' => $day, 'slot_ids' => [$a->getKey(), $b->getKey()], 'timetable_ids' => array_values(array_unique([$a->timetable_id, $b->timetable_id])),
            'message' => __("timetable::timetable.clash.list_{$kind}", [
                'teacher' => $a->teacher_id === null ? '' : $this->names->teacher($company, $a->teacher_id),
                'room' => $a->room_id === null ? '' : $this->names->room($company, $a->room_id),
                'section' => $this->sectionOf($company, $a->timetable_id),
                'other' => $this->sectionOf($company, $b->timetable_id),
                'day' => $this->names->day($day),
                'time' => $this->names->time(max($a->starts_at, $b->starts_at), min($a->ends_at, $b->ends_at)),
            ]),
        ];
    }

    private function sectionOf(Organization $company, string $timetableId): string
    {
        if (! isset($this->sectionNames[$timetableId])) {
            $timetable = $this->campus->query(Timetable::class, $company)->whereKey($timetableId)->first();
            $this->sectionNames[$timetableId] = $timetable === null ? '' : $this->names->section($company, $timetable->section_id);
        }

        return $this->sectionNames[$timetableId];
    }
}
