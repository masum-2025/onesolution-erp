<?php

namespace Modules\OnlineExam\Http\Controllers;

use App\Http\Controllers\Controller;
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
use Modules\OnlineExam\Http\Requests\QuestionRequest;
use Modules\OnlineExam\Models\Answer;
use Modules\OnlineExam\Models\Question;
use Modules\OnlineExam\Models\QuestionOption;
use Modules\OnlineExam\Models\TestQuestion;
use Modules\OnlineExam\Services\Place;
use Modules\OnlineExam\Services\Questions;
use Modules\OnlineExam\Services\Teaching;

/**
 * The question bank at a unit. Questions are the test's secret, so only
 * who writes them reads them: online_exam.manage, every class and subject;
 * online_exam.write, the subjects one teaches. Viewing tests alone does
 * not open the bank.
 */
class QuestionController extends Controller
{
    use FindsVisibleOrganizations, InOnlineExam;

    public function __construct(
        private Place $place,
        private Questions $questions,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private OnlineExamPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $filters = $request->validate([
            'level_id' => ['nullable', 'string', 'size:26'], 'subject_id' => ['nullable', 'string', 'size:26'],
            'difficulty' => ['nullable', 'in:'.implode(',', Question::DIFFICULTIES)], 'type' => ['nullable', 'in:'.implode(',', Question::TYPES)],
            'active' => ['nullable', 'boolean'], 'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->visible($company, $unit, $request)
            ->when($filters['level_id'] ?? null, fn ($query, $id) => $query->where('level_id', $id))
            ->when($filters['subject_id'] ?? null, fn ($query, $id) => $query->where('subject_id', $id))
            ->when($filters['difficulty'] ?? null, fn ($query, $value) => $query->where('difficulty', $value))
            ->when($filters['type'] ?? null, fn ($query, $value) => $query->where('type', $value))
            ->when(array_key_exists('active', $filters) && $filters['active'] !== null, fn ($query) => $query->where('is_active', filter_var($filters['active'], FILTER_VALIDATE_BOOL)))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', fn ($query) => $query->where('body', 'like', '%'.addcslashes(trim($filters['search']), '%_\\').'%'))
            ->orderByDesc('created_at')->paginate(PerPage::from($request, 20));
        $items = collect($page->items());
        $options = $this->place->query(QuestionOption::class, $company)->whereIn('question_id', $items->pluck('id'))->orderBy('sort_order')->get()->groupBy('question_id');
        $used = array_flip([
            ...$this->place->query(TestQuestion::class, $company)->whereIn('question_id', $items->pluck('id'))->pluck('question_id')->all(),
            ...$this->place->query(Answer::class, $company)->whereIn('question_id', $items->pluck('id'))->distinct()->pluck('question_id')->all(),
        ]);

        return response()->json([
            'data' => $items->map(fn (Question $question) => $this->presenter->question($question, $options[$question->getKey()] ?? collect(), ['used' => isset($used[$question->getKey()])]))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), ...$this->names($company, $items)],
        ]);
    }

    public function show(Request $request, string $organization, string $question): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);

        return $this->answer($company, $this->find($company, $unit, $request, $question));
    }

    public function store(QuestionRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->authorizeWriting($unit, $request);
        $question = $this->questions->save($company, $unit, null, $request->validated(), $request->user());

        return $this->answer($company, $question, $question->wasRecentlyCreated ? 201 : 200);
    }

    public function update(QuestionRequest $request, string $organization, string $question): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $question);

        return $this->answer($company, $this->questions->save($company, $unit, $found, $request->validated(), $request->user()));
    }

    public function destroy(Request $request, string $organization, string $question): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->questions->delete($company, $unit, $this->find($company, $unit, $request, $question), $request->user());

        return response()->json(['data' => null, 'message' => __('online_exam::exams.question_deleted')]);
    }

    public function setImage(Request $request, string $organization, string $question): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $question);
        $data = $request->validate(['image' => ['required', 'file']]);

        return $this->answer($company, $this->questions->setImage($company, $unit, $found, $data['image'], $request->user()));
    }

    public function removeImage(Request $request, string $organization, string $question): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $question);

        return $this->answer($company, $this->questions->removeImage($company, $unit, $found, $request->user()));
    }

    /** Questions a person reads: who manages, the whole bank; a writer, the classes and subjects they teach. */
    private function visible(Organization $company, Organization $unit, Request $request): Builder
    {
        $this->authorizeWriting($unit, $request);
        $pairs = $this->teaching->pairs($company, $unit, $request->user());

        return $this->questions->bank($company, $unit)
            ->when($pairs !== null, fn ($query) => $query->where(function ($query) use ($pairs) {
                $query->whereIn('id', []);
                foreach ($pairs as $pair) {
                    $query->orWhere(fn ($query) => $query->where('level_id', $pair['level_id'])->where('subject_id', $pair['subject_id']));
                }
            }));
    }

    private function authorizeWriting(Organization $unit, Request $request): void
    {
        if (! $this->teaching->manages($unit, $request->user())) {
            Gate::authorize('online_exam.write', $unit);
        }
    }

    private function find(Organization $company, Organization $unit, Request $request, string $id): Question
    {
        return $this->visible($company, $unit, $request)->whereKey($id)->first() ?? throw OnlineExamException::notFound('question');
    }

    private function answer(Organization $company, Question $question, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->question($question, $this->questions->options($company, $question), [
            'used' => $this->questions->used($company, $question),
        ]), 'meta' => $this->names($company, collect([$question]))], $status);
    }
}
