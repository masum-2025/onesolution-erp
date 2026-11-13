<?php

namespace Modules\Education\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Modules\Education\Exceptions\EducationException;
use Modules\Education\Http\Controllers\Concerns\FindsEducation;
use Modules\Education\Http\EducationPresenter;
use Modules\Education\Http\Requests\AdmissionRequest;
use Modules\Education\Models\Admission;
use Modules\Education\Models\AdmissionFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Modules\Education\Services\Admissions;
use Modules\Education\Services\Education;
use Modules\Education\Services\Enrollments;

/**
 * Applications at the unit in the address and the campuses below, all with
 * education.admit: listed, taken, changed while undecided, moved through
 * the decisions, and admitted (which makes the student). The applicant's
 * date of birth and national ids only with education.view_sensitive.
 */
class AdmissionController extends Controller
{
    use FindsEducation;

    /** How long a link to an applicant's file works. */
    private const FILE_LINK_MINUTES = 10;

    public function __construct(private Education $education, private Admissions $admissions, private Enrollments $enrollments, private EducationPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education.admit', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', Admission::STATUSES)], 'program_id' => ['nullable', 'string', 'size:26'],
            'session_id' => ['nullable', 'string', 'size:26'], 'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'], 'round_id' => ['nullable', 'string', 'size:26'],
            // EDU-3a: "merit" lists by test score, highest first (the merit list of a round).
            'sort' => ['nullable', 'in:newest,merit'],
            // (merit: only applications with a test score.)
        ]);
        // Online applications reach the office once the phone is confirmed.
        $filtered = fn () => $this->education->query(Admission::class, $company)->whereIn('unit_id', $this->unitIds($unit))->whereNotNull('confirmed_at')
            ->when($filters['round_id'] ?? null, fn ($query, $round) => $query->where('round_id', $round))
            ->when($filters['program_id'] ?? null, fn ($query, $program) => $query->where('program_id', $program))
            ->when($filters['session_id'] ?? null, fn ($query, $session) => $query->where('session_id', $session))
            // By number, the applicant's name, or a phone of the applicant or a guardian.
            ->when($filters['q'] ?? null, function ($query, $term) {
                $digits = Admission::digits($term);
                $query->where(fn ($inner) => $inner->where('number', 'like', '%'.$term.'%')->orWhere('search_text', 'like', '%'.mb_strtolower($term).'%')
                    ->when(strlen($digits) >= 5, fn ($or) => $or->orWhere('search_text', 'like', "%{$digits}%")));
            });
        $page = $filtered()->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(($filters['sort'] ?? null) === 'merit',
                // The merit list: scored applications only, highest first; earlier applications first on a tie.
                fn ($query) => $query->whereNotNull('test_score_centi')->orderByDesc('test_score_centi')->orderBy('created_at'),
                fn ($query) => $query->orderByDesc('created_at'))
            ->paginate(PerPage::from($request, 50));
        // How many in each status with the other filters, for the status tabs.
        $counts = $filtered()->get(['status'])->countBy('status')->all();
        $sensitive = Gate::allows('education.view_sensitive', $unit);

        return response()->json([
            'data' => collect($page->items())->map(fn (Admission $admission) => $this->presenter->admission($company, $admission, $sensitive))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'counts' => (object) $counts],
        ]);
    }

    public function show(string $organization, string $admission): JsonResponse
    {
        [$unit, $company, $found] = $this->admission($organization, $admission);
        // The photo and papers sent online, each through a short-lived signed link.
        $files = $this->education->query(AdmissionFile::class, $company)->where('admission_id', $found->getKey())->orderBy('created_at')->get()
            ->map(fn (AdmissionFile $file) => [
                'id' => $file->getKey(), 'kind' => $file->kind, 'mime' => $file->mime, 'size' => $file->size,
                'url' => URL::temporarySignedRoute('education.admission-file', now()->addMinutes(self::FILE_LINK_MINUTES), ['organization' => $company->getKey(), 'file' => $file->getKey()], absolute: false),
            ])->values()->all();

        return response()->json(['data' => [...$this->presenter->admission($company, $found, Gate::allows('education.view_sensitive', $unit)), 'files' => $files]]);
    }

    /** EDU-3a: the test score (0 to 1000 with two decimals; empty clears it). */
    public function score(Request $request, string $organization, string $admission): JsonResponse
    {
        [$unit, $company, $found] = $this->admission($organization, $admission);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'score' => ['present', 'nullable', 'regex:/^\d{1,4}(\.\d{1,2})?$/']]);
        // Hundredths from the text (never through a float): "87.5" -> 8750.
        $centi = null;
        if ($data['score'] !== null) {
            [$whole, $part] = array_pad(explode('.', (string) $data['score'], 2), 2, '');
            $centi = (int) $whole * 100 + (int) str_pad($part, 2, '0');
            if ($centi > 100000) {
                throw ValidationException::withMessages(['score' => __('education::education.validation.score')]);
            }
        }

        return response()->json(['data' => $this->presenter->admission($company, $this->admissions->score($company, $found, (int) $data['base_version'], $centi, $request->user()), Gate::allows('education.view_sensitive', $unit))]);
    }

    /** EDU-3a: the application fee taken at the desk. */
    public function feeTaken(Request $request, string $organization, string $admission): JsonResponse
    {
        [$unit, $company, $found] = $this->admission($organization, $admission);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->presenter->admission($company, $this->admissions->feeTaken($company, $found, (int) $data['base_version'], $request->user()), Gate::allows('education.view_sensitive', $unit))]);
    }

    /** A photo or paper sent online, through a short-lived signed link only (routes/web.php). */
    public function file(string $organization, string $file): StreamedResponse
    {
        $company = Organization::query()->find($organization);
        $found = $company === null ? null : $this->education->query(AdmissionFile::class, $company)->whereKey($file)->first();
        abort_if($found === null || ! Storage::disk('local')->exists($found->path), 404);

        return Storage::disk('local')->response($found->path, null, [
            'Content-Type' => $found->mime,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function store(AdmissionRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        if ($unit->type === OrganizationType::Group) {
            throw EducationException::notCompanyUnit();
        }
        Gate::authorize('education.admit', $unit);
        $data = $request->validated();
        $made = $this->admissions->create($company, $this->unitFor($unit, $data['unit_id'] ?? null), $data, $request->user());

        return response()->json(['data' => $this->presenter->admission($company, $made, Gate::allows('education.view_sensitive', $unit))], $made->wasRecentlyCreated ? 201 : 200);
    }

    public function update(AdmissionRequest $request, string $organization, string $admission): JsonResponse
    {
        [$unit, $company, $found] = $this->admission($organization, $admission);
        $data = $request->validated();

        return response()->json(['data' => $this->presenter->admission($company, $this->admissions->update($company, $found, (int) $data['base_version'], $data, $request->user()), Gate::allows('education.view_sensitive', $unit))]);
    }

    /** A decision: test, offered, rejected or withdrawn. */
    public function step(Request $request, string $organization, string $admission): JsonResponse
    {
        [$unit, $company, $found] = $this->admission($organization, $admission);
        $data = $request->validate([
            'base_version' => ['required', 'integer', 'min:1'], 'status' => ['required', 'in:test,waiting,offered,rejected,withdrawn'], 'note' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->presenter->admission($company, $this->admissions->move($company, $found, (int) $data['base_version'], $data['status'], $data['note'] ?? null, $request->user()), Gate::allows('education.view_sensitive', $unit))]);
    }

    public function admit(Request $request, string $organization, string $admission): JsonResponse
    {
        [$unit, $company, $found] = $this->admission($organization, $admission);
        $data = $request->validate([
            'base_version' => ['required', 'integer', 'min:1'], 'section_id' => ['nullable', 'string', 'size:26'], 'batch_id' => ['nullable', 'string', 'size:26'],
            'category_id' => ['nullable', 'string', 'size:26'], 'birth_registration_no' => ['nullable', 'string', 'max:40'], 'admitted_on' => ['nullable', 'date_format:Y-m-d'],
            'extra' => ['sometimes', 'array'],
        ]);
        if (! empty($data['birth_registration_no'])) {
            Gate::authorize('education.view_sensitive', $unit);
        }
        $student = $this->admissions->admit($company, $found, (int) $data['base_version'], $data, $request->user());

        return response()->json(['data' => $this->presenter->student($company, $student, Gate::allows('education.view_sensitive', $unit), $this->enrollments->current($company, $student->getKey())), 'message' => __('education::education.messages.admitted', ['code' => $student->code])], 201);
    }

    /** @return array{0: Organization, 1: Organization, 2: Admission} */
    private function admission(string $organization, string $admission): array
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Admission::class, $unit, $company, $admission, 'admission');
        Gate::authorize('education.admit', $unit);
        if ($found->confirmed_at === null) {
            throw EducationException::notFound('admission');
        }

        return [$unit, $company, $found];
    }
}
