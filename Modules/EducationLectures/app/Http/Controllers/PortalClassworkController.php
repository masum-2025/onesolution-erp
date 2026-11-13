<?php

namespace Modules\EducationLectures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationLectures\Exceptions\LectureException;
use Modules\EducationLectures\Http\ClassworkPresenter;
use Modules\EducationLectures\Http\Requests\SubmissionRequest;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\HomeworkFile;
use Modules\EducationLectures\Models\LiveClass;
use Modules\EducationLectures\Models\Submission;
use Modules\EducationLectures\Services\Classroom;
use Modules\EducationLectures\Services\Homeworks;
use Modules\EducationLectures\Services\LiveClasses;
use Modules\EducationLectures\Services\PortalStudents;
use Modules\EducationLectures\Services\Uploads;

/**
 * Homework and live classes in the client's portal (B2B2C), for the
 * section the student studies in now. The student (their "self" link)
 * answers homework; a guardian (?record=, a child they are linked to)
 * reads what is pending and the marks. Either may open a live class's
 * link while it is open (a young child often joins on a parent's phone);
 * joining records the student came. Anything else is the same 404.
 */
class PortalClassworkController extends Controller
{
    public function __construct(
        private PortalStudents $portalStudents,
        private Classroom $classroom,
        private Homeworks $homeworks,
        private LiveClasses $live,
        private AcademicDirectory $academic,
        private ClassworkPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** pending: given, open and not answered (or sent back); done: the rest. */
    public function homework(Request $request): JsonResponse
    {
        $data = $request->validate([
            'record' => ['nullable', 'string', 'size:26'], 'show' => ['nullable', 'in:pending,done,all'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        ['company' => $company, 'student' => $student, 'enrollment' => $enrollment] = $this->portalStudents->resolve($data['record'] ?? null);
        $answered = fn () => $this->classroom->query(Submission::class, $company)->where('student_id', $student['id'])->where('status', '!=', 'redo')->select('homework_id');
        $show = $data['show'] ?? 'all';
        $page = $this->classroom->query(Homework::class, $company)->where('section_id', $enrollment['section_id'])->whereIn('status', ['published', 'closed'])
            ->when($show === 'pending', fn ($query) => $query->where('status', 'published')->whereNotIn('id', $answered()))
            ->when($show === 'done', fn ($query) => $query->where(fn ($query) => $query->where('status', 'closed')->orWhereIn('id', $answered())))
            ->orderBy($show === 'pending' ? 'due_on' : 'given_on', $show === 'pending' ? 'asc' : 'desc')->orderByDesc('created_at')
            ->paginate(PerPage::from($request, 20));
        $items = collect($page->items());
        $answers = $this->classroom->query(Submission::class, $company)->where('student_id', $student['id'])->whereIn('homework_id', $items->pluck('id'))->get()->keyBy('homework_id');
        $files = $this->classroom->query(HomeworkFile::class, $company)->whereIn('homework_id', $items->pluck('id'))
            ->where(fn ($query) => $query->whereNull('submission_id')->orWhereIn('submission_id', $answers->pluck('id')))->orderBy('created_at')->get();
        $pending = $this->classroom->query(Homework::class, $company)->where('section_id', $enrollment['section_id'])->where('status', 'published')->whereNotIn('id', $answered())->count();
        $context = $this->contexts->forOrganization(Organization::query()->find($enrollment['unit_id']) ?? $company);

        return response()->json([
            'data' => $items->map(fn (Homework $homework) => $this->presenter->homework($company, $homework, $files->where('homework_id', $homework->getKey())->whereNull('submission_id'), [
                'submission' => isset($answers[$homework->getKey()])
                    ? $this->presenter->submission($answers[$homework->getKey()], $files->where('submission_id', $answers[$homework->getKey()]->getKey()))
                    : null,
            ]))->values(),
            'meta' => [
                'total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'pending' => $pending,
                'student' => ['id' => $student['id'], 'name' => $student['name']],
                // Only the student answers; a guardian reads.
                'may_submit' => ($data['record'] ?? null) === null,
                'late_allowed' => (bool) $this->rules->get('education_lectures.late_submission_allowed', $context),
                // What the answer form checks before sending (the server checks again).
                'max_file_kb' => (int) $this->rules->get('education_lectures.max_file_kb', $context),
                'max_files' => (int) $this->rules->get('education_lectures.max_files', $context),
                'file_types' => array_values(array_unique(Uploads::MIME_TYPES)),
                ...$this->names($company, $items),
            ],
        ]);
    }

    public function submit(SubmissionRequest $request, string $homework): JsonResponse
    {
        ['company' => $company, 'student' => $student, 'homework' => $found] = $this->ownHomework($homework);
        $submission = $this->homeworks->submit($company, $student['id'], $found, $request->validated(), $request->user());

        return $this->submission($company, $submission, $submission->wasRecentlyCreated ? 201 : 200);
    }

    public function addFile(Request $request, string $homework): JsonResponse
    {
        ['company' => $company, 'student' => $student, 'homework' => $found] = $this->ownHomework($homework);
        $data = $request->validate(['file' => ['required', 'file']]);
        $submission = $this->classroom->query(Submission::class, $company)->where('homework_id', $found->getKey())->where('student_id', $student['id'])->first()
            ?? throw LectureException::notFound('submission');
        $unit = Organization::query()->find($found->unit_id) ?? $company;
        $this->homeworks->addSubmissionFile($company, $unit, $found, $submission, $data['file'], $request->user());

        return $this->submission($company, $submission->refresh(), 201);
    }

    public function removeFile(Request $request, string $homework, string $file): JsonResponse
    {
        ['company' => $company, 'student' => $student, 'homework' => $found] = $this->ownHomework($homework);
        $submission = $this->classroom->query(Submission::class, $company)->where('homework_id', $found->getKey())->where('student_id', $student['id'])->first()
            ?? throw LectureException::notFound('submission');
        $item = $this->classroom->query(HomeworkFile::class, $company)->where('submission_id', $submission->getKey())->whereKey($file)->first()
            ?? throw LectureException::notFound('file');
        $this->homeworks->removeSubmissionFile($company, $found, $submission, $item, $request->user());

        return $this->submission($company, $submission->refresh());
    }

    /** The section's live classes from a week ago on; the link only while a class is open. */
    public function liveClasses(Request $request): JsonResponse
    {
        $data = $request->validate(['record' => ['nullable', 'string', 'size:26']]);
        ['company' => $company, 'student' => $student, 'enrollment' => $enrollment] = $this->portalStudents->resolve($data['record'] ?? null);
        $classes = $this->classroom->query(LiveClass::class, $company)->where('section_id', $enrollment['section_id'])
            ->where('ends_at', '>', now()->subDays(7))->orderBy('starts_at')->limit(100)->get();
        $minutes = $classes->isEmpty() ? 0 : $this->live->opensMinutes($classes->first(), $company);

        return response()->json([
            'data' => $classes->map(fn (LiveClass $class) => $this->presenter->liveClass($company, $class, $this->live->isOpen($class, $minutes), [
                'can_join' => $this->live->isOpen($class, $minutes),
            ]))->values(),
            'meta' => ['student' => ['id' => $student['id'], 'name' => $student['name']], 'opens_minutes' => $minutes, ...$this->names($company, $classes)],
        ]);
    }

    /** Opens the link (and records that the student came) while the class is open. */
    public function join(Request $request, string $liveClass): JsonResponse
    {
        $data = $request->validate(['record' => ['nullable', 'string', 'size:26']]);
        ['company' => $company, 'student' => $student, 'enrollment' => $enrollment] = $this->portalStudents->resolve($data['record'] ?? null);
        $class = $this->classroom->query(LiveClass::class, $company)->where('section_id', $enrollment['section_id'])->whereKey($liveClass)->first()
            ?? throw LectureException::notFound('live_class');
        $this->live->join($company, $class, $student['id']);

        return response()->json(['data' => $this->presenter->liveClass($company, $class, true, ['can_join' => true])]);
    }

    /**
     * Homework of the student's own section that the student (self) answers.
     *
     * @return array{company: Organization, student: array<string, mixed>, homework: Homework}
     */
    private function ownHomework(string $id): array
    {
        ['company' => $company, 'student' => $student, 'enrollment' => $enrollment] = $this->portalStudents->self();
        $homework = $this->classroom->query(Homework::class, $company)->where('section_id', $enrollment['section_id'])->whereIn('status', ['published', 'closed'])->whereKey($id)->first()
            ?? throw LectureException::notFound('homework');

        return ['company' => $company, 'student' => $student, 'homework' => $homework];
    }

    private function submission(Organization $company, Submission $submission, int $status = 200): JsonResponse
    {
        $files = $this->classroom->query(HomeworkFile::class, $company)->where('submission_id', $submission->getKey())->orderBy('created_at')->get();

        return response()->json(['data' => $this->presenter->submission($submission, $files)], $status);
    }

    /**
     * @param  Collection<int, object>  $items
     * @return array<string, mixed>
     */
    private function names(Organization $company, $items): array
    {
        $subjects = $this->academic->subjects($company, $items->pluck('subject_id')->unique()->values()->all());

        return [
            'subjects' => (object) collect($subjects)->map(fn (array $subject) => ['code' => $subject['code'], 'name' => $subject['name']])->all(),
            'teachers' => (object) $this->academic->teacherNames($company, $items->pluck('teacher_id')->filter()->unique()->values()->all()),
        ];
    }
}
