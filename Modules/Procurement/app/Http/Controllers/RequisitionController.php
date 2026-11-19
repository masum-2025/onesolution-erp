<?php

namespace Modules\Procurement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Http\Controllers\Concerns\FindsProcurement;
use Modules\Procurement\Http\ProcurementPresenter;
use Modules\Procurement\Http\Requests\RequisitionRequest;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Services\Procurements;
use Modules\Procurement\Services\Requisitions;

/**
 * Requisitions of the unit in the address and below: read
 * (procurement.view), written, changed, submitted and cancelled by who asked
 * (procurement.request) or a buyer (procurement.manage), approved or sent
 * back by someone else (procurement.approve), closed by a buyer. Each
 * permission at the requisition's unit.
 */
class RequisitionController extends Controller
{
    use FindsProcurement;

    public function __construct(private Procurements $procurements, private Requisitions $requisitions, private ProcurementPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:'.implode(',', Requisition::STATUSES)]]);
        $query = $this->procurements->query(Requisition::class, $company)->whereIn('unit_id', $this->unitIds($unit))
            ->orderByDesc('created_at')->limit(300);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return response()->json(['data' => $query->get()->map(fn (Requisition $requisition) => $this->presenter->requisition($company, $requisition))->values()]);
    }

    public function store(RequisitionRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $target = $this->targetUnit($unit, $request->validated('unit_id'));
        if (! Gate::any(['procurement.request', 'procurement.manage'], $target)) {
            Gate::authorize('procurement.request', $target);
        }

        return response()->json(['data' => $this->full($company, $this->requisitions->create($company, $target, $request->validated(), $request->user()))], 201);
    }

    public function show(string $organization, string $requisition): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);

        return response()->json(['data' => $this->full($company, $this->recordIn(Requisition::class, $unit, $company, $requisition, 'requisition'))]);
    }

    public function update(RequisitionRequest $request, string $organization, string $requisition): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Requisition::class, $unit, $company, $requisition, 'requisition');
        $this->authorizeOwner($found);

        return response()->json(['data' => $this->full($company, $this->requisitions->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user()))]);
    }

    public function step(RequisitionRequest $request, string $organization, string $requisition, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Requisition::class, $unit, $company, $requisition, 'requisition');
        $at = $this->unitOf($found->unit_id);
        match ($step) {
            'submit', 'cancel' => $this->authorizeOwner($found),
            'approve', 'reject' => Gate::authorize('procurement.approve', $at),
            'close' => Gate::authorize('procurement.manage', $at),
            default => throw ProcurementException::unknownStep(),
        };
        $version = (int) $request->validated('base_version');
        $actor = $request->user();

        $changed = match ($step) {
            'submit' => $this->requisitions->submit($company, $found, $version, $actor),
            'approve' => $this->requisitions->approve($company, $found, $version, $actor),
            'reject' => $this->requisitions->reject($company, $found, $version, (string) $request->validated('reason'), $actor),
            'cancel' => $this->requisitions->cancel($company, $found, $version, $actor),
            'close' => $this->requisitions->close($company, $found, $version, $actor),
        };

        return response()->json(['data' => $this->full($company, $changed)]);
    }

    /** Who asked (procurement.request) or a buyer (procurement.manage), at its unit. */
    private function authorizeOwner(Requisition $requisition): void
    {
        $at = $this->unitOf($requisition->unit_id);
        if (Gate::allows('procurement.manage', $at)) {
            return;
        }
        Gate::authorize('procurement.request', $at);
        if ($requisition->requested_by !== auth()->id()) {
            throw ProcurementException::ownRecord();
        }
    }

    /** @return array<string, mixed> */
    private function full(Organization $company, Requisition $requisition): array
    {
        $at = $this->unitOf($requisition->unit_id);
        $manages = Gate::allows('procurement.manage', $at);
        $owns = $manages || (Gate::allows('procurement.request', $at) && $requisition->requested_by === auth()->id());
        $approves = Gate::allows('procurement.approve', $at) && $requisition->requested_by !== auth()->id();
        $editable = in_array($requisition->status, ['draft', 'rejected'], true);

        return $this->presenter->requisition($company, $requisition, $this->requisitions->linesOf($company, $requisition), [
            'edit' => $editable && $owns,
            'submit' => $editable && $owns,
            'approve' => $requisition->status === 'submitted' && $approves,
            'reject' => $requisition->status === 'submitted' && $approves,
            'cancel' => in_array($requisition->status, ['draft', 'submitted', 'approved', 'rejected'], true) && $owns,
            'close' => in_array($requisition->status, ['approved', 'ordered'], true) && $manages,
            'quote' => $requisition->status === 'approved' && $manages,
        ]);
    }
}
