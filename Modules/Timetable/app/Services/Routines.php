<?php

namespace Modules\Timetable\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Timetable\Events\TimetablePublished;
use Modules\Timetable\Exceptions\TimetableException;
use Modules\Timetable\Models\BellSchedule;
use Modules\Timetable\Models\Period;
use Modules\Timetable\Models\Room;
use Modules\Timetable\Models\Slot;
use Modules\Timetable\Models\Timetable;

/**
 * Making a section's routine.
 *
 * - One routine per section, on a bell schedule of its campus (or of a
 *   unit above it). The bell schedule changes only while the routine is
 *   empty (the classes sit in its periods).
 * - A class goes on a working day (timetable.working_days), in a period of
 *   the routine's bell schedule that is not a break, for a subject of the
 *   section's curriculum. Its teacher is the subject teacher Education
 *   names, unless one is given; its room is an open room of the campus.
 * - Every add or move is checked for clashes (Clashes) first; a "check"
 *   runs the same checks without saving, while the user drags.
 * - Publishing shows the routine to the section's students and guardians;
 *   later changes show at once.
 */
class Routines
{
    public function __construct(
        private Campus $campus,
        private Clashes $clashes,
        private AcademicDirectory $academic,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * The sections whose routines a person sees from a unit: null for all of
     * them (who manages routines, or Education lets them see every student),
     * otherwise their own sections (class teacher or subject teacher).
     *
     * @return list<string>|null
     */
    public function visibleSections(Organization $company, Organization $unit, User $user): ?array
    {
        return Gate::forUser($user)->allows('timetable.manage', $unit) ? null : $this->academic->visibleSections($company, $unit, $user);
    }

    /** @return list<string> Working days in week order, by the rule at the routine's campus. */
    public function workingDays(Organization $campus): array
    {
        $days = (array) $this->rules->get('timetable.working_days', $this->contexts->forOrganization($campus));

        return array_values(array_filter(Names::DAYS, fn (string $day) => in_array($day, $days, true)));
    }

    /**
     * Start a section's routine. A resent start with the same op_id answers with the routine it made.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Timetable
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->campus->query(Timetable::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        $section = $this->academic->section($company, $data['section_id']);
        if ($section === null || ! $section['is_active'] || ! in_array($section['unit_id'], $this->campus->subtreeIds($unit), true)) {
            throw TimetableException::notFound('section');
        }
        $session = $this->academic->session($company, $section['session_id']) ?? throw TimetableException::notFound('section');
        $bells = $this->bellsFor($company, $section['unit_id'], $data['bell_schedule_id']);

        return $this->campus->transaction($company, function () use ($company, $section, $session, $bells, $data, $actor) {
            $existing = $this->campus->query(Timetable::class, $company)->where('section_id', $section['id'])->lockForUpdate()->first();
            if ($existing !== null) {
                throw TimetableException::alreadyExists($existing->getKey());
            }
            $timetable = new Timetable([
                'organization_id' => $company->getKey(), 'unit_id' => $section['unit_id'], 'session_id' => $section['session_id'],
                'section_id' => $section['id'], 'level_id' => $section['level_id'], 'starts_on' => $session['starts_on'], 'ends_on' => $session['ends_on'],
                'bell_schedule_id' => $bells->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $timetable->save();
            $this->audit->record('timetable.created', $timetable, new: $timetable->only(['section_id', 'session_id', 'bell_schedule_id']), actor: $actor, organizationId: $company->getKey());

            return $timetable;
        });
    }

    /** Put the routine on another bell schedule (only while it has no classes). */
    public function changeBells(Organization $company, Timetable $timetable, string $bellScheduleId, int $baseVersion, User $actor): Timetable
    {
        $bells = $this->bellsFor($company, $timetable->unit_id, $bellScheduleId);

        return $this->campus->transaction($company, function () use ($company, $timetable, $bells, $baseVersion, $actor) {
            $timetable = $this->locked($company, $timetable, $baseVersion);
            if ($this->campus->query(Slot::class, $company)->where('timetable_id', $timetable->getKey())->exists()) {
                throw TimetableException::inUse('slots');
            }
            $old = $timetable->only(['bell_schedule_id']);
            $timetable->bell_schedule_id = $bells->getKey();
            $timetable->version++;
            $timetable->save();
            $this->audit->record('timetable.bells_switched', $timetable, old: $old, new: $timetable->only(['bell_schedule_id']), actor: $actor, organizationId: $company->getKey());

            return $timetable;
        });
    }

    /** Show the routine to the section's students and guardians (it needs at least one class). */
    public function publish(Organization $company, Timetable $timetable, int $baseVersion, User $actor): Timetable
    {
        $published = $this->campus->transaction($company, function () use ($company, $timetable, $baseVersion, $actor) {
            $timetable = $this->locked($company, $timetable, $baseVersion);
            if ($timetable->status === 'published') {
                throw TimetableException::invalid('already_published', 'status');
            }
            if (! $this->campus->query(Slot::class, $company)->where('timetable_id', $timetable->getKey())->exists()) {
                throw TimetableException::invalid('empty_routine', 'status');
            }
            $timetable->forceFill(['status' => 'published', 'published_at' => now(), 'version' => $timetable->version + 1])->save();
            $this->audit->record('timetable.published', $timetable, old: ['status' => 'draft'], new: ['status' => 'published'], actor: $actor, organizationId: $company->getKey());

            return $timetable;
        });
        TimetablePublished::dispatch($company->getKey(), $published->getKey());

        return $published;
    }

    /**
     * What a class here would clash with, without saving (for dragging).
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public function check(Organization $company, Timetable $timetable, ?Slot $slot, array $data): array
    {
        $values = $this->resolve($company, $timetable, $slot, $data);

        return $this->clashes->for($company, $timetable, $values, $slot?->getKey());
    }

    /**
     * Add (slot null) or move/change a class. A resent add with the same op_id answers with the class it made.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveSlot(Organization $company, Timetable $timetable, ?Slot $slot, array $data, User $actor): Slot
    {
        if ($slot === null && ($data['op_id'] ?? null) !== null) {
            $done = $this->campus->query(Slot::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }

        return $this->campus->transaction($company, function () use ($company, $timetable, $slot, $data, $actor) {
            // One change to a routine at a time, so two people never fill the same gap.
            $this->campus->query(Timetable::class, $company)->whereKey($timetable->getKey())->lockForUpdate()->firstOrFail();
            if ($slot !== null) {
                $slot = $this->campus->query(Slot::class, $company)->whereKey($slot->getKey())->lockForUpdate()->firstOrFail();
                if ($slot->version !== (int) $data['base_version']) {
                    throw TimetableException::versionConflict(['version' => $slot->version]);
                }
            }
            $values = $this->resolve($company, $timetable, $slot, $data);
            $clashes = $this->clashes->for($company, $timetable, $values, $slot?->getKey());
            if ($clashes !== []) {
                throw TimetableException::clashes($clashes);
            }
            $old = $slot === null ? [] : $this->facts($slot);
            if ($slot === null) {
                $slot = new Slot(['organization_id' => $company->getKey(), 'timetable_id' => $timetable->getKey(), 'op_id' => $data['op_id'] ?? null]);
            } else {
                $slot->version++;
            }
            $slot->fill($values)->save();
            $this->audit->record($old === [] ? 'timetable.class_added' : 'timetable.class_changed', $slot, old: $old, new: $this->facts($slot), actor: $actor, organizationId: $company->getKey());

            return $slot;
        });
    }

    public function removeSlot(Organization $company, Timetable $timetable, Slot $slot, int $baseVersion, User $actor): void
    {
        $this->campus->transaction($company, function () use ($company, $slot, $baseVersion, $actor) {
            $slot = $this->campus->query(Slot::class, $company)->whereKey($slot->getKey())->lockForUpdate()->firstOrFail();
            if ($slot->version !== $baseVersion) {
                throw TimetableException::versionConflict(['version' => $slot->version]);
            }
            $this->audit->record('timetable.class_removed', $slot, old: $this->facts($slot), actor: $actor, organizationId: $company->getKey());
            $slot->delete();
        });
    }

    /**
     * Fill an empty routine from another one (a sister section, or last
     * session's): each class goes to the period of the same number, with the
     * subject teacher of this section and the same room. A class that does
     * not fit (no such period, not a working day, a clash…) is left out and
     * named, so the person places it by hand.
     *
     * @return array{copied: int, skipped: list<array<string, mixed>>}
     */
    public function copy(Organization $company, Organization $unit, Timetable $target, Timetable $source, User $actor): array
    {
        if ($this->campus->query(Slot::class, $company)->where('timetable_id', $target->getKey())->exists()) {
            throw TimetableException::inUse('slots');
        }
        $periods = $this->campus->query(Period::class, $company)->where('bell_schedule_id', $target->bell_schedule_id)->get()->keyBy('number');
        $sourcePeriods = $this->campus->query(Period::class, $company)->where('bell_schedule_id', $source->bell_schedule_id)->pluck('number', 'id');
        $teachers = collect($this->academic->subjectTeachers($company, [$target->section_id]))->keyBy('subject_id');
        $result = ['copied' => 0, 'skipped' => []];

        foreach ($this->campus->query(Slot::class, $company)->where('timetable_id', $source->getKey())->orderBy('day')->orderBy('starts_at')->get() as $from) {
            $number = $sourcePeriods[$from->period_id] ?? null;
            try {
                $period = $periods[$number] ?? throw TimetableException::invalid('period_not_in_bells', 'period_id');
                $this->saveSlot($company, $target, null, [
                    'day' => $from->day, 'period_id' => $period->getKey(), 'subject_id' => $from->subject_id,
                    'teacher_id' => $teachers[$from->subject_id]['teacher_id'] ?? null, 'room_id' => $from->room_id, 'group_label' => $from->group_label,
                ], $actor);
                $result['copied']++;
            } catch (TimetableException $problem) {
                $result['skipped'][] = ['day' => $from->day, 'period' => $number, 'subject_id' => $from->subject_id, 'reason' => $problem->userMessage()];
            }
        }
        $this->audit->record('timetable.copied', $target, new: ['from' => $source->getKey(), 'copied' => $result['copied'], 'skipped' => count($result['skipped'])], actor: $actor, organizationId: $company->getKey());

        return $result;
    }

    /**
     * Check a class's values and complete them (times from the period, the
     * subject teacher when none is named).
     *
     * @param  array<string, mixed>  $data
     * @return array{day: string, period_id: string, starts_at: string, ends_at: string, subject_id: string, teacher_id: ?string, room_id: ?string, group_label: ?string}
     */
    private function resolve(Organization $company, Timetable $timetable, ?Slot $slot, array $data): array
    {
        $values = [
            'day' => $data['day'] ?? $slot?->day,
            'period_id' => $data['period_id'] ?? $slot?->period_id,
            'subject_id' => $data['subject_id'] ?? $slot?->subject_id,
            'teacher_id' => array_key_exists('teacher_id', $data) ? $data['teacher_id'] : $slot?->teacher_id,
            'room_id' => array_key_exists('room_id', $data) ? $data['room_id'] : $slot?->room_id,
            'group_label' => array_key_exists('group_label', $data) ? (trim((string) $data['group_label']) ?: null) : $slot?->group_label,
        ];
        $campus = Organization::query()->findOrFail($timetable->unit_id);
        if (! in_array($values['day'], $this->workingDays($campus), true)) {
            throw TimetableException::invalid('not_working_day', 'day', ['day' => __("timetable::timetable.days.{$values['day']}")]);
        }
        $period = $this->campus->query(Period::class, $company)->where('bell_schedule_id', $timetable->bell_schedule_id)->whereKey($values['period_id'])->first()
            ?? throw TimetableException::invalid('period_not_in_bells', 'period_id');
        if ($period->is_break) {
            throw TimetableException::invalid('break_period', 'period_id');
        }
        $taught = array_column($this->academic->curriculum($company, $timetable->level_id, $timetable->session_id), 'subject_id');
        if (! in_array($values['subject_id'], $taught, true)) {
            throw TimetableException::invalid('subject_not_in_section', 'subject_id');
        }
        if ($slot === null && ! array_key_exists('teacher_id', $data)) {
            $values['teacher_id'] = collect($this->academic->subjectTeachers($company, [$timetable->section_id]))->firstWhere('subject_id', $values['subject_id'])['teacher_id'] ?? null;
        }
        if ($values['teacher_id'] !== null && $this->academic->teacherNames($company, [$values['teacher_id']]) === []) {
            throw TimetableException::invalid('teacher_not_found', 'teacher_id');
        }
        if ($values['room_id'] !== null) {
            $room = $this->campus->query(Room::class, $company)->whereKey($values['room_id'])->where('is_active', true)
                ->whereIn('unit_id', [$campus->getKey(), ...$campus->ancestorIds()])->first();
            if ($room === null) {
                throw TimetableException::invalid('room_not_found', 'room_id');
            }
        }

        return [...$values, 'starts_at' => $period->starts_at, 'ends_at' => $period->ends_at];
    }

    /** An open bell schedule of the campus or a unit above it. */
    private function bellsFor(Organization $company, string $campusId, string $id): BellSchedule
    {
        $campus = Organization::query()->findOrFail($campusId);

        return $this->campus->query(BellSchedule::class, $company)->whereKey($id)->where('is_active', true)
            ->whereIn('unit_id', [$campus->getKey(), ...$campus->ancestorIds()])->first()
            ?? throw TimetableException::invalid('bells_not_found', 'bell_schedule_id');
    }

    private function locked(Organization $company, Timetable $timetable, int $baseVersion): Timetable
    {
        $timetable = $this->campus->query(Timetable::class, $company)->whereKey($timetable->getKey())->lockForUpdate()->firstOrFail();
        if ($timetable->version !== $baseVersion) {
            throw TimetableException::versionConflict(['version' => $timetable->version]);
        }

        return $timetable;
    }

    /** @return array<string, mixed> What the audit log keeps of a class. */
    private function facts(Slot $slot): array
    {
        return $slot->only(['day', 'period_id', 'starts_at', 'ends_at', 'subject_id', 'teacher_id', 'room_id', 'group_label']);
    }
}
