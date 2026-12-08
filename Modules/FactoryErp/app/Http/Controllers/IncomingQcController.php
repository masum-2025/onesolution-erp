<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Accounting\Services\Bills;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\IncomingDecisionRequest;
use Modules\FactoryErp\Http\Requests\IncomingInspectionRequest;
use Modules\FactoryErp\Models\DefectType;
use Modules\FactoryErp\Models\IncomingInspection;
use Modules\FactoryErp\Services\Capas;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\IncomingQuality;
use Modules\FactoryErp\Services\Quality;
use Modules\Inventory\Services\Stock;
use Modules\Procurement\Services\ReceivedGoods;

/**
 * Incoming inspection: lots of material checked when they come in (read
 * with factory_erp.view; written, decided and voided with factory_erp.qc;
 * taking a failed lot with factory_erp.manage), the pickers the form needs
 * (items, suppliers, goods receipts when Procurement is on), and the roll
 * check the cutting room asks before laying rolls.
 */
class IncomingQcController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private IncomingQuality $incoming,
        private Quality $quality,
        private Stock $stock,
        private Bills $bills,
        private Capas $capas,
        private ReceivedGoods $receivedGoods,
        private FactoryPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate([
            'decision' => ['nullable', 'in:pending,accept,reject,hold,deviation'],
            'item_id' => ['nullable', 'string', 'size:26'],
            'supplier_party_id' => ['nullable', 'string', 'size:26'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $inspections = $this->incoming->list($company, $unit, $filters);
        [$items, $suppliers] = $this->names($company, $inspections);

        return response()->json([
            'data' => $inspections->map(fn (IncomingInspection $inspection) => $this->presenter->incoming($inspection, $items, $suppliers))->values(),
            'meta' => $this->meta($company, $unit),
        ]);
    }

    public function show(string $organization, string $inspection): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->incoming->find($company, $unit, $inspection);
        Gate::authorize('factory_erp.view', $unit);

        return response()->json(['data' => $this->detail($company, $found), 'meta' => [...$this->meta($company, $unit),
            'capa' => $found->voided_at === null ? $this->capas->hint($company, $unit, 'incoming', $found->getKey(), $found->result === 'fail') : null]]);
    }

    public function store(IncomingInspectionRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.qc', $unit);
        $inspection = $this->incoming->record($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => $this->detail($company, $inspection),
            'meta' => ['capa' => $this->capas->hint($company, $unit, 'incoming', $inspection->getKey(), $inspection->result === 'fail')]], $inspection->wasRecentlyCreated ? 201 : 200);
    }

    public function decide(IncomingDecisionRequest $request, string $organization, string $inspection): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->incoming->find($company, $unit, $inspection);
        Gate::authorize('factory_erp.qc', $unit);
        $data = $request->validated();
        $decided = $this->incoming->decide($company, $found, (int) $data['base_version'], $data['decision'], isset($data['note']) ? trim($data['note']) : null,
            Gate::allows('factory_erp.manage', $unit), $request->user());

        return response()->json(['data' => $this->detail($company, $decided)]);
    }

    public function void(Request $request, string $organization, string $inspection): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->incoming->find($company, $unit, $inspection);
        Gate::authorize('factory_erp.qc', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['data' => $this->detail($company, $this->incoming->void($company, $found, (int) $data['base_version'], trim($data['reason']), $request->user()))]);
    }

    /** Items to pick (active Inventory items), by SKU, barcode or name. */
    public function items(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.qc', $unit);
        $search = $request->validate(['q' => ['nullable', 'string', 'max:80']])['q'] ?? null;

        return response()->json(['data' => array_map(fn (array $item) => ['id' => $item['id'], 'sku' => $item['sku'], 'name' => $item['name']],
            $this->stock->items($company, null, $search, 50))]);
    }

    /** Suppliers to pick (vendors kept in Accounting). */
    public function suppliers(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.qc', $unit);
        $search = $request->validate(['q' => ['nullable', 'string', 'max:80']])['q'] ?? null;
        $vendors = $this->bills->available($company) ? $this->bills->vendors($company, null, $search, 50) : [];

        return response()->json(['data' => array_values(array_map(fn (array $vendor) => ['id' => $vendor['id'], 'name' => $vendor['name'], 'code' => $vendor['code']],
            array_filter($vendors, fn (array $vendor) => $vendor['is_active'])))]);
    }

    /** Goods receipts of the last 90 days (empty when Procurement is off), optionally with an item or matching a GRN / PO number. */
    public function receipts(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.qc', $unit);
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:40'], 'item_id' => ['nullable', 'string', 'size:26']]);
        $since = $this->floor->today($company)->subDays(90)->toDateString();
        $receipts = $this->receivedGoods->recent($company, $this->floor->subtreeIds($company), $since, $filters['item_id'] ?? null, $filters['q'] ?? null);
        $itemIds = array_values(array_unique(array_merge(...array_map(fn (array $receipt) => array_column($receipt['lines'], 'item_id'), $receipts ?: [['lines' => []]]))));
        $items = collect($itemIds === [] ? [] : $this->stock->items($company, $itemIds))->keyBy('id');
        $partyIds = array_values(array_unique(array_filter(array_column($receipts, 'party_id'))));
        $parties = collect($partyIds === [] || ! $this->bills->available($company) ? [] : $this->bills->vendors($company, $partyIds))->keyBy('id');

        return response()->json([
            'data' => array_map(fn (array $receipt) => [
                ...array_intersect_key($receipt, array_flip(['id', 'grn_number', 'received_on', 'order_number'])),
                'supplier' => isset($parties[$receipt['party_id']]) ? ['id' => $receipt['party_id'], 'name' => $parties[$receipt['party_id']]['name']] : null,
                'lines' => array_map(fn (array $line) => [...$line, 'sku' => $items[$line['item_id']]['sku'] ?? null, 'name' => $items[$line['item_id']]['name'] ?? null], $receipt['lines']),
            ], $receipts),
            'meta' => ['available' => $this->receivedGoods->available($company)],
        ]);
    }

    /** Which of these rolls of an item failed incoming inspection (or are of a rejected lot), and whether the company blocks laying them. */
    public function rollCheck(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        // Roll numbers comma separated (as a query string carries them).
        $data = $request->validate(['item_id' => ['required', 'string', 'size:26'], 'rolls' => ['required', 'string', 'max:8200']]);
        $rolls = array_slice(explode(',', $data['rolls']), 0, 200);

        return response()->json(['data' => [
            'bad' => $this->incoming->badRolls($company, $data['item_id'], $rolls),
            'mode' => $this->incoming->settings($unit)['failed_roll_in_lay'],
        ]]);
    }

    /** @return array<string, mixed> */
    private function detail($company, IncomingInspection $inspection): array
    {
        [$items, $suppliers] = $this->names($company, collect([$inspection]));

        return $this->presenter->incoming($inspection, $items, $suppliers, $this->incoming->rollsOf($company, $inspection), $this->incoming->defectsOf($company, $inspection));
    }

    /** @return array<string, mixed> */
    private function meta($company, $unit): array
    {
        $settings = $this->incoming->settings($unit);

        return [
            'settings' => $settings,
            'defect_types' => $this->quality->defectTypesFor($company, 'incoming')->map(fn (DefectType $type) => $this->presenter->defectType($type))->values(),
            'receipts_available' => $this->receivedGoods->available($company),
            'pending' => $this->incoming->list($company, $unit, ['decision' => 'pending'])->count(),
            'can_decide_failed' => Gate::allows('factory_erp.manage', $unit),
            'aql_levels' => array_map(fn (array $level) => ['up_to' => $level[0], 'sample' => $level[1], 'accept' => $level[2][$settings['aql']] ?? null],
                (require module_path('FactoryErp', 'database/data/aql.php'))['levels']),
        ];
    }

    /**
     * Item and supplier names for the inspections.
     *
     * @param  Collection<int, IncomingInspection>  $inspections
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function names($company, Collection $inspections): array
    {
        $itemIds = $inspections->pluck('item_id')->unique()->values()->all();
        $partyIds = $inspections->pluck('supplier_party_id')->filter()->unique()->values()->all();
        $items = $itemIds === [] ? [] : collect($this->stock->items($company, $itemIds))->keyBy('id')->all();
        $suppliers = $partyIds === [] || ! $this->bills->available($company) ? [] : collect($this->bills->vendors($company, $partyIds))->keyBy('id')->all();

        return [$items, $suppliers];
    }
}
