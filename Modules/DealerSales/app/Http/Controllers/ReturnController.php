<?php

namespace Modules\DealerSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Http\Controllers\Concerns\FindsSalesRecords;
use Modules\DealerSales\Http\OrderPresenter;
use Modules\DealerSales\Http\Requests\ReturnRequest;
use Modules\DealerSales\Http\Requests\StepRequest;
use Modules\DealerSales\Models\SalesReturn;
use Modules\DealerSales\Services\Deliveries;
use Modules\DealerSales\Services\Returns;

/**
 * Deliveries and the returns and damage claims made against them, for
 * dealers of the territories the person looks after. Read:
 * dealer_sales.view; asked for: dealer_sales.edit; approved or sent back:
 * dealer_sales.approve; all at the delivery's unit.
 */
class ReturnController extends Controller
{
    use FindsSalesRecords;

    public function __construct(
        private Returns $returns,
        private Deliveries $deliveries,
        private DealerDirectory $directory,
        private OrderPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(SalesReturn::STATUSES)],
            'kind' => ['nullable', Rule::in(SalesReturn::KINDS)],
            'dealer_id' => ['nullable', 'string', 'size:26'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->returns->list($company, $this->unitIds($unit), $this->visibleDealers($unit, $company, $request), $filters)->paginate(PerPage::from($request, 25));
        $items = collect($page->items());
        $lookups = $this->presenter->lookups($company, $items);

        return response()->json([
            'data' => $items->map(fn (SalesReturn $return) => $this->presenter->salesReturn($return, $lookups, $request->user()))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $return): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->returns->find($company, $this->unitIds($unit), $this->visibleDealers($unit, $company, $request), $return);

        return response()->json(['data' => $this->presenter->fullReturn($company, $found, $request->user())]);
    }

    /** A delivery with, per line, how much may still be returned and the return window. */
    public function delivery(Request $request, string $organization, string $delivery): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->deliveries->find($company, $this->unitIds($unit), $this->visibleDealers($unit, $company, $request), $delivery);
        $row = $this->presenter->deliveryRows($company, collect([$found]))[0];
        $claimed = $this->returns->claimed($company, (string) $found->getKey());
        $row['lines'] = array_map(fn (array $line) => [...$line, 'returnable_milli' => max(0, $line['quantity_milli'] - ($claimed[$line['id']] ?? 0))], $row['lines']);

        return response()->json(['data' => $row]);
    }

    public function store(ReturnRequest $request, string $organization, string $delivery): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->deliveries->find($company, $this->unitIds($unit), $this->visibleDealers($unit, $company, $request), $delivery);
        Gate::authorize('dealer_sales.edit', $this->unitOf($found->unit_id));
        $made = $this->returns->request($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->fullReturn($company, $made, $request->user())], $made->wasRecentlyCreated ? 201 : 200);
    }

    public function step(StepRequest $request, string $organization, string $return, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->returns->find($company, $this->unitIds($unit), $this->visibleDealers($unit, $company, $request), $return);
        if (! in_array($step, Returns::STEPS, true)) {
            throw DealerSalesException::unknownStep();
        }
        Gate::authorize('dealer_sales.approve', $this->unitOf($found->unit_id));
        $dealer = $this->directory->find($company, $found->dealer_id) ?? throw DealerSalesException::notFound('dealer');
        $done = $this->returns->decide($company, $found, $dealer, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->presenter->fullReturn($company, $done, $request->user())]);
    }

    /** @return list<string>|null */
    private function visibleDealers(Organization $unit, Organization $company, Request $request): ?array
    {
        return $this->directory->visibleIds($unit, $company, $request->user());
    }
}
