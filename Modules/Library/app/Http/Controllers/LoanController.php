<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Http\Controllers\Concerns\InLibrary;
use Modules\Library\Http\LibraryPresenter;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Services\Fines;
use Modules\Library\Services\Place;

/**
 * Loans and fines of the unit and below (library.view to read). Fines are
 * taken at the desk (library.desk), waived with a reason (library.waive),
 * or sent onto the student's fee bill (library.desk).
 */
class LoanController extends Controller
{
    use FindsVisibleOrganizations, InLibrary;

    public function __construct(private Place $place, private Fines $fines, private LibraryPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:open,overdue,returned,lost'], 'member_id' => ['nullable', 'string', 'size:26'], 'book_id' => ['nullable', 'string', 'size:26'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $today = $this->place->localNow($company)->toDateString();
        $status = $filters['status'] ?? null;
        $page = $this->place->query(Loan::class, $company)->whereIn('unit_id', $this->place->subtreeIds($unit))
            ->when($status === 'overdue', fn ($query) => $query->where('status', 'open')->where('due_on', '<', $today))
            ->when($status !== null && $status !== 'overdue', fn ($query) => $query->where('status', $status))
            ->when($filters['member_id'] ?? null, fn ($query, $id) => $query->where('member_id', $id))
            ->when($filters['book_id'] ?? null, fn ($query, $id) => $query->where('book_id', $id))
            ->orderBy($status === 'returned' ? 'returned_on' : 'due_on', $status === 'returned' ? 'desc' : 'asc')->orderBy('id')
            ->paginate(PerPage::from($request, 30));

        return response()->json(['data' => $this->presenter->loans($company, $page->getCollection()), 'meta' => $this->meta($page)]);
    }

    public function fines(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:due,billed,paid,waived'], 'member_id' => ['nullable', 'string', 'size:26'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->place->query(Fine::class, $company)->whereIn('unit_id', $this->place->subtreeIds($unit))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['member_id'] ?? null, fn ($query, $id) => $query->where('member_id', $id))
            ->orderByDesc('created_at')->orderBy('id')
            ->paginate(PerPage::from($request, 30));

        return response()->json(['data' => $this->presenter->fines($company, $page->getCollection()), 'meta' => $this->meta($page)]);
    }

    public function collect(Request $request, string $organization, string $fine): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.desk', $unit);
        $data = $request->validate(['method' => ['required', 'in:cash,bank,mobile'], 'base_version' => ['required', 'integer', 'min:1']]);
        $paid = $this->fines->collect($company, $this->fineHere($company, $unit, $fine), $data['method'], (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->fines($company, collect([$paid]))[0]]);
    }

    public function waive(Request $request, string $organization, string $fine): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.waive', $unit);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255'], 'base_version' => ['required', 'integer', 'min:1']]);
        $waived = $this->fines->waive($company, $this->fineHere($company, $unit, $fine), $data['reason'], (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->fines($company, collect([$waived]))[0]]);
    }

    /** A due fine onto the student's fee bill (when fees came on later, or the student had no class then). */
    public function bill(string $organization, string $fine): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.desk', $unit);
        $found = $this->fineHere($company, $unit, $fine);
        if ($found->status !== 'due') {
            throw LibraryException::fineSettled($found->status);
        }

        return response()->json(['data' => $this->presenter->fines($company, collect([$this->fines->toFees($company, $found, true)]))[0]]);
    }

    private function fineHere(Organization $company, Organization $unit, string $id): Fine
    {
        $fine = $this->record(Fine::class, $company, $id);
        if (! in_array($fine->unit_id, $this->place->subtreeIds($unit), true)) {
            throw LibraryException::notFound('fine');
        }

        return $fine;
    }
}
