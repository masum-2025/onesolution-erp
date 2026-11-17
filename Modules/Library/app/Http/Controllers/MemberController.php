<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Http\Controllers\Concerns\InLibrary;
use Modules\Library\Http\LibraryPresenter;
use Modules\Library\Http\Requests\MemberRequest;
use Modules\Library\Http\Requests\MemberUpdateRequest;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;
use Modules\Library\Services\Catalogue;
use Modules\Library\Services\Members;
use Modules\Library\Services\People;
use Modules\Library\Services\Place;

/**
 * Library members. Reading needs library.view (the desk looks members up
 * too); adding, changing and removing needs library.manage. Candidates are
 * the students of a class or section (Education) or the staff (HRM) of the
 * unit, each marked when already a member, so a class joins in one go.
 */
class MemberController extends Controller
{
    use FindsVisibleOrganizations, InLibrary;

    public function __construct(
        private Place $place,
        private Members $members,
        private People $people,
        private LibraryPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $filters = $request->validate([
            'type' => ['nullable', 'in:student,staff,other'], 'active' => ['nullable', 'boolean'], 'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $term = trim((string) ($filters['q'] ?? ''));
        $people = $term === '' ? [] : $this->peopleNamed($company, $unit, $term);
        $page = $this->place->query(Member::class, $company)
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when(isset($filters['active']), fn ($query) => $query->where('is_active', (bool) $filters['active']))
            ->when($term !== '', fn ($query) => $query->where(fn ($match) => $match->where('card_no', app(Catalogue::class)->code($term))
                ->orWhere(fn ($other) => $other->where('type', 'other')->whereLike('name', Catalogue::like($term)))
                ->when($people !== [], fn ($or) => $or->orWhereIn('person_id', $people))))
            ->orderByDesc('card_seq')
            ->paginate(PerPage::from($request, 30));

        return response()->json([
            'data' => $this->presenter->members($company, $page->getCollection(), $this->openLoans($company, $page->getCollection()->modelKeys())),
            'meta' => $this->meta($page),
        ]);
    }

    /** One member with their open loans, recent returns and unsettled fines. */
    public function show(string $organization, string $member): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $found = $this->record(Member::class, $company, $member);
        // Open loans first, then the latest others (50 in all).
        $open = $this->place->query(Loan::class, $company)->where('member_id', $found->getKey())->where('status', 'open')->orderByDesc('issued_on')->limit(50)->get();
        $loans = $open->concat($open->count() >= 50 ? [] : $this->place->query(Loan::class, $company)->where('member_id', $found->getKey())
            ->where('status', '!=', 'open')->orderByDesc('issued_on')->limit(50 - $open->count())->get());
        $fines = $this->place->query(Fine::class, $company)->where('member_id', $found->getKey())->orderByDesc('created_at')->limit(50)->get();

        return response()->json(['data' => [
            ...$this->presenter->members($company, collect([$found]), $this->openLoans($company, [$found->getKey()]))[0],
            'loans' => $this->presenter->loans($company, $loans, false),
            'fines' => $this->presenter->fines($company, $fines, false),
        ]]);
    }

    /**
     * Who could join: students of a session's class or section, or the staff of the unit.
     */
    public function candidates(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $filters = $request->validate([
            'type' => ['required', 'in:student,staff'],
            'session_id' => ['required_if:type,student', 'nullable', 'string', 'size:26'],
            'level_id' => ['nullable', 'string', 'size:26'],
            'section_id' => ['nullable', 'string', 'size:26'],
        ]);
        $units = $this->place->subtreeIds($unit);
        if ($filters['type'] === 'student') {
            if (! $this->people->educationOn($company)) {
                throw LibraryException::moduleOff('education');
            }
            $rows = collect(app(AcademicDirectory::class)->enrolledStudents($company, $filters['session_id'], $units, $filters['level_id'] ?? null, $filters['section_id'] ?? null))
                ->map(fn (array $row) => ['id' => $row['student']['id'], 'code' => $row['student']['code'], 'name' => $row['student']['name'], 'section_id' => $row['enrollment']['section_id']]);
        } else {
            if (! $this->people->hrmOn($company)) {
                throw LibraryException::moduleOff('hrm');
            }
            $rows = collect(app(EmployeeDirectory::class)->inUnits($company, $units))
                ->map(fn ($employee) => ['id' => $employee->id, 'code' => $employee->code, 'name' => $employee->name, 'section_id' => null]);
        }
        $cards = $this->place->query(Member::class, $company)->where('type', $filters['type'])->whereIn('person_id', $rows->pluck('id')->all())->pluck('card_no', 'person_id');

        return response()->json(['data' => $rows->map(fn (array $row) => [...$row, 'card_no' => $cards[$row['id']] ?? null])->values()]);
    }

    public function store(MemberRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validated();
        if ($data['type'] === 'other') {
            $member = $this->members->addOther($company, $data, $request->user());

            return response()->json(['data' => $this->presenter->members($company, collect([$member]))[0]], 201);
        }
        $result = $this->members->addPeople($company, $unit, $data['type'], $data['person_ids'], $request->user());

        return response()->json(['data' => $result, 'message' => __('library::library.members_added', $result)], 201);
    }

    public function update(MemberUpdateRequest $request, string $organization, string $member): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $saved = $this->members->update($company, $this->record(Member::class, $company, $member), $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->members($company, collect([$saved]), $this->openLoans($company, [$saved->getKey()]))[0]]);
    }

    public function destroy(Request $request, string $organization, string $member): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->members->remove($company, $this->record(Member::class, $company, $member), (int) $data['base_version'], $request->user());

        return response()->json(['data' => null, 'message' => __('library::library.member_removed')]);
    }

    /**
     * Students and staff whose name or code matches, for searching members by name.
     *
     * @return list<string>
     */
    private function peopleNamed(Organization $company, Organization $unit, string $term): array
    {
        $ids = [];
        if ($this->people->educationOn($company)) {
            $ids = array_column(app(AcademicDirectory::class)->search($company, $term, $this->place->subtreeIds($unit), 50), 'id');
        }
        if ($this->people->hrmOn($company)) {
            $needle = mb_strtolower($term);
            foreach (app(EmployeeDirectory::class)->inUnits($company, $this->place->subtreeIds($unit)) as $employee) {
                if (str_contains(mb_strtolower($employee->name), $needle) || mb_strtolower($employee->code) === $needle) {
                    $ids[] = $employee->id;
                }
            }
        }

        return $ids;
    }

    /**
     * @param  list<string>  $memberIds
     * @return array<string, int>
     */
    private function openLoans(Organization $company, array $memberIds): array
    {
        return $memberIds === [] ? [] : $this->place->query(Loan::class, $company)->whereIn('member_id', $memberIds)->where('status', 'open')
            ->pluck('member_id')->countBy()->all();
    }
}
