<?php

namespace Modules\Procurement\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Accounting\Services\Bills;
use Modules\Inventory\Services\Stock;
use Modules\Procurement\Projects\ProjectLinks;
use Modules\Procurement\Http\Controllers\Concerns\FindsProcurement;
use Modules\Procurement\Http\Requests\SupplierProfileRequest;
use Modules\Procurement\Services\Pending;
use Modules\Procurement\Services\Procurements;
use Modules\Procurement\Services\Suppliers;

/**
 * Suppliers (Accounting's vendors) with procurement's profile and delivery
 * record: read (procurement.view); categories and notes kept by a buyer
 * (procurement.manage at the company); the approved supplier list by an
 * approver (procurement.approve at the company). And what is waiting at
 * the unit and below: to order, to receive, late.
 */
class SupplierController extends Controller
{
    use FindsProcurement;

    public function __construct(
        private Suppliers $suppliers,
        private Pending $pending,
        private Procurements $procurements,
        private Stock $stock,
        private Bills $bills,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->suppliers->list($company, $filters['search'] ?? null)]);
    }

    public function show(string $organization, string $party): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);

        return response()->json(['data' => $this->suppliers->one($company, $party)]);
    }

    public function update(SupplierProfileRequest $request, string $organization, string $party): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        $data = $request->validated();
        if (array_key_exists('approved', $data)) {
            Gate::authorize('procurement.approve', $company);
        }
        if (array_intersect(array_keys($data), ['categories', 'notes']) !== []) {
            Gate::authorize('procurement.manage', $company);
        }
        if ($data === [] || array_keys($data) === ['base_version']) {
            Gate::authorize('procurement.manage', $company);
        }

        return response()->json(['data' => $this->suppliers->saveProfile($company, $party, $data, Gate::allows('procurement.approve', $company), $request->user())]);
    }

    /**
     * What the forms choose from, through Inventory's and Accounting's public
     * services: items in use with their units, the warehouses at the unit and
     * below, the vendors in use, and the company's currency.
     */
    public function lookups(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);
        $units = $this->unitIds($unit);

        return response()->json(['data' => [
            'items' => array_map(fn (array $item) => array_intersect_key($item, array_flip(['id', 'sku', 'name', 'unit_id', 'kind', 'track_batches'])),
                array_values(array_filter($this->stock->items($company), fn (array $item) => $item['kind'] === 'stock'))),
            'units' => $this->stock->units($company),
            'warehouses' => array_values(array_filter($this->stock->warehouses($company), fn (array $warehouse) => in_array($warehouse['unit_id'], $units, true))),
            'vendors' => array_values(array_map(fn (array $vendor) => array_intersect_key($vendor, array_flip(['id', 'name', 'code'])),
                array_filter($this->bills->vendors($company), fn (array $vendor) => $vendor['is_active']))),
            'currency' => $this->procurements->currency($company),
            // PJ-7: open projects an order may be for (empty while Projects is off).
            'projects' => app(ProjectLinks::class)->choices($company, auth()->user()),
        ]]);
    }

    public function pending(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);

        return response()->json(['data' => $this->pending->for($company, $this->unitIds($unit))]);
    }
}
