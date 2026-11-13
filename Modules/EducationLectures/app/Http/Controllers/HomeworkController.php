<?php

namespace Modules\EducationLectures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationLectures\Exceptions\LectureException;
use Modules\EducationLectures\Http\ClassworkPresenter;
use Modules\EducationLectures\Http\Controllers\Concerns\NamesClasswork;
use Modules\EducationLectures\Http\Requests\CheckSubmissionRequest;
use Modules\EducationLectures\Http\Requests\HomeworkRequest;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\HomeworkFile;
use Modules\EducationLectures\Models\Submission;
use Modules\EducationLectures\Services\Classroom;
use Modules\EducationLectures\Services\Homeworks;
use Modules\EducationLectures\Services\Lectures;

/**
 * Homework at a unit for staff (education_lectures.view to read). Who
 * manages lectures sees all of it; others see the given homework of their
 * own sections and everything they gave. Giving needs .post for a subject
 * one teaches there (or .manage); answers are read and checked by who may
 * change the homework.
 */
class HomeworkController extends Controller
{
    use FindsVisibleOrganizations, NamesClasswork;

    public function __construct(
        private Classroom $classroom,
        private Homeworks $homeworks,
        private Lectures $lectures,
        private AcademicDirectory $academic,
        private ClassworkPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_lectures.view', $unit);
        $filters = $request->validate([
            'section_id' => ['nullable', 'string', 'size:26'], 'subject_id' => ['nullable', 'string', 'size:26'],
            'status' => ['nullable', 'in:'.implode(',', Homework::STATUSES)], 'mine' => ['nullable', 'boolean'],
            // Homework with answers still waiting for the teacher.
            'to_check' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $waiting = fn () => $this->classroom->query(Submission::class, $company)->where('status', 'submitted')->select('homework_id');
        $page = $this->visible($company, $unit, $request)
            ->when($filters['section_id'] ?? null, fn ($query, $id) => $query->where('section_id', $id))
            ->when($filters['subject_id'] ?? null, fn ($query, $id) => $query->where('subject_id', $id))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(filter_var($filters['mine'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->where('posted_by', $request->user()->getKey()))
            ->when(filter_var($filters['to_check'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->whereIn('id', $waiting()))
            ->orderByDesc('due_on')->orderByDesc('created_at')->paginate(PerPage::from($request, 20));
        $items = collect($page->items());
        $files = $this->classroom->query(HomeworkFile::class, $company)->whereIn('homework_id', $items->pluck('id'))->whereNull('submission_id')->orderBy('created_at')->get()->groupBy('homework_id');
        $answers = $this->classroom->query(Submission::class, $company)->whereIn('homework_id', $items->pluck('id'))->get(['homework_id', 'status', 'is_late'])->groupBy('homework_id');
        $sizes = [];

        return response()->json([
            'data' => $items->map(fn (Homework $homework) => $this->presenter->homework($company, $homework, $files[$homework->getKey()] ?? collect(), [
                'may_change' => $this->homeworks->mayChange($company, $unit, $request->user(), $homework),
                'counts' => $this->counts($answers[$homework->getKey()] ?? collect(), $sizes[$homework->section_id] ??= count($this->academic->sectionStudents($company, $homework->section_id))),
            ]))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), ...$this->names($company, $items)],
        ]);
    }

    public function show(Request $request, string $organization, string $homework): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);

        return $this->answer($company, $unit, $request, $this->find($company, $unit, $request, $homework));
    }

    public function store(HomeworkRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        if (! Gate::allows('education_lectures.post', $unit) && ! Gate::allows('education_lectures.manage', $unit)) {
            Gate::authorize('education_lectures.post', $unit);
        }
        $homework = $this->homeworks->save($company, $unit, null, $request->validated(), $request->user());

        return $this->answer($company, $unit, $request, $homework, $homework->wasRecentlyCreated ? 201 : 200);
    }

    public function update(HomeworkRequest $request, string $organization, string $homework): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $homework);

        return $this->answer($company, $unit, $request, $this->homeworks->save($company, $unit, $found, $request->validated(), $request->user()));
    }

    public function destroy(Request $request, string $organization, string $homework): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->homeworks->deleteDraft($company, $unit, $this->find($company, $unit, $request, $homework), $request->user());

        return response()->json(['data' => null, 'message' => __('education_lectures::homework.deleted')]);
    }

    /** publish, close, reopen */
    public function move(Request $request, string $organization, string $homework, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $homework);
        $version = (int) $request->validate(['base_version' => ['required', 'integer', 'min:1']])['base_version'];
        $moved = match ($step) {
            'publish' => $this->homeworks->publish($company, $unit, $found, $version, $request->user()),
            'close' => $this->homeworks->close($company, $unit, $found, $version, $request->user()),
            'reopen' => $this->homeworks->reopen($company, $unit, $found, $version, $request->user()),
        };

        return $this->answer($company, $unit, $request, $moved);
    }

    public function withdraw(Request $request, string $organization, string $homework): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $homework);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return $this->answer($company, $unit, $request, $this->homeworks->withdraw($company, $unit, $found, (int) $data['base_version'], trim($data['reason']), $request->user()));
    }

    public function addFile(Request $request, string $organization, string $homework): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $homework);
        $data = $request->validate(['file' => ['required', 'file']]);
        $this->homeworks->addFile($company, $unit, $found, $data['file'], $request->user());

        return $this->answer($company, $unit, $request, $found->refresh(), 201);
    }

    public function removeFile(Request $request, string $organization, string $homework, string $file): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $homework);
        $item = $this->classroom->query(HomeworkFile::class, $company)->where('homework_id', $found->getKey())->whereNull('submission_id')->whereKey($file)->first()
            ?? throw LectureException::notFound('file');
        $this->homeworks->removeFile($company, $unit, $found, $item, $request->user());

        return $this->answer($company, $unit, $request, $found);
    }

    /** Every student of the section with their answer (or none yet): the checking screen. */
    public function submissions(Request $request, string $organization, string $homework): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->checkable($company, $unit, $request, $homework);
        $answers = $this->classroom->query(Submission::class, $company)->where('homework_id', $found->getKey())->get()->keyBy('student_id');
        $files = $this->classroom->query(HomeworkFile::class, $company)->where('homework_id', $found->getKey())->whereNotNull('submission_id')->orderBy('created_at')->get()->groupBy('submission_id');
        $students = $this->academic->sectionStudents($company, $found->section_id);
        $rolls = $this->academic->rollNumbers($company, $found->session_id, array_column($students, 'id'));

        return response()->json([
            'data' => collect($students)->map(fn (array $student) => [
                'student' => ['id' => $student['id'], 'code' => $student['code'], 'name' => $student['name'], 'roll' => $rolls[$student['id']] ?? null],
                'submission' => isset($answers[$student['id']]) ? $this->presenter->submission($answers[$student['id']], $files[$answers[$student['id']]->getKey()] ?? collect()) : null,
            ])->sortBy(fn (array $row) => [$row['student']['roll'] === null ? 1 : 0, (int) $row['student']['roll'], $row['student']['name']])->values(),
            'meta' => ['homework' => $this->presenter->homework($company, $found, collect()), 'counts' => $this->counts($answers->values(), count($students))],
        ]);
    }

    public function check(CheckSubmissionRequest $request, string $organization, string $homework, string $submission): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->checkable($company, $unit, $request, $homework);
        $answer = $this->classroom->query(Submission::class, $company)->where('homework_id', $found->getKey())->whereKey($submission)->first()
            ?? throw LectureException::notFound('submission');
        $checked = $this->homeworks->check($company, $unit, $found, $answer, $request->validated(), $request->user());
        $files = $this->classroom->query(HomeworkFile::class, $company)->where('submission_id', $checked->getKey())->orderBy('created_at')->get();

        return response()->json(['data' => $this->presenter->submission($checked, $files)]);
    }

    /** Homework a person sees at a unit: who manages, all; others, the given homework of their sections and what they gave. */
    private function visible(Organization $company, Organization $unit, Request $request): Builder
    {
        $me = $request->user()->getKey();
        $sections = $this->lectures->visibleSections($company, $unit, $request->user());
        $manages = Gate::allows('education_lectures.manage', $unit);

        return $this->classroom->query(Homework::class, $company)->whereIn('unit_id', $this->classroom->subtreeIds($unit))
            ->when(! $manages, fn ($query) => $query->where(fn ($query) => $query->where('posted_by', $me)
                ->orWhere(fn ($query) => $query->whereIn('status', ['published', 'closed'])->when($sections !== null, fn ($query) => $query->whereIn('section_id', $sections)))));
    }

    private function find(Organization $company, Organization $unit, Request $request, string $id): Homework
    {
        Gate::authorize('education_lectures.view', $unit);

        return $this->visible($company, $unit, $request)->whereKey($id)->first() ?? throw LectureException::notFound('homework');
    }

    /** Homework whose answers this person reads and checks (who may change it). */
    private function checkable(Organization $company, Organization $unit, Request $request, string $id): Homework
    {
        $found = $this->find($company, $unit, $request, $id);
        if (! $this->homeworks->mayChange($company, $unit, $request->user(), $found)) {
            throw LectureException::notYourSubject();
        }

        return $found;
    }

    /**
     * @param  Collection<int, Submission>  $answers
     * @return array<string, int>
     */
    private function counts($answers, int $students): array
    {
        return [
            'students' => $students,
            'submitted' => $answers->count(),
            'late' => $answers->where('is_late', true)->count(),
            'to_check' => $answers->where('status', 'submitted')->count(),
            'checked' => $answers->where('status', 'checked')->count(),
            'redo' => $answers->where('status', 'redo')->count(),
        ];
    }

    private function answer(Organization $company, Organization $unit, Request $request, Homework $homework, int $status = 200): JsonResponse
    {
        $files = $this->classroom->query(HomeworkFile::class, $company)->where('homework_id', $homework->getKey())->whereNull('submission_id')->orderBy('created_at')->get();

        return response()->json(['data' => $this->presenter->homework($company, $homework, $files, [
            'may_change' => $this->homeworks->mayChange($company, $unit, $request->user(), $homework),
        ]), 'meta' => $this->names($company, collect([$homework]))], $status);
    }
}
