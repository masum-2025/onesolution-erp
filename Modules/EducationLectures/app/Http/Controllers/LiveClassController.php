<?php

namespace Modules\EducationLectures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationLectures\Exceptions\LectureException;
use Modules\EducationLectures\Http\ClassworkPresenter;
use Modules\EducationLectures\Http\Controllers\Concerns\NamesClasswork;
use Modules\EducationLectures\Http\Requests\LiveAttendanceRequest;
use Modules\EducationLectures\Http\Requests\LiveClassRequest;
use Modules\EducationLectures\Models\LiveAttendance;
use Modules\EducationLectures\Models\LiveClass;
use Modules\EducationLectures\Services\Classroom;
use Modules\EducationLectures\Services\Lectures;
use Modules\EducationLectures\Services\LiveClasses;

/**
 * Live classes at a unit for staff (education_lectures.view to read): who
 * manages lectures sees all; others the classes of their own sections and
 * the ones they scheduled. Scheduling needs .post for a subject one
 * teaches there (or .manage); attendance is taken by who may change it.
 */
class LiveClassController extends Controller
{
    use FindsVisibleOrganizations, NamesClasswork;

    public function __construct(
        private Classroom $classroom,
        private LiveClasses $live,
        private Lectures $lectures,
        private AcademicDirectory $academic,
        private ClassworkPresenter $presenter,
    ) {}

    /** Classes from a day to a day (the institution's days; by default from a week ago). */
    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_lectures.view', $unit);
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'section_id' => ['nullable', 'string', 'size:26'], 'subject_id' => ['nullable', 'string', 'size:26'],
            'status' => ['nullable', 'in:'.implode(',', LiveClass::STATUSES)], 'mine' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $timezone = $this->classroom->timezone($company);
        $from = CarbonImmutable::parse($filters['from'] ?? $this->classroom->today($company)->subDays(7)->toDateString(), $timezone)->utc();
        $page = $this->visible($company, $unit, $request)
            ->where('ends_at', '>', $from)
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('starts_at', '<', CarbonImmutable::parse($to, $timezone)->addDay()->utc()))
            ->when($filters['section_id'] ?? null, fn ($query, $id) => $query->where('section_id', $id))
            ->when($filters['subject_id'] ?? null, fn ($query, $id) => $query->where('subject_id', $id))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(filter_var($filters['mine'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->where('posted_by', $request->user()->getKey()))
            ->orderBy('starts_at')->paginate(PerPage::from($request, 50));
        $items = collect($page->items());
        $present = $this->classroom->query(LiveAttendance::class, $company)->whereIn('live_class_id', $items->pluck('id'))
            ->where(fn ($query) => $query->where('status', 'present')->orWhere(fn ($query) => $query->whereNull('status')->whereNotNull('joined_at')))
            ->get(['live_class_id'])->countBy('live_class_id');

        return response()->json([
            'data' => $items->map(fn (LiveClass $class) => $this->presenter->liveClass($company, $class, true, [
                'may_change' => $this->live->mayChange($company, $unit, $request->user(), $class),
                'present' => $present[$class->getKey()] ?? 0,
            ]))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), ...$this->names($company, $items)],
        ]);
    }

    public function show(Request $request, string $organization, string $liveClass): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);

        return $this->answer($company, $unit, $request, $this->find($company, $unit, $request, $liveClass));
    }

    public function store(LiveClassRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        if (! Gate::allows('education_lectures.post', $unit) && ! Gate::allows('education_lectures.manage', $unit)) {
            Gate::authorize('education_lectures.post', $unit);
        }
        $class = $this->live->save($company, $unit, null, $request->validated(), $request->user());
        if ($class->wasRecentlyCreated) {
            $this->live->announce($company, $class);
        }

        return $this->answer($company, $unit, $request, $class, $class->wasRecentlyCreated ? 201 : 200);
    }

    public function update(LiveClassRequest $request, string $organization, string $liveClass): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $liveClass);

        return $this->answer($company, $unit, $request, $this->live->save($company, $unit, $found, $request->validated(), $request->user()));
    }

    public function cancel(Request $request, string $organization, string $liveClass): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $liveClass);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return $this->answer($company, $unit, $request, $this->live->cancel($company, $unit, $found, (int) $data['base_version'], trim($data['reason']), $request->user()));
    }

    /** The section's students with when they joined and what the teacher marked. */
    public function attendance(Request $request, string $organization, string $liveClass): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->changeable($company, $unit, $request, $liveClass);
        $rows = $this->classroom->query(LiveAttendance::class, $company)->where('live_class_id', $found->getKey())->get()->keyBy('student_id');
        $students = $this->academic->sectionStudents($company, $found->section_id);
        $rolls = $this->academic->rollNumbers($company, $found->session_id, array_column($students, 'id'));

        return response()->json([
            'data' => collect($students)->map(fn (array $student) => [
                'student' => ['id' => $student['id'], 'code' => $student['code'], 'name' => $student['name'], 'roll' => $rolls[$student['id']] ?? null],
                'joined_at' => ($rows[$student['id']] ?? null)?->joined_at?->toIso8601String(),
                'status' => ($rows[$student['id']] ?? null)?->status,
            ])->sortBy(fn (array $row) => [$row['student']['roll'] === null ? 1 : 0, (int) $row['student']['roll'], $row['student']['name']])->values(),
            'meta' => ['live_class' => $this->presenter->liveClass($company, $found, true)],
        ]);
    }

    public function markAttendance(LiveAttendanceRequest $request, string $organization, string $liveClass): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->changeable($company, $unit, $request, $liveClass);
        $changed = $this->live->markAttendance($company, $unit, $found, $request->validated()['marks'], $request->user());

        return response()->json(['data' => ['changed' => $changed], 'message' => __('education_lectures::live.attendance_saved')]);
    }

    /** Classes a person sees at a unit: who manages, all; others, their sections' and the ones they scheduled. */
    private function visible(Organization $company, Organization $unit, Request $request): Builder
    {
        $me = $request->user()->getKey();
        $sections = $this->lectures->visibleSections($company, $unit, $request->user());

        return $this->classroom->query(LiveClass::class, $company)->whereIn('unit_id', $this->classroom->subtreeIds($unit))
            ->when($sections !== null, fn ($query) => $query->where(fn ($query) => $query->where('posted_by', $me)->orWhereIn('section_id', $sections)));
    }

    private function find(Organization $company, Organization $unit, Request $request, string $id): LiveClass
    {
        Gate::authorize('education_lectures.view', $unit);

        return $this->visible($company, $unit, $request)->whereKey($id)->first() ?? throw LectureException::notFound('live_class');
    }

    private function changeable(Organization $company, Organization $unit, Request $request, string $id): LiveClass
    {
        $found = $this->find($company, $unit, $request, $id);
        if (! $this->live->mayChange($company, $unit, $request->user(), $found)) {
            throw LectureException::notYourSubject();
        }

        return $found;
    }

    private function answer(Organization $company, Organization $unit, Request $request, LiveClass $class, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->liveClass($company, $class, true, [
            'may_change' => $this->live->mayChange($company, $unit, $request->user(), $class),
        ]), 'meta' => $this->names($company, collect([$class]))], $status);
    }
}
