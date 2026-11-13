<?php

namespace Modules\EducationLectures\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationLectures\Events\LiveClassScheduled;
use Modules\EducationLectures\Exceptions\LectureException;
use Modules\EducationLectures\Models\LiveAttendance;
use Modules\EducationLectures\Models\LiveClass;

/**
 * Live classes: a plain meeting link at a time, no vendor account.
 *
 * - Who schedules one is who may post lectures for that subject of the
 *   section (Lectures::mayPost); who manages lectures, anywhere.
 * - The date and times are the institution's local time; kept in UTC.
 * - A teacher is never in two live classes at once, nor is a section.
 * - The link must be https on a site the rule education_lectures.live_class_hosts
 *   allows. Students see the link and passcode only from a few minutes
 *   before the start (rule education_lectures.join_opens_minutes) until the end;
 *   joining from the portal records that they came.
 * - Changed or cancelled (with a reason) only until it ends; attendance is
 *   taken once it has begun.
 */
class LiveClasses
{
    /** Hosts of each meeting site the rule may allow (a leading dot: any host under it). */
    public const HOSTS = [
        'zoom' => ['zoom.us', '.zoom.us'],
        'google_meet' => ['meet.google.com'],
        'jitsi' => ['meet.jit.si', '8x8.vc'],
        'teams' => ['teams.microsoft.com', 'teams.live.com'],
    ];

    public function __construct(
        private Classroom $classroom,
        private Lectures $lectures,
        private AcademicDirectory $academic,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** Whether a person may change, cancel or take attendance of this class. */
    public function mayChange(Organization $company, Organization $unit, User $user, LiveClass $class): bool
    {
        return Gate::forUser($user)->allows('education_lectures.manage', $unit)
            || ($class->posted_by === $user->getKey() && $this->lectures->mayPost($company, $unit, $user, $class->section_id, $class->subject_id));
    }

    /**
     * Schedule (class null) or change a live class.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Organization $company, Organization $unit, ?LiveClass $class, array $data, User $actor): LiveClass
    {
        if ($class === null && ($data['op_id'] ?? null) !== null) {
            $done = $this->classroom->query(LiveClass::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        if ($class === null) {
            $section = $this->academic->section($company, $data['section_id']);
            if ($section === null || ! in_array($section['unit_id'], $this->classroom->subtreeIds($unit), true)) {
                throw LectureException::notFound('section');
            }
            $taught = array_column($this->academic->curriculum($company, $section['level_id'], $section['session_id']), 'subject_id');
            if (! in_array($data['subject_id'], $taught, true)) {
                throw LectureException::subjectNotInSection();
            }
            if (! $this->lectures->mayPost($company, $unit, $actor, $data['section_id'], $data['subject_id'])) {
                throw LectureException::notYourSubject();
            }
        } else {
            if (! $this->mayChange($company, $unit, $actor, $class)) {
                throw LectureException::notYourSubject();
            }
            if ($class->status !== 'scheduled') {
                throw LectureException::wrongStatus($class->status);
            }
            if ($class->ends_at->isPast()) {
                throw LectureException::classOver();
            }
        }

        $timezone = $this->classroom->timezone($company);
        $local = fn (?CarbonImmutable $at) => $at?->setTimezone($timezone);
        $day = $data['class_on'] ?? $local($class?->starts_at)?->toDateString();
        $startsAt = CarbonImmutable::parse($day.' '.($data['starts'] ?? $local($class->starts_at)->format('H:i')), $timezone)->utc();
        $endsAt = CarbonImmutable::parse($day.' '.($data['ends'] ?? $local($class->ends_at)->format('H:i')), $timezone)->utc();
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages(['ends' => __('education_lectures::live.validation.ends_before_starts')]);
        }
        if ($startsAt->isPast() && ($class === null || ! $startsAt->equalTo($class->starts_at))) {
            throw ValidationException::withMessages(['starts' => __('education_lectures::live.validation.in_past')]);
        }
        $provider = array_key_exists('join_url', $data) ? $this->provider($unit, $data['join_url']) : $class->provider;

        return $this->classroom->transaction($company, function () use ($company, $class, $data, $actor, $startsAt, $endsAt, $provider, $timezone) {
            if ($class !== null) {
                $class = $this->classroom->query(LiveClass::class, $company)->whereKey($class->getKey())->lockForUpdate()->firstOrFail();
                if ($class->version !== (int) $data['base_version']) {
                    throw LectureException::versionConflict(['version' => $class->version]);
                }
                $old = $this->summary($class);
                $class->fill(array_intersect_key($data, array_flip(['title', 'join_url', 'meeting_code', 'passcode', 'note'])));
                $class->fill(['starts_at' => $startsAt, 'ends_at' => $endsAt, 'provider' => $provider]);
                $class->version++;
            } else {
                $old = null;
                $section = $this->academic->section($company, $data['section_id']);
                $teacher = collect($this->academic->subjectTeachers($company, [$data['section_id']]))->firstWhere('subject_id', $data['subject_id']);
                $class = new LiveClass([
                    'organization_id' => $company->getKey(), 'unit_id' => $section['unit_id'], 'session_id' => $section['session_id'],
                    'section_id' => $data['section_id'], 'subject_id' => $data['subject_id'], 'teacher_id' => $teacher['teacher_id'] ?? null,
                    'posted_by' => $actor->getKey(), 'title' => $data['title'], 'starts_at' => $startsAt, 'ends_at' => $endsAt,
                    'provider' => $provider, 'join_url' => $data['join_url'], 'meeting_code' => $data['meeting_code'] ?? null,
                    'passcode' => $data['passcode'] ?? null, 'note' => $data['note'] ?? null, 'op_id' => $data['op_id'] ?? null,
                ]);
            }
            $this->checkClash($company, $class, $timezone);
            $class->save();
            // The passcode is never written to the audit log; only whether there is one.
            $this->audit->record($old === null ? 'education_lectures.live_class_created' : 'education_lectures.live_class_updated', $class,
                old: $old ?? [], new: $this->summary($class), actor: $actor, organizationId: $company->getKey());

            return $class;
        });
    }

    /** Scheduled (first time) classes are told to the section. */
    public function announce(Organization $company, LiveClass $class): void
    {
        LiveClassScheduled::dispatch((string) $company->getKey(), (string) $class->getKey());
    }

    public function cancel(Organization $company, Organization $unit, LiveClass $class, int $baseVersion, string $reason, User $actor): LiveClass
    {
        if (! $this->mayChange($company, $unit, $actor, $class)) {
            throw LectureException::notYourSubject();
        }

        return $this->classroom->transaction($company, function () use ($company, $class, $baseVersion, $reason, $actor) {
            $class = $this->classroom->query(LiveClass::class, $company)->whereKey($class->getKey())->lockForUpdate()->firstOrFail();
            if ($class->version !== $baseVersion) {
                throw LectureException::versionConflict(['version' => $class->version]);
            }
            if ($class->status !== 'scheduled') {
                throw LectureException::wrongStatus($class->status);
            }
            if ($class->ends_at->isPast()) {
                throw LectureException::classOver();
            }
            $class->fill(['status' => 'cancelled', 'cancelled_by' => $actor->getKey(), 'cancel_reason' => $reason]);
            $class->version++;
            $class->save();
            $this->audit->record('education_lectures.live_class_cancelled', $class, old: ['status' => 'scheduled'], new: ['status' => 'cancelled'], reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $class;
        });
    }

    /**
     * The teacher marks who was there. Setting the same marks again changes
     * nothing, so a resent list (offline) is harmless.
     *
     * @param  list<array{student_id: string, status: string}>  $marks
     */
    public function markAttendance(Organization $company, Organization $unit, LiveClass $class, array $marks, User $actor): int
    {
        if (! $this->mayChange($company, $unit, $actor, $class)) {
            throw LectureException::notYourSubject();
        }
        if ($class->status !== 'scheduled') {
            throw LectureException::wrongStatus($class->status);
        }
        if ($class->starts_at->isFuture()) {
            throw LectureException::notStarted();
        }
        $inSection = array_column($this->academic->sectionStudents($company, $class->section_id), 'id');
        $unknown = array_diff(array_column($marks, 'student_id'), $inSection);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['marks' => __('education_lectures::live.validation.not_in_section')]);
        }

        return $this->classroom->transaction($company, function () use ($company, $class, $marks, $actor) {
            $rows = $this->classroom->query(LiveAttendance::class, $company)->where('live_class_id', $class->getKey())->get()->keyBy('student_id');
            $changed = 0;
            foreach ($marks as $mark) {
                $row = $rows[$mark['student_id']] ?? new LiveAttendance(['organization_id' => $company->getKey(), 'live_class_id' => $class->getKey(), 'student_id' => $mark['student_id']]);
                if ($row->exists && $row->status === $mark['status']) {
                    continue;
                }
                $row->fill(['status' => $mark['status'], 'marked_by' => $actor->getKey()])->save();
                $changed++;
            }
            if ($changed > 0) {
                $this->audit->record('education_lectures.live_attendance_marked', $class, new: [
                    'present' => count(array_filter($marks, fn (array $mark) => $mark['status'] === 'present')),
                    'absent' => count(array_filter($marks, fn (array $mark) => $mark['status'] === 'absent')),
                ], actor: $actor, organizationId: $company->getKey());
            }

            return $changed;
        });
    }

    /**
     * A student joins from the portal: allowed from a few minutes before
     * the start until the end; the first time is recorded.
     */
    public function join(Organization $company, LiveClass $class, string $studentId): LiveClass
    {
        $minutes = $this->opensMinutes($class, $company);
        if (! $this->isOpen($class, $minutes)) {
            throw LectureException::joinNotOpen($minutes);
        }
        $row = $this->classroom->query(LiveAttendance::class, $company)->where('live_class_id', $class->getKey())->where('student_id', $studentId)->first();
        if ($row === null) {
            $this->classroom->query(LiveAttendance::class, $company)->create([
                'organization_id' => $company->getKey(), 'live_class_id' => $class->getKey(), 'student_id' => $studentId, 'joined_at' => now(),
            ]);
        } elseif ($row->joined_at === null) {
            $row->forceFill(['joined_at' => now()])->save();
        }

        return $class;
    }

    /** Minutes before the start the link opens (rule at the class's campus). */
    public function opensMinutes(LiveClass $class, Organization $company): int
    {
        $unit = Organization::query()->find($class->unit_id) ?? $company;

        return (int) $this->rules->get('education_lectures.join_opens_minutes', $this->contexts->forOrganization($unit));
    }

    public function isOpen(LiveClass $class, int $minutes): bool
    {
        $now = CarbonImmutable::now();

        return $class->status === 'scheduled' && $now->greaterThanOrEqualTo($class->starts_at->subMinutes($minutes)) && $now->lessThan($class->ends_at);
    }

    /** Where the class is now: cancelled, upcoming, on (started, not ended) or over. */
    public function state(LiveClass $class): string
    {
        return match (true) {
            $class->status === 'cancelled' => 'cancelled',
            $class->ends_at->isPast() => 'over',
            $class->starts_at->isPast() => 'on',
            default => 'upcoming',
        };
    }

    /** Which allowed site a link is on (https only, no user or password in it). */
    private function provider(Organization $unit, string $url): string
    {
        $allowed = (array) $this->rules->get('education_lectures.live_class_hosts', $this->contexts->forOrganization($unit));
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? null) === 'https' && ! isset($parts['user']) && ! isset($parts['pass'])) {
            foreach ($allowed as $site) {
                foreach (self::HOSTS[$site] ?? [] as $pattern) {
                    if ($host === $pattern || (str_starts_with($pattern, '.') && str_ends_with($host, $pattern))) {
                        return $site;
                    }
                }
            }
        }

        throw ValidationException::withMessages(['join_url' => __('education_lectures::live.validation.link', [
            'sites' => implode(', ', array_map(fn (string $site) => __("education_lectures::live.providers.{$site}"), $allowed)) ?: '—',
        ])]);
    }

    /** A teacher or a section in another scheduled class that overlaps this one. */
    private function checkClash(Organization $company, LiveClass $class, string $timezone): void
    {
        $overlapping = fn () => $this->classroom->query(LiveClass::class, $company)->where('status', 'scheduled')
            ->when($class->exists, fn ($query) => $query->whereKeyNot($class->getKey()))
            ->where('starts_at', '<', $class->ends_at)->where('ends_at', '>', $class->starts_at);
        $time = fn (LiveClass $other) => $other->starts_at->setTimezone($timezone)->format('Y-m-d H:i').'–'.$other->ends_at->setTimezone($timezone)->format('H:i');

        if ($class->teacher_id !== null && ($other = $overlapping()->where('teacher_id', $class->teacher_id)->first()) !== null) {
            throw LectureException::teacherBusy($other->title, $time($other));
        }
        if (($other = $overlapping()->where('section_id', $class->section_id)->first()) !== null) {
            throw LectureException::sectionBusy($other->title, $time($other));
        }
    }

    /** @return array<string, mixed> */
    private function summary(LiveClass $class): array
    {
        return [
            'section_id' => $class->section_id, 'subject_id' => $class->subject_id, 'title' => $class->title,
            'starts_at' => $class->starts_at?->toIso8601String(), 'ends_at' => $class->ends_at?->toIso8601String(),
            'provider' => $class->provider, 'has_passcode' => $class->passcode !== null && $class->passcode !== '', 'status' => $class->status,
        ];
    }
}
