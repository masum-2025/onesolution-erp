<?php

namespace Modules\Procurement\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Procurement\Http\Controllers\Concerns\FindsProcurement;
use Modules\Procurement\Http\Requests\SupplierProfileRequest;
use Modules\Procurement\Services\Pending;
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

    public function __construct(private Suppliers $suppliers, private Pending $pending) {}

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

    public function pending(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('procurement.view', $unit);

        return response()->json(['data' => $this->pending->for($company, $this->unitIds($unit))]);
    }
}
