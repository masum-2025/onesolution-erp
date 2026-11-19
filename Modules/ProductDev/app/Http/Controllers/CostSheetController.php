<?php

namespace Modules\ProductDev\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Http\Controllers\Concerns\FindsProductDev;
use Modules\ProductDev\Http\ProductDevPresenter;
use Modules\ProductDev\Http\Requests\CostSheetRequest;
use Modules\ProductDev\Models\CostComponent;
use Modules\ProductDev\Models\CostSheet;
use Modules\ProductDev\Services\Costing;
use Modules\ProductDev\Services\CostSheets;
use Modules\ProductDev\Services\TechPacks;
use Modules\ProductDev\Services\Workshop;

/**
 * Cost sheets in the unit and below, and costing against actual for an
 * order. Prices are not for every viewer: read by who costs
 * (product_dev.cost) or approves (product_dev.approve); written and
 * submitted by product_dev.cost; approved or given back by someone else
 * (product_dev.approve). Each at the sheet's (or order's) unit.
 */
class CostSheetController extends Controller
{
    use FindsProductDev;

    private const STEPS = ['submit', 'approve', 'return'];

    public function __construct(
        private Workshop $workshop,
        private CostSheets $sheets,
        private Costing $costing,
        private TechPacks $techPacks,
        private ProductDevPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayRead($unit);
        $filters = $request->validate(['status' => ['nullable', 'in:'.implode(',', CostSheet::STATUSES)], 'style_id' => ['nullable', 'string', 'size:26']]);

        return response()->json(['data' => $this->shapedAll($company, $this->sheets->list($company, $this->unitIds($unit), $filters['status'] ?? null, $filters['style_id'] ?? null))]);
    }

    public function ofStyle(string $organization, string $style): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayRead($unit);
        $found = $this->techPacks->styleOf($company, $style);
        $sheets = $this->sheets->list($company, $this->unitIds($unit), null, $style)->sortByDesc('revision')->values();

        return response()->json(['data' => $this->shapedAll($company, $sheets), 'meta' => ['style' => $found]]);
    }

    public function show(string $organization, string $costSheet): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(CostSheet::class, $unit, $company, $costSheet, 'cost_sheet');
        $this->mayRead($this->unitOf($found->unit_id));

        return response()->json(['data' => $this->shaped($company, $found)]);
    }

    public function store(CostSheetRequest $request, string $organization, string $style): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('product_dev.cost', $at);
        $sheet = $this->sheets->create($company, $at, $style, $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($company, $sheet)], 201);
    }

    public function update(CostSheetRequest $request, string $organization, string $costSheet): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(CostSheet::class, $unit, $company, $costSheet, 'cost_sheet');
        Gate::authorize('product_dev.cost', $this->unitOf($found->unit_id));
        $saved = $this->sheets->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($company, $saved)]);
    }

    public function step(CostSheetRequest $request, string $organization, string $costSheet, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(CostSheet::class, $unit, $company, $costSheet, 'cost_sheet');
        if (! in_array($step, self::STEPS, true)) {
            throw ProductDevException::unknownStep();
        }
        Gate::authorize($step === 'submit' ? 'product_dev.cost' : 'product_dev.approve', $this->unitOf($found->unit_id));
        $version = (int) $request->validated('base_version');
        $actor = $request->user();

        $changed = match ($step) {
            'submit' => $this->sheets->submit($company, $found, $version, $actor),
            'approve' => $this->sheets->approve($company, $found, $version, $actor),
            'return' => $this->sheets->giveBack($company, $found, $version, (string) $request->validated('reason'), $actor),
        };

        return response()->json(['data' => $this->shaped($company, $changed)]);
    }

    /** Factory orders of the unit and below (not cancelled), newest first, to pick one for costing; ?style_id= narrows. */
    public function orders(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->mayRead($unit);
        $styleId = $request->validate(['style_id' => ['nullable', 'string', 'size:26']])['style_id'] ?? null;
        $orders = app(BuyerOrders::class)->list($company, $this->unitIds($unit), ['draft', 'confirmed', 'in_production', 'shipped']);

        return response()->json(['data' => array_values(array_filter($orders, fn (array $order) => $styleId === null || $order['style_id'] === $styleId))]);
    }

    /** The style's approved cost sheet against what a factory order of the unit (or below) used so far. */
    public function costing(string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        $this->mayRead($this->unitOf($found['unit_id']));
        $result = $this->costing->forOrder($company, $found);
        $items = $this->presenter->items($company, array_column($result['materials'], 'item_id'));
        $result['materials'] = array_map(fn (array $row) => [
            ...$row, 'item_sku' => $items[$row['item_id']]['sku'] ?? null, 'item_name' => $items[$row['item_id']]['name'] ?? null,
        ], $result['materials']);

        return response()->json(['data' => $result]);
    }

    private function mayRead(Organization $at): void
    {
        if (! Gate::allows('product_dev.approve', $at)) {
            Gate::authorize('product_dev.cost', $at);
        }
    }

    /** @return array<string, mixed> */
    private function shaped(Organization $company, CostSheet $sheet): array
    {
        $lines = $this->sheets->lines($company, $sheet);
        $components = $this->workshop->query(CostComponent::class, $company)->whereKey($lines->pluck('component_id')->filter()->unique()->all())->get()->keyBy('id')->all();

        return $this->presenter->costSheet($sheet, $this->presenter->styles($company, [$sheet->style_id]), $this->presenter->people([$sheet->created_by, $sheet->approved_by]),
            $lines, $components, $this->presenter->items($company, $lines->pluck('item_id')->filter()->all()), $this->can($sheet));
    }

    /**
     * @param  Collection<int, CostSheet>  $sheets
     * @return list<array<string, mixed>>
     */
    private function shapedAll(Organization $company, Collection $sheets): array
    {
        $styles = $this->presenter->styles($company, $sheets->pluck('style_id')->all());
        $people = $this->presenter->people([...$sheets->pluck('created_by')->all(), ...$sheets->pluck('approved_by')->all()]);

        return $sheets->map(fn (CostSheet $sheet) => $this->presenter->costSheet($sheet, $styles, $people, can: $this->can($sheet)))->values()->all();
    }

    /** @return array<string, bool> */
    private function can(CostSheet $sheet): array
    {
        $at = $this->unitOf($sheet->unit_id);
        $costs = Gate::allows('product_dev.cost', $at);
        $approves = Gate::allows('product_dev.approve', $at) && $sheet->created_by !== auth()->id();

        return [
            'edit' => $costs && $sheet->status === 'draft',
            'submit' => $costs && $sheet->status === 'draft',
            'approve' => $approves && $sheet->status === 'submitted',
            'return' => $approves && $sheet->status === 'submitted',
            'revise' => $costs && in_array($sheet->status, ['approved', 'superseded'], true),
        ];
    }
}
