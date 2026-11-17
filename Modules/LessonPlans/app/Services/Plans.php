<?php

namespace Modules\LessonPlans\Services;

use App\Models\User;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Events\TopicCovered;
use Modules\LessonPlans\Exceptions\LessonPlanException;
use Modules\LessonPlans\Models\Lesson;
use Modules\LessonPlans\Models\Progress;
use Modules\LessonPlans\Models\Syllabus;
use Modules\LessonPlans\Models\Topic;

/**
 * A subject's plan in one section: each topic's planned days and the day it
 * was taught. A section's row of a topic is made on its first change, so
 * its base version is 0 until then. A resent tick with the same op_id
 * counts once; an older version is a conflict, never overwritten. "Behind"
 * is a topic not taught lesson_plans.behind_days after its planned end.
 */
class Plans
{
    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private Links $links,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** The syllabus a section follows for a subject (its session and class). */
    public function syllabusFor(Organization $company, array $section, string $subjectId): ?Syllabus
    {
        return $this->place->query(Syllabus::class, $company)->where('session_id', $section['session_id'])
            ->where('level_id', $section['level_id'])->where('subject_id', $subjectId)->first();
    }

    /**
     * The syllabus's lessons, each with its topics, in order.
     *
     * @return Collection<int, array{lesson: Lesson, topics: Collection<int, Topic>}>
     */
    public function tree(Organization $company, Syllabus $syllabus): Collection
    {
        $topics = $this->place->query(Topic::class, $company)->where('syllabus_id', $syllabus->getKey())->orderBy('sort_order')->orderBy('id')->get()->groupBy('lesson_id');

        return $this->place->query(Lesson::class, $company)->where('syllabus_id', $syllabus->getKey())->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (Lesson $lesson) => ['lesson' => $lesson, 'topics' => $topics[$lesson->getKey()] ?? collect()]);
    }

    /** @return Collection<string, Progress> A section's rows of a syllabus, by topic. */
    public function rows(Organization $company, Syllabus $syllabus, string $sectionId): Collection
    {
        return $this->place->query(Progress::class, $company)->where('syllabus_id', $syllabus->getKey())->where('section_id', $sectionId)->get()->keyBy('topic_id');
    }

    public function behindDays(Organization $unit): int
    {
        return (int) $this->rules->get('lesson_plans.behind_days', $this->contexts->forOrganization($unit));
    }

    /** The last planned end day still on time today (a topic ending before it and not taught is behind). */
    public function behindBefore(Organization $company, Organization $unit): CarbonImmutable
    {
        return $this->place->today($company)->subDays($this->behindDays($unit));
    }

    /**
     * Counts of a section's plan: topics, taught, due by today, behind, and percentages.
     *
     * @param  Collection<string, Progress>  $rows
     * @return array{topics: int, done: int, due: int, behind: int, done_percent: int, due_percent: int}
     */
    public function summary(int $topics, Collection $rows, CarbonImmutable $today, CarbonImmutable $behindBefore): array
    {
        $done = $rows->whereNotNull('done_on')->count();
        $due = $rows->filter(fn (Progress $row) => $row->planned_end !== null && $row->planned_end->lte($today))->count();
        $behind = $rows->filter(fn (Progress $row) => $this->isBehind($row, $behindBefore))->count();

        return [
            'topics' => $topics, 'done' => $done, 'due' => $due, 'behind' => $behind,
            'done_percent' => $topics === 0 ? 0 : intdiv($done * 100, $topics),
            'due_percent' => $topics === 0 ? 0 : intdiv($due * 100, $topics),
        ];
    }

    public function isBehind(Progress $row, CarbonImmutable $behindBefore): bool
    {
        return $row->done_on === null && $row->planned_end !== null && $row->planned_end->lt($behindBefore);
    }

    /** Set (or clear) a topic's planned days in a section. */
    public function setDates(Organization $company, Organization $unit, User $actor, Topic $topic, array $section, ?string $start, ?string $end, int $baseVersion): Progress
    {
        $syllabus = $this->guard($company, $unit, $actor, $topic, $section);

        return $this->place->transaction($company, function () use ($company, $syllabus, $topic, $section, $start, $end, $baseVersion) {
            $row = $this->row($company, $syllabus, $topic, $section, $baseVersion);
            $row->fill(['planned_start' => $start, 'planned_end' => $end ?? $start, 'version' => $row->exists ? $row->version + 1 : 1])->save();

            return $row;
        });
    }

    /**
     * Tick a topic as taught in a section (a day, a note, the lecture or homework that taught it).
     *
     * @param  array{done_on?: ?string, note?: ?string, lecture_id?: ?string, homework_id?: ?string, op_id?: ?string, base_version: int}  $data
     */
    public function markDone(Organization $company, Organization $unit, User $actor, Topic $topic, array $section, array $data): Progress
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->place->query(Progress::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        $syllabus = $this->guard($company, $unit, $actor, $topic, $section);
        $today = $this->place->today($company);
        $day = ($data['done_on'] ?? null) === null ? $today : CarbonImmutable::parse($data['done_on'], 'UTC')->startOfDay();
        if ($day->gt($today)) {
            throw LessonPlanException::futureDay();
        }
        foreach (['lecture' => 'lecture_id', 'homework' => 'homework_id'] as $kind => $field) {
            if (($data[$field] ?? null) !== null && ! $this->links->belongs($company, $kind, $data[$field], $section['id'], $syllabus->subject_id)) {
                throw LessonPlanException::badLink();
            }
        }

        $row = $this->place->transaction($company, function () use ($company, $syllabus, $topic, $section, $data, $day, $actor) {
            $row = $this->row($company, $syllabus, $topic, $section, (int) $data['base_version']);
            $note = trim((string) ($data['note'] ?? ''));
            $row->fill([
                'done_on' => $day->toDateString(), 'done_by' => $actor->getKey(), 'teacher_id' => $this->academic->employeeOf($company, $actor),
                'note' => $note === '' ? null : $note, 'lecture_id' => $data['lecture_id'] ?? null, 'homework_id' => $data['homework_id'] ?? null,
                'op_id' => $data['op_id'] ?? null, 'version' => $row->exists ? $row->version + 1 : 1,
            ])->save();

            return $row;
        });
        TopicCovered::dispatch($company->getKey(), $row->getKey(), $section['id'], $syllabus->subject_id);

        return $row;
    }

    /** Take a wrong tick back (planned days stay). */
    public function undo(Organization $company, Organization $unit, User $actor, Topic $topic, array $section, int $baseVersion): Progress
    {
        $syllabus = $this->guard($company, $unit, $actor, $topic, $section);

        return $this->place->transaction($company, function () use ($company, $syllabus, $topic, $section, $baseVersion) {
            $row = $this->row($company, $syllabus, $topic, $section, $baseVersion);
            if (! $row->exists || $row->done_on === null) {
                return $row;
            }
            $row->fill(['done_on' => null, 'done_by' => null, 'teacher_id' => null, 'note' => null, 'lecture_id' => null, 'homework_id' => null, 'op_id' => null, 'version' => $row->version + 1])->save();

            return $row;
        });
    }

    /** The topic's syllabus, after checking it is the one the section follows and the person plans it there. */
    private function guard(Organization $company, Organization $unit, User $actor, Topic $topic, array $section): Syllabus
    {
        $syllabus = $this->place->query(Syllabus::class, $company)->whereKey($topic->syllabus_id)->first();
        if ($syllabus === null || $syllabus->session_id !== $section['session_id'] || $syllabus->level_id !== $section['level_id']) {
            throw LessonPlanException::notFound('topic');
        }
        if (! $this->teaching->mayPlan($company, $unit, $actor, $section['id'], $syllabus->subject_id)) {
            throw LessonPlanException::notYourSubject();
        }

        return $syllabus;
    }

    /** The section's row of a topic (new and unsaved when none), its version checked (0 for none yet). */
    private function row(Organization $company, Syllabus $syllabus, Topic $topic, array $section, int $baseVersion): Progress
    {
        $row = $this->place->query(Progress::class, $company)->where('topic_id', $topic->getKey())->where('section_id', $section['id'])->lockForUpdate()->first();
        $current = $row?->version ?? 0;
        if ($current !== $baseVersion) {
            throw LessonPlanException::versionConflict($row === null ? ['version' => 0] : [
                'planned_start' => $row->planned_start?->toDateString(), 'planned_end' => $row->planned_end?->toDateString(),
                'done_on' => $row->done_on?->toDateString(), 'version' => $row->version,
            ]);
        }

        return $row ?? $this->place->query(Progress::class, $company)->make([
            'organization_id' => $company->getKey(), 'syllabus_id' => $syllabus->getKey(), 'topic_id' => $topic->getKey(),
            'section_id' => $section['id'], 'subject_id' => $syllabus->subject_id,
        ]);
    }
}
