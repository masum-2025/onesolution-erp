<?php

namespace Modules\LessonPlans\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Exceptions\LessonPlanException;
use Modules\LessonPlans\Http\Controllers\Concerns\InLessonPlans;
use Modules\LessonPlans\Http\LessonPlanPresenter;
use Modules\LessonPlans\Http\Requests\LessonRequest;
use Modules\LessonPlans\Http\Requests\SyllabusRequest;
use Modules\LessonPlans\Http\Requests\TitlesRequest;
use Modules\LessonPlans\Http\Requests\TopicRequest;
use Modules\LessonPlans\Models\Lesson;
use Modules\LessonPlans\Models\Syllabus;
use Modules\LessonPlans\Models\Topic;
use Modules\LessonPlans\Services\Links;
use Modules\LessonPlans\Services\Place;
use Modules\LessonPlans\Services\Plans;
use Modules\LessonPlans\Services\Syllabi;
use Modules\LessonPlans\Services\Teaching;

/**
 * Syllabi at a unit. Reading needs lesson_plans.view (a syllabus is the
 * institution's, not private to a teacher). Writing is checked per class
 * and subject by Teaching::mayEditSyllabus.
 */
class SyllabusController extends Controller
{
    use FindsVisibleOrganizations, InLessonPlans;

    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private Syllabi $syllabi,
        private Plans $plans,
        private Links $links,
        private LessonPlanPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** What the screens need once: what the person may do, the rules, the sessions, the classes with their subjects and the sections they see. */
    public function setup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('lesson_plans.view', $unit);
        $data = $request->validate(['session_id' => ['nullable', 'string', 'size:26']]);
        $user = $request->user();
        $context = $this->contexts->forOrganization($unit);
        $sessions = collect($this->academic->sessions($company));
        $session = isset($data['session_id']) ? $sessions->firstWhere('id', $data['session_id']) : ($sessions->firstWhere('status', 'open') ?? $sessions->first());
        $visible = $this->teaching->visibleSections($company, $unit, $user);
        $sections = $session === null ? collect() : collect($this->academic->sessionSections($company, $session['id'], $this->place->subtreeIds($unit)))
            ->when($visible !== null, fn ($all) => $all->whereIn('id', $visible))->values();
        $curricula = [];
        $levels = collect($this->academic->levels($company));
        foreach ($session === null ? [] : $levels as $level) {
            $curricula[$level['id']] = array_values(array_unique(array_column($this->academic->curriculum($company, $level['id'], $session['id']), 'subject_id')));
        }
        $names = $this->academic->subjects($company, array_values(array_unique(array_merge([], ...array_values($curricula)))));
        $subjects = fn (string $levelId, callable $may) => collect($curricula[$levelId] ?? [])->filter(fn (string $id) => isset($names[$id]))
            ->map(fn (string $id) => ['id' => $id, 'code' => $names[$id]['code'], 'name' => $names[$id]['name'], ...$may($id)])->values();
        $manages = $this->teaching->manages($unit, $user);

        return response()->json(['data' => [
            'can' => [
                'view' => true,
                'plan' => $manages || Gate::allows('lesson_plans.plan', $unit),
                'manage' => $manages,
            ],
            'rules' => [
                'behind_days' => (int) $this->rules->get('lesson_plans.behind_days', $context),
                'share_with_families' => (bool) $this->rules->get('lesson_plans.share_with_families', $context),
                'teacher_edits_syllabus' => (bool) $this->rules->get('lesson_plans.teacher_edits_syllabus', $context),
                'max_file_kb' => (int) $this->rules->get('lesson_plans.max_file_kb', $context),
            ],
            'file_types' => array_keys(Syllabi::MIME_TYPES),
            'links_available' => $this->links->available($company),
            'today' => $this->place->today($company)->toDateString(),
            'sessions' => $sessions->map(fn (array $row) => ['id' => $row['id'], 'name' => $row['name'], 'status' => $row['status']])->values(),
            'session' => $session === null ? null : ['id' => $session['id'], 'name' => $session['name'], 'starts_on' => $session['starts_on'], 'ends_on' => $session['ends_on']],
            'levels' => $session === null ? [] : $levels->filter(fn (array $level) => ($curricula[$level['id']] ?? []) !== [])->map(fn (array $level) => [
                'id' => $level['id'], 'name' => $level['name'],
                'subjects' => $subjects($level['id'], fn (string $id) => ['may_edit' => $this->teaching->mayEditSyllabus($company, $unit, $user, $level['id'], $id)]),
            ])->values(),
            'sections' => $sections->map(fn (array $section) => [
                'id' => $section['id'], 'name' => $section['name'], 'level_id' => $section['level_id'],
                'level' => $levels->firstWhere('id', $section['level_id'])['name'] ?? null,
                'subjects' => $subjects($section['level_id'], fn (string $id) => ['may_plan' => $this->teaching->mayPlan($company, $unit, $user, $section['id'], $id)]),
            ])->values(),
        ]]);
    }

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('lesson_plans.view', $unit);
        $filters = $request->validate([
            'session_id' => ['nullable', 'string', 'size:26'], 'level_id' => ['nullable', 'string', 'size:26'], 'subject_id' => ['nullable', 'string', 'size:26'],
        ]);
        $syllabi = $this->place->query(Syllabus::class, $company)
            ->when($filters['session_id'] ?? null, fn ($query, $id) => $query->where('session_id', $id))
            ->when($filters['level_id'] ?? null, fn ($query, $id) => $query->where('level_id', $id))
            ->when($filters['subject_id'] ?? null, fn ($query, $id) => $query->where('subject_id', $id))
            ->orderBy('level_id')->orderBy('subject_id')->limit(500)->get();
        $lessons = $this->place->query(Lesson::class, $company)->whereIn('syllabus_id', $syllabi->pluck('id'))->get(['syllabus_id'])->countBy('syllabus_id');
        $topics = $this->place->query(Topic::class, $company)->whereIn('syllabus_id', $syllabi->pluck('id'))->get(['syllabus_id'])->countBy('syllabus_id');

        return response()->json([
            'data' => $syllabi->map(fn (Syllabus $syllabus) => $this->presenter->syllabus($syllabus, [
                'lessons' => (int) ($lessons[$syllabus->getKey()] ?? 0), 'topics' => (int) ($topics[$syllabus->getKey()] ?? 0),
                'may_edit' => $this->teaching->mayEditSyllabus($company, $unit, $request->user(), $syllabus->level_id, $syllabus->subject_id),
            ]))->values(),
            'meta' => $this->names($company, $syllabi),
        ]);
    }

    public function show(Request $request, string $organization, string $syllabus): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('lesson_plans.view', $unit);

        return $this->answer($company, $unit, $request, $this->find($company, $syllabus));
    }

    public function store(SyllabusRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        $data = $request->validated();
        $data['session_id'] ??= collect($this->academic->sessions($company))->firstWhere('status', 'open')['id'] ?? throw LessonPlanException::notFound('session');

        return $this->answer($company, $unit, $request, $this->syllabi->create($company, $unit, $data, $request->user()), 201);
    }

    public function update(SyllabusRequest $request, string $organization, string $syllabus): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        $data = $request->validated();

        return $this->answer($company, $unit, $request, $this->syllabi->updateNote($company, $unit, $this->find($company, $syllabus), $data['note'] ?? null, (int) $data['base_version'], $request->user()));
    }

    public function destroy(Request $request, string $organization, string $syllabus): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        $this->syllabi->delete($company, $unit, $this->find($company, $syllabus), $request->user());

        return response()->json(['data' => null, 'message' => __('lesson_plans::lesson_plans.syllabus_deleted')]);
    }

    public function addLessons(TitlesRequest $request, string $organization, string $syllabus): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        $found = $this->find($company, $syllabus);
        $this->syllabi->addLessons($company, $unit, $found, $request->validated('titles'), $request->user());

        return $this->answer($company, $unit, $request, $found->refresh(), 201);
    }

    public function updateLesson(LessonRequest $request, string $organization, string $lesson): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        [$found, $syllabus] = $this->lesson($company, $lesson);
        $data = $request->validated();
        $this->syllabi->updateLesson($company, $unit, $syllabus, $found, $data, (int) $data['base_version'], $request->user());

        return $this->answer($company, $unit, $request, $syllabus);
    }

    public function destroyLesson(Request $request, string $organization, string $lesson): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        [$found, $syllabus] = $this->lesson($company, $lesson);
        $this->syllabi->deleteLesson($company, $unit, $syllabus, $found, $request->user());

        return $this->answer($company, $unit, $request, $syllabus);
    }

    public function addTopics(TitlesRequest $request, string $organization, string $lesson): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        [$found, $syllabus] = $this->lesson($company, $lesson);
        $data = $request->validated();
        $this->syllabi->addTopics($company, $unit, $syllabus, $found, $data['titles'], $data['periods'] ?? null, $request->user());

        return $this->answer($company, $unit, $request, $syllabus, 201);
    }

    public function updateTopic(TopicRequest $request, string $organization, string $topic): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        [$found, $syllabus] = $this->topic($company, $topic);
        $data = $request->validated();
        $this->syllabi->updateTopic($company, $unit, $syllabus, $found, $data, (int) $data['base_version'], $request->user());

        return $this->answer($company, $unit, $request, $syllabus);
    }

    public function destroyTopic(Request $request, string $organization, string $topic): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        [$found, $syllabus] = $this->topic($company, $topic);
        $this->syllabi->deleteTopic($company, $unit, $syllabus, $found, $request->user());

        return $this->answer($company, $unit, $request, $syllabus);
    }

    public function setFile(Request $request, string $organization, string $syllabus): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);
        $found = $this->find($company, $syllabus);
        $data = $request->validate(['file' => ['required', 'file']]);

        return $this->answer($company, $unit, $request, $this->syllabi->setFile($company, $unit, $found, $data['file'], $request->user()));
    }

    public function removeFile(Request $request, string $organization, string $syllabus): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayWriteAny($unit);

        return $this->answer($company, $unit, $request, $this->syllabi->removeFile($company, $unit, $this->find($company, $syllabus), $request->user()));
    }

    /** Writing needs plan or manage at the unit; the class and subject are checked in Syllabi. */
    private function mayWriteAny(Organization $unit): void
    {
        if (! Gate::allows('lesson_plans.manage', $unit)) {
            Gate::authorize('lesson_plans.plan', $unit);
        }
    }

    private function find(Organization $company, string $id): Syllabus
    {
        return $this->place->query(Syllabus::class, $company)->whereKey($id)->first() ?? throw LessonPlanException::notFound('syllabus');
    }

    /** @return array{0: Lesson, 1: Syllabus} */
    private function lesson(Organization $company, string $id): array
    {
        $lesson = $this->place->query(Lesson::class, $company)->whereKey($id)->first() ?? throw LessonPlanException::notFound('lesson');

        return [$lesson, $this->find($company, $lesson->syllabus_id)];
    }

    /** @return array{0: Topic, 1: Syllabus} */
    private function topic(Organization $company, string $id): array
    {
        $topic = $this->place->query(Topic::class, $company)->whereKey($id)->first() ?? throw LessonPlanException::notFound('topic');

        return [$topic, $this->find($company, $topic->syllabus_id)];
    }

    private function answer(Organization $company, Organization $unit, Request $request, Syllabus $syllabus, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => $this->presenter->syllabus($syllabus, [
                'may_edit' => $this->teaching->mayEditSyllabus($company, $unit, $request->user(), $syllabus->level_id, $syllabus->subject_id),
                'lessons' => $this->presenter->tree($this->plans->tree($company, $syllabus)),
            ]),
            'meta' => $this->names($company, collect([$syllabus])),
        ], $status);
    }
}
