<?php

namespace Modules\EducationFees\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationFees\Exceptions\FeeException;
use Modules\EducationFees\Http\Controllers\Concerns\FindsFeeUnit;
use Modules\EducationFees\Http\Controllers\Concerns\NamesPeople;
use Modules\EducationFees\Http\ScholarshipPresenter;
use Modules\EducationFees\Models\Donor;
use Modules\EducationFees\Models\FeeHead;
use Modules\EducationFees\Models\FundMove;
use Modules\EducationFees\Models\Receipt;
use Modules\EducationFees\Models\Scholarship;
use Modules\EducationFees\Models\ScholarshipAward;
use Modules\EducationFees\Models\Stipend;
use Modules\EducationFees\Services\FeeOffice;
use Modules\EducationFees\Services\Scholarships;

/**
 * Scholarships at the unit and below (EDU-14): listed with
 * education_fees.view; donors, gifts, schemes, awards and stipend requests
 * with .scholarships; awards and stipends approved with .approve (never by
 * the one who asked). Donors' phone, mail and address only with .scholarships.
 */
class ScholarshipController extends Controller
{
    use FindsFeeUnit, NamesPeople;

    private const MONEY_MAX = 100000000000;

    public function __construct(private FeeOffice $office, private Scholarships $scholarships, private ScholarshipPresenter $presenter) {}

    // ── Donors ───────────────────────────────────────────────────────────

    public function donors(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:active,archived'], 'search' => ['nullable', 'string', 'max:80']]);
        $rows = $this->office->query(Donor::class, $company)->whereIn('unit_id', $this->unitIds($unit))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('name')->limit(500)->get();
        $balances = $rows->isEmpty() ? collect() : $this->office->query(FundMove::class, $company)->whereIn('donor_id', $rows->pluck('id'))
            ->get(['donor_id', 'amount_minor'])->groupBy('donor_id')->map(fn ($moves) => (int) $moves->sum('amount_minor'));
        $contact = Gate::allows('education_fees.scholarships', $unit);

        return response()->json(['data' => $rows->map(fn (Donor $donor) => $this->presenter->donor($donor, $contact, $balances[$donor->getKey()] ?? 0))->values()]);
    }

    /** One donor: the fund line by line with a running balance, and the schemes it pays. */
    public function showDonor(Request $request, string $organization, string $donor): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.view', $unit);
        $found = $this->recordIn(Donor::class, $unit, $company, $donor, 'donor');
        $moves = $this->office->query(FundMove::class, $company)->where('donor_id', $found->getKey())->orderBy('moved_on')->orderBy('created_at')->orderBy('id')->limit(2000)->get();
        $students = app(AcademicDirectory::class)->students($company, $moves->pluck('student_id')->filter()->unique()->values()->all());
        $numbers = $this->office->query(Receipt::class, $company)->whereKey($moves->pluck('receipt_id')->filter()->unique())->pluck('number', 'id');
        $running = 0;
        $lines = $moves->map(function (FundMove $move) use (&$running, $students, $numbers) {
            $running += $move->amount_minor;

            return [...$this->presenter->move($move, $students[$move->student_id] ?? null, $numbers[$move->receipt_id] ?? null), 'balance_minor' => $running];
        });
        $schemes = $this->office->query(Scholarship::class, $company)->where('donor_id', $found->getKey())->orderBy('name')->get();

        return response()->json(['data' => [
            ...$this->presenter->donor($found, Gate::allows('education_fees.scholarships', $unit), $running),
            'moves' => $lines->values(),
            'scholarships' => $schemes->map(fn (Scholarship $scheme) => $this->presenter->scholarship($scheme, $found->name))->values(),
            'people' => $this->people($moves->pluck('created_by')),
        ]]);
    }

    public function storeDonor(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $data = $request->validate($this->donorRules(true));
        $donor = $this->scholarships->saveDonor($company, null, [...$data, 'unit_id' => $unit->getKey()], null, $request->user());

        return response()->json(['data' => $this->presenter->donor($donor, true, 0)], 201);
    }

    public function updateDonor(Request $request, string $organization, string $donor): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $found = $this->recordIn(Donor::class, $unit, $company, $donor, 'donor');
        $data = $request->validate([...$this->donorRules(false), 'status' => ['sometimes', 'in:active,archived'], 'base_version' => ['required', 'integer']]);
        $saved = $this->scholarships->saveDonor($company, $found, $data, (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->donor($saved, true, $this->scholarships->balance($company, $saved->getKey()))]);
    }

    /** Money given into the fund. */
    public function gift(Request $request, string $organization, string $donor): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $found = $this->recordIn(Donor::class, $unit, $company, $donor, 'donor');
        if ($found->status !== 'active') {
            throw FeeException::wrongStatus($found->status);
        }
        $schemes = $this->office->query(Scholarship::class, $company)->where('donor_id', $found->getKey())->pluck('id')->all();
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:'.self::MONEY_MAX],
            'method' => ['required', Rule::in(['cash', 'bank', 'mobile'])],
            'reference' => ['required_unless:method,cash', 'nullable', 'string', 'max:80'],
            'moved_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->office->today($company)->toDateString()],
            'note' => ['nullable', 'string', 'max:300'],
            'scholarship_id' => ['nullable', Rule::in($schemes)],
            'op_id' => ['nullable', 'string', 'max:64'],
        ]);
        $move = $this->scholarships->gift($company, $found, $data, $request->user());

        return response()->json(['data' => [...$this->presenter->move($move), 'balance_minor' => $this->scholarships->balance($company, $found->getKey())]], 201);
    }

    // ── Schemes ──────────────────────────────────────────────────────────

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:open,closed'], 'donor_id' => ['nullable', 'string', 'size:26'], 'pays_as' => ['nullable', Rule::in(Scholarship::PAYS_AS)]]);
        $rows = $this->office->query(Scholarship::class, $company)->whereIn('unit_id', $this->unitIds($unit))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['donor_id'] ?? null, fn ($query, $id) => $query->where('donor_id', $id))
            ->when($filters['pays_as'] ?? null, fn ($query, $kind) => $query->where('pays_as', $kind))
            ->orderBy('name')->limit(500)->get();
        $donors = $this->office->query(Donor::class, $company)->whereKey($rows->pluck('donor_id')->filter()->unique())->pluck('name', 'id');
        $awards = $rows->isEmpty() ? collect() : $this->office->query(ScholarshipAward::class, $company)->whereIn('scholarship_id', $rows->pluck('id'))
            ->whereIn('status', ['pending', 'active'])->get(['scholarship_id', 'status'])->groupBy('scholarship_id');

        return response()->json(['data' => $rows->map(fn (Scholarship $scheme) => $this->presenter->scholarship($scheme, $donors[$scheme->donor_id] ?? null, [
            'awarded' => ($awards[$scheme->getKey()] ?? collect())->where('status', 'active')->count(),
            'waiting' => ($awards[$scheme->getKey()] ?? collect())->where('status', 'pending')->count(),
        ]))->values()]);
    }

    /** One scheme with its students. */
    public function show(Request $request, string $organization, string $scholarship): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.view', $unit);
        $found = $this->recordIn(Scholarship::class, $unit, $company, $scholarship, 'scholarship');
        $awards = $this->office->query(ScholarshipAward::class, $company)->where('scholarship_id', $found->getKey())->orderByDesc('created_at')->limit(1000)->get();
        $students = app(AcademicDirectory::class)->students($company, $awards->pluck('student_id')->unique()->values()->all());
        $donor = $found->donor_id === null ? null : $this->office->query(Donor::class, $company)->find($found->donor_id);

        return response()->json(['data' => [
            ...$this->presenter->scholarship($found, $donor?->name),
            'balance_minor' => $donor === null ? null : $this->scholarships->balance($company, $donor->getKey()),
            'awards' => $awards->map(fn (ScholarshipAward $award) => $this->presenter->award($award, $students[$award->student_id] ?? null))->values(),
            'people' => $this->people([...$awards->pluck('requested_by'), ...$awards->pluck('decided_by')]),
        ]]);
    }

    public function store(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $donors = $this->office->query(Donor::class, $company)->whereIn('unit_id', $this->unitIds($unit))->where('status', 'active')->pluck('id')->all();
        $data = $request->validate([
            ...$this->schemeRules($company, true),
            'pays_as' => ['required', Rule::in(Scholarship::PAYS_AS)],
            'donor_id' => ['required_if:pays_as,fund', 'nullable', Rule::in($donors)],
        ]);
        $scheme = $this->scholarships->saveScholarship($company, null, [...$data, 'unit_id' => $unit->getKey()], null, $request->user());

        return response()->json(['data' => $this->presenter->scholarship($scheme)], 201);
    }

    public function update(Request $request, string $organization, string $scholarship): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $found = $this->recordIn(Scholarship::class, $unit, $company, $scholarship, 'scholarship');
        $data = $request->validate([...$this->schemeRules($company, false), 'status' => ['sometimes', 'in:open,closed'], 'base_version' => ['required', 'integer']]);
        $saved = $this->scholarships->saveScholarship($company, $found, $data, (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->scholarship($saved)]);
    }

    /** Students chosen for the scheme. */
    public function award(Request $request, string $organization, string $scholarship): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $found = $this->recordIn(Scholarship::class, $unit, $company, $scholarship, 'scholarship');
        $data = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:200'],
            'student_ids.*' => ['required', 'string', 'size:26', 'distinct'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        // Students of the scheme's unit and below only; anyone else looks unknown.
        $allowed = $this->office->subtreeIds(Organization::query()->findOrFail($found->unit_id));
        $students = app(AcademicDirectory::class)->students($company, $data['student_ids']);
        foreach ($data['student_ids'] as $id) {
            if (! isset($students[$id]) || ! in_array($students[$id]['unit_id'], $allowed, true)) {
                throw FeeException::notFound('student');
            }
        }
        $awards = $this->scholarships->award($company, $found, array_values(array_map(fn ($id) => $students[$id], $data['student_ids'])), $data, $request->user());

        return response()->json(['data' => array_map(fn (ScholarshipAward $award) => $this->presenter->award($award->fresh() ?? $award, $students[$award->student_id]), $awards)], 201);
    }

    /**
     * Students to choose from: a session's sections at the scheme's unit and
     * below, and the students of a class or section, each marked when already
     * on the scheme (pending or running).
     */
    public function candidates(Request $request, string $organization, string $scholarship): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $found = $this->recordIn(Scholarship::class, $unit, $company, $scholarship, 'scholarship');
        $filters = $request->validate([
            'session_id' => ['required', 'string', 'size:26'],
            'level_id' => ['nullable', 'string', 'size:26'],
            'section_id' => ['nullable', 'string', 'size:26'],
        ]);
        $units = $this->office->subtreeIds(Organization::query()->findOrFail($found->unit_id));
        $directory = app(AcademicDirectory::class);
        $rows = ($filters['level_id'] ?? null) === null && ($filters['section_id'] ?? null) === null ? []
            : $directory->enrolledStudents($company, $filters['session_id'], $units, $filters['level_id'] ?? null, $filters['section_id'] ?? null);
        $taken = $this->office->query(ScholarshipAward::class, $company)->where('scholarship_id', $found->getKey())->whereIn('status', ['pending', 'active'])->pluck('student_id')->flip();

        return response()->json([
            'data' => array_map(fn (array $row) => [
                ...array_intersect_key($row['student'], array_flip(['id', 'code', 'name', 'name_local', 'unit_id'])),
                'level_id' => $row['enrollment']['level_id'], 'section_id' => $row['enrollment']['section_id'], 'on_scheme' => isset($taken[$row['student']['id']]),
            ], $rows),
            'sections' => array_map(fn (array $section) => array_intersect_key($section, array_flip(['id', 'level_id', 'name', 'students'])), $directory->sessionSections($company, $filters['session_id'], $units)),
        ]);
    }

    /** Pay the open bills of every student on a fund scheme now. */
    public function payBills(Request $request, string $organization, string $scholarship): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $found = $this->recordIn(Scholarship::class, $unit, $company, $scholarship, 'scholarship');
        $paid = $this->scholarships->payScheme($company, $found, $request->user());

        return response()->json(['data' => ['paid_minor' => $paid, 'balance_minor' => $this->scholarships->balance($company, $found->donor_id)]]);
    }

    // ── Awards ───────────────────────────────────────────────────────────

    public function awards(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.view', $unit);
        $filters = $request->validate(['status' => ['nullable', Rule::in(ScholarshipAward::STATUSES)], 'student_id' => ['nullable', 'string', 'size:26']]);
        $rows = $this->office->query(ScholarshipAward::class, $company)->whereIn('unit_id', $this->unitIds($unit))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['student_id'] ?? null, fn ($query, $id) => $query->where('student_id', $id))
            ->orderByDesc('created_at')->limit(500)->get();
        $students = app(AcademicDirectory::class)->students($company, $rows->pluck('student_id')->unique()->values()->all());
        $schemes = $this->office->query(Scholarship::class, $company)->whereKey($rows->pluck('scholarship_id')->unique())->get()->keyBy('id');

        return response()->json([
            'data' => $rows->map(fn (ScholarshipAward $award) => $this->presenter->award($award, $students[$award->student_id] ?? null, $schemes[$award->scholarship_id] ?? null))->values(),
            'people' => $this->people([...$rows->pluck('requested_by'), ...$rows->pluck('decided_by')]),
        ]);
    }

    public function approveAward(Request $request, string $organization, string $award): JsonResponse
    {
        return $this->decideAward($request, $organization, $award, true);
    }

    public function rejectAward(Request $request, string $organization, string $award): JsonResponse
    {
        return $this->decideAward($request, $organization, $award, false);
    }

    public function endAward(Request $request, string $organization, string $award): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $found = $this->recordIn(ScholarshipAward::class, $unit, $company, $award, 'award');
        $data = $request->validate(['ends_on' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:300'], 'base_version' => ['required', 'integer']]);
        $saved = $this->scholarships->endAward($company, $found, $data['ends_on'], $data['note'] ?? null, (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->award($saved, app(AcademicDirectory::class)->student($company, $saved->student_id))]);
    }

    // ── Stipends ─────────────────────────────────────────────────────────

    public function stipends(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.view', $unit);
        $filters = $request->validate(['status' => ['nullable', Rule::in(Stipend::STATUSES)], 'donor_id' => ['nullable', 'string', 'size:26']]);
        $rows = $this->office->query(Stipend::class, $company)->whereIn('unit_id', $this->unitIds($unit))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['donor_id'] ?? null, fn ($query, $id) => $query->where('donor_id', $id))
            ->orderByDesc('created_at')->limit(500)->get();
        $students = app(AcademicDirectory::class)->students($company, $rows->pluck('student_id')->unique()->values()->all());

        return response()->json([
            'data' => $rows->map(fn (Stipend $stipend) => $this->presenter->stipend($stipend, $students[$stipend->student_id] ?? null))->values(),
            'people' => $this->people([...$rows->pluck('requested_by'), ...$rows->pluck('decided_by')]),
        ]);
    }

    public function requestStipend(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.scholarships', $unit);
        $data = $request->validate([
            'award_id' => ['required', 'string', 'size:26'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:'.self::MONEY_MAX],
            'method' => ['required', Rule::in(['cash', 'bank', 'mobile'])],
            'reference' => ['required_unless:method,cash', 'nullable', 'string', 'max:80'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ]);
        $award = $this->recordIn(ScholarshipAward::class, $unit, $company, $data['award_id'], 'award');
        $stipend = $this->scholarships->requestStipend($company, $award, $data, $request->user());

        return response()->json(['data' => $this->presenter->stipend($stipend, app(AcademicDirectory::class)->student($company, $stipend->student_id))], 201);
    }

    public function approveStipend(Request $request, string $organization, string $stipend): JsonResponse
    {
        return $this->decideStipend($request, $organization, $stipend, true);
    }

    public function rejectStipend(Request $request, string $organization, string $stipend): JsonResponse
    {
        return $this->decideStipend($request, $organization, $stipend, false);
    }

    // ── Report ───────────────────────────────────────────────────────────

    /** Each donor: given, spent on bills and stipends, left, students helped. */
    public function report(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.view', $unit);
        $filters = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $rows = $this->scholarships->donorReport($company, $this->unitIds($unit), $filters['from'] ?? null, $filters['to'] ?? null);
        $contact = Gate::allows('education_fees.scholarships', $unit);
        $data = array_map(fn (array $row) => [...$row, 'donor' => $this->presenter->donor($row['donor'], $contact)], $rows);
        $totals = [];
        foreach (['given_minor', 'bills_minor', 'stipends_minor', 'balance_minor', 'students'] as $key) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }

        // Discount scholarships (the institution bears them): what they took off the bills in those days.
        $discounts = array_map(fn (array $row) => [...$row, 'scholarship' => $this->presenter->scholarship($row['scholarship'])],
            $this->scholarships->discountReport($company, $this->unitIds($unit), $filters['from'] ?? null, $filters['to'] ?? null));

        return response()->json(['data' => $data, 'totals' => $totals, 'discounts' => $discounts, 'currency' => rescue(fn () => $this->office->currency($company), null, false)]);
    }

    // ── Inside ───────────────────────────────────────────────────────────

    private function decideAward(Request $request, string $organization, string $award, bool $approve): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.approve', $unit);
        $found = $this->recordIn(ScholarshipAward::class, $unit, $company, $award, 'award');
        $data = $request->validate(['note' => [$approve ? 'nullable' : 'required', 'string', 'min:3', 'max:300'], 'base_version' => ['required', 'integer']]);
        $saved = $this->scholarships->decideAward($company, $found, $approve, $data['note'] ?? null, (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->award($saved, app(AcademicDirectory::class)->student($company, $saved->student_id))]);
    }

    private function decideStipend(Request $request, string $organization, string $stipend, bool $approve): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_fees.approve', $unit);
        $found = $this->recordIn(Stipend::class, $unit, $company, $stipend, 'stipend');
        $data = $request->validate(['note' => [$approve ? 'nullable' : 'required', 'string', 'min:3', 'max:300'], 'base_version' => ['required', 'integer']]);
        $saved = $this->scholarships->decideStipend($company, $found, $approve, $data['note'] ?? null, (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->stipend($saved, app(AcademicDirectory::class)->student($company, $saved->student_id))]);
    }

    /** @return array<string, mixed> */
    private function donorRules(bool $create): array
    {
        $need = $create ? 'required' : 'sometimes';

        return [
            'kind' => [$need, Rule::in(Donor::KINDS)],
            'name' => [$need, 'string', 'min:2', 'max:160'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:300'],
            'note' => ['nullable', 'string', 'max:300'],
            'show_name' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function schemeRules(Organization $company, bool $create): array
    {
        $need = $create ? 'required' : 'sometimes';
        $heads = $this->office->query(FeeHead::class, $company)->pluck('id')->all();

        return [
            'name' => [$need, 'string', 'min:2', 'max:160'],
            'mode' => [$need, 'in:percent,fixed'],
            'percent_bp' => ['required_if:mode,percent', 'prohibited_unless:mode,percent', 'nullable', 'integer', 'min:1', 'max:10000'],
            'amount_minor' => ['required_if:mode,fixed', 'prohibited_unless:mode,fixed', 'nullable', 'integer', 'min:1', 'max:'.self::MONEY_MAX],
            'head_id' => ['nullable', Rule::in($heads)],
            'seats' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'criteria' => ['nullable', 'string', 'max:500'],
            'starts_on' => [$need, 'date_format:Y-m-d'],
            // On a change the service checks it against the start it keeps.
            'ends_on' => ['nullable', 'date_format:Y-m-d', ...($create ? ['after_or_equal:starts_on'] : [])],
        ];
    }
}
