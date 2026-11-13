<?php

namespace Modules\OnlineExam\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Http\Controllers\Concerns\InOnlineExam;
use Modules\OnlineExam\Http\OnlineExamPresenter;
use Modules\OnlineExam\Http\Requests\TestRequest;
use Modules\OnlineExam\Models\Instruction;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Models\Question;
use Modules\OnlineExam\Models\QuestionOption;
use Modules\OnlineExam\Models\TestSection;
use Modules\OnlineExam\Services\Attempts;
use Modules\OnlineExam\Services\ExamLink;
use Modules\OnlineExam\Services\Place;
use Modules\OnlineExam\Services\Questions;
use Modules\OnlineExam\Services\Teaching;
use Modules\OnlineExam\Services\Tests;

/**
 * Online tests at a unit for staff (online_exam.view to read). Who manages
 * sees every test; others see tests of the sections Education lets them
 * see and the tests they set. Setting one needs online_exam.write for a
 * subject one teaches in every chosen section (or online_exam.manage).
 */
class TestController extends Controller
{
    use FindsVisibleOrganizations, InOnlineExam;

    public function __construct(
        private Place $place,
        private Tests $tests,
        private Attempts $attempts,
        private Questions $questions,
        private Teaching $teaching,
        private ExamLink $examLink,
        private AcademicDirectory $academic,
        private OnlineExamPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** What the screens need once: what the person may do, the rules, the open session's sections, classes and subjects. */
    public function setup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('online_exam.view', $unit);
        $context = $this->contexts->forOrganization($unit);
        $session = collect($this->academic->sessions($company))->firstWhere('status', 'open');
        $visible = $this->academic->visibleSections($company, $unit, $request->user());
        $sections = $session === null ? collect() : collect($this->academic->sessionSections($company, $session['id'], $this->place->subtreeIds($unit)))
            ->when($visible !== null && ! $this->teaching->manages($unit, $request->user()), fn ($all) => $all->whereIn('id', $visible))->values();

        return response()->json(['data' => [
            'can' => [
                'view' => true,
                'write' => Gate::allows('online_exam.write', $unit) || $this->teaching->manages($unit, $request->user()),
                'manage' => $this->teaching->manages($unit, $request->user()),
                'mark' => Gate::allows('online_exam.mark', $unit),
            ],
            // Class and subject pairs the person writes for (null: all).
            'teaches' => $this->teaching->pairs($company, $unit, $request->user()),
            'rules' => [
                'max_attempts_default' => (int) $this->rules->get('online_exam.max_attempts_default', $context),
                'default_minutes' => (int) $this->rules->get('online_exam.default_minutes', $context),
                'show_answers_after' => (string) $this->rules->get('online_exam.show_answers_after', $context),
                'grace_seconds' => (int) $this->rules->get('online_exam.grace_seconds', $context),
                'attempt_counts' => (string) $this->rules->get('online_exam.attempt_counts', $context),
                'image_max_kb' => (int) $this->rules->get('online_exam.image_max_kb', $context),
            ],
            'session' => $session,
            'sections' => $sections->map(fn (array $section) => [...array_intersect_key($section, array_flip(['id', 'unit_id', 'level_id', 'name', 'students']))])->all(),
            'levels' => collect($this->academic->levels($company))->map(fn (array $level) => ['id' => $level['id'], 'name' => $level['name']])->values()->all(),
            'subjects' => collect($this->academic->allSubjects($company))->map(fn (array $subject) => ['id' => $subject['id'], 'code' => $subject['code'], 'name' => $subject['name']])->values()->all(),
            'instructions' => $this->place->query(Instruction::class, $company)->whereIn('unit_id', $this->questions->bankUnits($unit))->where('is_active', true)
                ->orderBy('title')->get(['id', 'title'])->map(fn (Instruction $row) => $row->only(['id', 'title']))->all(),
            'exams_link' => $this->examLink->available($company),
        ]]);
    }

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('online_exam.view', $unit);
        $filters = $request->validate([
            'level_id' => ['nullable', 'string', 'size:26'], 'subject_id' => ['nullable', 'string', 'size:26'], 'section_id' => ['nullable', 'string', 'size:26'],
            'status' => ['nullable', 'in:'.implode(',', OnlineTest::STATUSES)], 'mine' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->visible($company, $unit, $request)
            ->when($filters['level_id'] ?? null, fn ($query, $id) => $query->where('level_id', $id))
            ->when($filters['subject_id'] ?? null, fn ($query, $id) => $query->where('subject_id', $id))
            ->when($filters['section_id'] ?? null, fn ($query, $id) => $query->whereIn('id', $this->place->query(TestSection::class, $company)->where('section_id', $id)->select('test_id')))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(filter_var($filters['mine'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->where('created_by', $request->user()->getKey()))
            ->orderByDesc('opens_at')->paginate(PerPage::from($request, 20));
        $items = collect($page->items());
        $data = $items->map(fn (OnlineTest $test) => $this->presenter->test($company, $test, ['may_change' => $this->tests->mayChange($company, $unit, $request->user(), $test)]))->values();

        return response()->json([
            'data' => $data,
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), ...$this->names($company, $items, $data->pluck('section_ids')->flatten()->all())],
        ]);
    }

    public function show(Request $request, string $organization, string $test): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);

        return $this->answer($company, $unit, $request, $this->find($company, $unit, $request, $test));
    }

    public function store(TestRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        if (! Gate::allows('online_exam.write', $unit) && ! $this->teaching->manages($unit, $request->user())) {
            Gate::authorize('online_exam.write', $unit);
        }
        $test = $this->tests->save($company, $unit, null, $request->validated(), $request->user());

        return $this->answer($company, $unit, $request, $test, $test->wasRecentlyCreated ? 201 : 200);
    }

    public function update(TestRequest $request, string $organization, string $test): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $test);

        return $this->answer($company, $unit, $request, $this->tests->save($company, $unit, $found, $request->validated(), $request->user()));
    }

    public function destroy(Request $request, string $organization, string $test): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->tests->deleteDraft($company, $unit, $this->find($company, $unit, $request, $test), $request->user());

        return response()->json(['data' => null, 'message' => __('online_exam::exams.test_deleted')]);
    }

    /** publish, close */
    public function move(Request $request, string $organization, string $test, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $test);
        $version = (int) $request->validate(['base_version' => ['required', 'integer', 'min:1']])['base_version'];
        $moved = $step === 'publish'
            ? $this->tests->publish($company, $unit, $found, $version, $request->user())
            : $this->tests->close($company, $unit, $found, $version, $request->user(), $this->attempts);

        return $this->answer($company, $unit, $request, $moved);
    }

    /** Tests a person sees at a unit: who manages, all; others, tests of their sections and those they set. */
    private function visible(Organization $company, Organization $unit, Request $request): Builder
    {
        $manages = $this->teaching->manages($unit, $request->user());
        $sections = $manages ? null : $this->academic->visibleSections($company, $unit, $request->user());

        return $this->place->query(OnlineTest::class, $company)->whereIn('unit_id', $this->place->subtreeIds($unit))
            ->when($sections !== null, fn ($query) => $query->where(fn ($query) => $query->where('created_by', $request->user()->getKey())
                ->orWhereIn('id', $this->place->query(TestSection::class, $company)->whereIn('section_id', $sections)->select('test_id'))));
    }

    private function find(Organization $company, Organization $unit, Request $request, string $id): OnlineTest
    {
        Gate::authorize('online_exam.view', $unit);

        return $this->visible($company, $unit, $request)->whereKey($id)->first() ?? throw OnlineExamException::notFound('test');
    }

    private function answer(Organization $company, Organization $unit, Request $request, OnlineTest $test, int $status = 200): JsonResponse
    {
        $mayChange = $this->tests->mayChange($company, $unit, $request->user(), $test);
        $picked = $this->tests->picked($company, $test);
        $questions = $mayChange || Gate::allows('online_exam.mark', $unit)
            ? $this->place->query(Question::class, $company)->whereKey($picked->pluck('question_id'))->get()->keyBy('id')
            : collect();
        $options = $questions->isEmpty() ? collect() : $this->place->query(QuestionOption::class, $company)->whereIn('question_id', $questions->keys())->orderBy('sort_order')->get()->groupBy('question_id');
        $data = $this->presenter->test($company, $test, [
            'may_change' => $mayChange,
            // The picked questions (with answers) only for who may change or mark the test.
            'questions' => $questions->isEmpty() ? [] : $picked->filter(fn ($row) => isset($questions[$row->question_id]))->map(fn ($row) => $this->presenter->question(
                $questions[$row->question_id], $options[$row->question_id] ?? collect(), ['test_marks_centi' => $row->marks_centi],
            ))->values()->all(),
        ]);

        return response()->json(['data' => $data, 'meta' => $this->names($company, collect([$test]), $data['section_ids'])], $status);
    }
}
