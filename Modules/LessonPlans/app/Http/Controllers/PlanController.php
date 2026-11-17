<?php

namespace Modules\LessonPlans\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Exceptions\LessonPlanException;
use Modules\LessonPlans\Http\Controllers\Concerns\InLessonPlans;
use Modules\LessonPlans\Http\LessonPlanPresenter;
use Modules\LessonPlans\Http\Requests\DatesRequest;
use Modules\LessonPlans\Http\Requests\DoneRequest;
use Modules\LessonPlans\Models\Syllabus;
use Modules\LessonPlans\Models\Topic;
use Modules\LessonPlans\Services\Links;
use Modules\LessonPlans\Services\Place;
use Modules\LessonPlans\Services\Plans;
use Modules\LessonPlans\Services\Teaching;

/**
 * A subject's plan in one section: reading needs lesson_plans.view and a
 * section the person sees; planned days and taught ticks need
 * Teaching::mayPlan (checked again in Plans).
 */
class PlanController extends Controller
{
    use FindsVisibleOrganizations, InLessonPlans;

    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private Plans $plans,
        private Links $links,
        private LessonPlanPresenter $presenter,
    ) {}

    public function show(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('lesson_plans.view', $unit);
        $data = $request->validate(['section_id' => ['required', 'string', 'size:26'], 'subject_id' => ['required', 'string', 'size:26']]);

        return $this->answer($company, $unit, $request, $this->visibleSection($company, $unit, $request->user(), $data['section_id']), $data['subject_id']);
    }

    public function dates(DatesRequest $request, string $organization, string $topic): JsonResponse
    {
        [$unit, $company, $section, $found] = $this->target($request, $organization, $topic);
        $data = $request->validated();
        $this->plans->setDates($company, $unit, $request->user(), $found, $section, $data['planned_start'] ?? null, $data['planned_end'] ?? null, (int) $data['base_version']);

        return $this->answer($company, $unit, $request, $section, $this->subjectOf($company, $found));
    }

    public function done(DoneRequest $request, string $organization, string $topic): JsonResponse
    {
        [$unit, $company, $section, $found] = $this->target($request, $organization, $topic);
        $this->plans->markDone($company, $unit, $request->user(), $found, $section, $request->validated());

        return $this->answer($company, $unit, $request, $section, $this->subjectOf($company, $found));
    }

    public function undo(Request $request, string $organization, string $topic): JsonResponse
    {
        $data = $request->validate(['section_id' => ['required', 'string', 'size:26'], 'base_version' => ['required', 'integer', 'min:1']]);
        [$unit, $company, $section, $found] = $this->target($request, $organization, $topic);
        $this->plans->undo($company, $unit, $request->user(), $found, $section, (int) $data['base_version']);

        return $this->answer($company, $unit, $request, $section, $this->subjectOf($company, $found));
    }

    /** Lectures and homework of the section's subject a taught topic can link to (empty with lectures off). */
    public function links(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('lesson_plans.view', $unit);
        $data = $request->validate(['section_id' => ['required', 'string', 'size:26'], 'subject_id' => ['required', 'string', 'size:26']]);
        $section = $this->visibleSection($company, $unit, $request->user(), $data['section_id']);

        return response()->json(['data' => [
            'available' => $this->links->available($company),
            ...$this->links->recent($company, $section['id'], $data['subject_id']),
        ]]);
    }

    /**
     * @return array{0: Organization, 1: Organization, 2: array<string, mixed>, 3: Topic}
     */
    private function target(Request $request, string $organization, string $topic): array
    {
        [$unit, $company] = $this->workplace($organization);
        if (! Gate::allows('lesson_plans.manage', $unit)) {
            Gate::authorize('lesson_plans.plan', $unit);
        }
        $section = $this->visibleSection($company, $unit, $request->user(), (string) $request->input('section_id'));
        $found = $this->place->query(Topic::class, $company)->whereKey($topic)->first() ?? throw LessonPlanException::notFound('topic');

        return [$unit, $company, $section, $found];
    }

    private function subjectOf(Organization $company, Topic $topic): string
    {
        return (string) $this->place->query(Syllabus::class, $company)->whereKey($topic->syllabus_id)->value('subject_id');
    }

    private function answer(Organization $company, Organization $unit, Request $request, array $section, string $subjectId): JsonResponse
    {
        $syllabus = $this->plans->syllabusFor($company, $section, $subjectId);
        $teacherIds = collect($this->academic->subjectTeachers($company, [$section['id']]))->where('subject_id', $subjectId)->pluck('teacher_id')->unique()->values()->all();
        $meta = [
            ...$this->names($company, collect([(object) ['level_id' => $section['level_id'], 'subject_id' => $subjectId]])),
            'section' => ['id' => $section['id'], 'name' => $section['name'], 'level_id' => $section['level_id']],
            'teachers' => array_values($this->academic->teacherNames($company, $teacherIds)),
            'may_plan' => $this->teaching->mayPlan($company, $unit, $request->user(), $section['id'], $subjectId),
            'today' => $this->place->today($company)->toDateString(),
        ];
        if ($syllabus === null) {
            return response()->json(['data' => null, 'meta' => $meta]);
        }
        $tree = $this->plans->tree($company, $syllabus);
        $rows = $this->plans->rows($company, $syllabus, $section['id']);
        $behindBefore = $this->plans->behindBefore($company, $unit);
        $links = $this->links->titles($company, $rows->pluck('lecture_id')->filter()->values()->all(), $rows->pluck('homework_id')->filter()->values()->all());
        $topics = $tree->sum(fn (array $item) => $item['topics']->count());

        return response()->json([
            'data' => $this->presenter->syllabus($syllabus, [
                'lessons' => $this->presenter->tree($tree, $rows, $behindBefore, $links),
                'summary' => $this->plans->summary($topics, $rows, $this->place->today($company), $behindBefore),
            ]),
            'meta' => $meta,
        ]);
    }
}
