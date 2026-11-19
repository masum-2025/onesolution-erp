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
use Modules\Procurement\Http\Requests\QuoteRequest;
use Modules\Procurement\Http\Requests\RfqRequest;
use Modules\Procurement\Models\Rfq;
use Modules\Procurement\Services\Lookups;
use Modules\Procurement\Services\Procurements;
use Modules\Procurement\Services\Rfqs;

/**
 * Requests for quotation of the unit in the address and below: read
 * (procurement.view); written, quoted, compared, awarded and cancelled by a
 * buyer (procurement.manage at the request's unit). Awarding makes a draft
 * purchase order for the warehouse chosen (a buyer at its unit too).
 */
class RfqController extends Controller
{
    use FindsProcurement;

    public function __construct(private Procurements $procurements, private Rfqs $rfqs, private ProcurementPresenter $presenter, private Lookups $lookups) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:'.implode(',', Rfq::STATUSES)]]);
        $query = $this->procurements->query(Rfq::class, $company)->whereIn('unit_id', $this->unitIds($unit))->orderByDesc('created_at')->limit(300);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return response()->json(['data' => $query->get()->map(fn (Rfq $rfq) => $this->presenter->rfq($company, $rfq))->values()]);
    }

    public function store(RfqRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $target = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('procurement.manage', $target);

        return response()->json(['data' => $this->full($company, $this->rfqs->create($company, $target, $request->validated(), $request->user()))], 201);
    }

    public function show(string $organization, string $rfq): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);

        return response()->json(['data' => $this->full($company, $this->recordIn(Rfq::class, $unit, $company, $rfq, 'rfq'))]);
    }

    public function update(RfqRequest $request, string $organization, string $rfq): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Rfq::class, $unit, $company, $rfq, 'rfq');
        Gate::authorize('procurement.manage', $this->unitOf($found->unit_id));

        return response()->json(['data' => $this->full($company, $this->rfqs->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user()))]);
    }

    public function quote(QuoteRequest $request, string $organization, string $rfq): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Rfq::class, $unit, $company, $rfq, 'rfq');
        Gate::authorize('procurement.manage', $this->unitOf($found->unit_id));
        $this->rfqs->saveQuote($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $found->fresh())]);
    }

    public function compare(string $organization, string $rfq): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);

        return response()->json(['data' => $this->rfqs->compare($company, $this->recordIn(Rfq::class, $unit, $company, $rfq, 'rfq'))]);
    }

    public function step(RfqRequest $request, string $organization, string $rfq, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Rfq::class, $unit, $company, $rfq, 'rfq');
        if (! in_array($step, ['award', 'cancel'], true)) {
            throw ProcurementException::unknownStep();
        }
        Gate::authorize('procurement.manage', $this->unitOf($found->unit_id));
        $version = (int) $request->validated('base_version');
        if ($step === 'cancel') {
            return response()->json(['data' => $this->full($company, $this->rfqs->cancel($company, $found, $version, $request->user()))]);
        }
        $warehouse = $this->lookups->warehouse($company, (string) $request->validated('warehouse_id'));
        if (! in_array($warehouse['unit_id'], $this->unitIds($unit), true)) {
            throw ProcurementException::notFound('warehouse');
        }
        Gate::authorize('procurement.manage', $this->unitOf($warehouse['unit_id']));
        $order = $this->rfqs->award($company, $found, $version, $request->validated(), $request->user());

        return response()->json(['data' => [...$this->full($company, $found->fresh()), 'order_id' => $order->getKey()]]);
    }

    /** @return array<string, mixed> */
    private function full(Organization $company, Rfq $rfq): array
    {
        $manages = Gate::allows('procurement.manage', $this->unitOf($rfq->unit_id));
        $open = $rfq->status === 'open';

        return $this->presenter->rfq($company, $rfq, $this->rfqs->linesOf($company, $rfq), $this->rfqs->quotesOf($company, $rfq), [
            'edit' => $open && $manages, 'quote' => $open && $manages, 'award' => $open && $manages, 'cancel' => $open && $manages,
        ]);
    }
}
