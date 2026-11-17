<?php

namespace Modules\LessonPlans\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Education\Directory\PortalStudents;
use Modules\LessonPlans\Exceptions\LessonPlanException;
use Modules\LessonPlans\Models\Lesson;
use Modules\LessonPlans\Models\Progress;
use Modules\LessonPlans\Models\Syllabus;
use Modules\LessonPlans\Models\Topic;
use Modules\LessonPlans\Services\Links;
use Modules\LessonPlans\Services\Place;

/**
 * What was taught in the client's portal (B2B2C): the student's own section
 * (their "self" link) or, with ?record=, a child a guardian is linked to.
 * Only while rule lesson_plans.share_with_families is on. Topics taught in
 * the last seven days, and every subject's syllabus with taught ticks.
 * No planned days, teachers' notes or anyone else's section.
 */
class PortalLessonPlanController extends Controller
{
    /** Days "this week" looks back, today included. */
    private const WEEK_DAYS = 7;

    public function __construct(
        private PortalStudents $portalStudents,
        private CurrentContext $context,
        private Place $place,
        private AcademicDirectory $academic,
        private Links $links,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['record' => ['nullable', 'string', 'size:26']]);
        $found = $this->portalStudents->resolve($data['record'] ?? null) ?? throw LessonPlanException::notFound('student');
        ['company' => $company, 'student' => $student, 'enrollment' => $enrollment] = $found;
        if (! (bool) $this->rules->get('lesson_plans.share_with_families', $this->contexts->forOrganization($this->context->organization()))) {
            throw LessonPlanException::notShared();
        }
        $section = $this->academic->section($company, $enrollment['section_id']) ?? throw LessonPlanException::notFound('student');
        $subjectIds = array_values(array_unique(array_column($this->academic->curriculum($company, $section['level_id'], $section['session_id']), 'subject_id')));
        $syllabi = $this->place->query(Syllabus::class, $company)->where('session_id', $section['session_id'])->where('level_id', $section['level_id'])
            ->whereIn('subject_id', $subjectIds)->get()->keyBy('subject_id');
        $lessons = $this->place->query(Lesson::class, $company)->whereIn('syllabus_id', $syllabi->pluck('id'))->orderBy('sort_order')->orderBy('id')->get()->groupBy('syllabus_id');
        $topics = $this->place->query(Topic::class, $company)->whereIn('syllabus_id', $syllabi->pluck('id'))->orderBy('sort_order')->orderBy('id')->get();
        $rows = $this->place->query(Progress::class, $company)->where('section_id', $section['id'])->whereIn('syllabus_id', $syllabi->pluck('id'))->whereNotNull('done_on')->get()->keyBy('topic_id');
        $links = $this->links->titles($company, $rows->pluck('lecture_id')->filter()->values()->all(), $rows->pluck('homework_id')->filter()->values()->all());
        $names = $this->academic->subjects($company, $subjectIds);
        $byLesson = $topics->groupBy('lesson_id');
        $from = $this->place->today($company)->subDays(self::WEEK_DAYS - 1);
        $titles = $topics->keyBy('id');
        $lessonTitles = $lessons->flatten()->keyBy('id');

        $subjects = collect($subjectIds)->filter(fn (string $id) => isset($names[$id]))->map(function (string $id) use ($syllabi, $lessons, $byLesson, $rows, $names) {
            $syllabus = $syllabi[$id] ?? null;
            $tree = collect($syllabus === null ? [] : ($lessons[$syllabus->getKey()] ?? []))->map(fn (Lesson $lesson) => [
                'title' => $lesson->title,
                'topics' => collect($byLesson[$lesson->getKey()] ?? [])->map(fn (Topic $topic) => [
                    'title' => $topic->title, 'done_on' => $rows->get($topic->getKey())?->done_on?->toDateString(),
                ])->values()->all(),
            ])->values();
            $total = $tree->sum(fn (array $lesson) => count($lesson['topics']));
            $done = $tree->sum(fn (array $lesson) => collect($lesson['topics'])->whereNotNull('done_on')->count());

            return [
                'id' => $id, 'code' => $names[$id]['code'], 'name' => $names[$id]['name'],
                'topics' => $total, 'done' => $done, 'done_percent' => $total === 0 ? 0 : intdiv($done * 100, $total),
                'lessons' => $tree->all(),
            ];
        })->values();

        $week = $rows->filter(fn (Progress $row) => $row->done_on->gte($from))->sortByDesc(fn (Progress $row) => $row->done_on->toDateString())
            ->map(fn (Progress $row) => [
                'subject_id' => $row->subject_id, 'subject' => $names[$row->subject_id]['name'] ?? null,
                'lesson' => $lessonTitles[$titles[$row->topic_id]->lesson_id ?? '']->title ?? null,
                'topic' => $titles[$row->topic_id]->title ?? null, 'done_on' => $row->done_on->toDateString(),
                'lecture' => $row->lecture_id === null ? null : ($links['lectures'][$row->lecture_id]['title'] ?? null),
                'homework' => $row->homework_id === null ? null : ($links['homework'][$row->homework_id]['title'] ?? null),
            ])->values();

        return response()->json([
            'data' => ['this_week' => $week, 'subjects' => $subjects],
            'meta' => ['student' => ['id' => $student['id'], 'name' => $student['name']], 'section' => $section['name'], 'from' => $from->toDateString()],
        ]);
    }
}
