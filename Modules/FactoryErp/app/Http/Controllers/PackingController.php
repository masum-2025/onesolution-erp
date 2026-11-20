<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\Requests\CartonTypeRequest;
use Modules\FactoryErp\Http\Requests\PackingListRequest;
use Modules\FactoryErp\Models\CartonType;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\PackingCarton;
use Modules\FactoryErp\Models\PackingList;
use Modules\FactoryErp\Models\Shipment;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\CartonTypes;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\PackAccess;
use Modules\FactoryErp\Services\PackingLists;
use Modules\FactoryErp\Support\VariantKey;

/**
 * Finishing and packing: packing lists read with factory_erp.view; made,
 * previewed, changed, confirmed and (drafts) cancelled by whoever may pack
 * (PackAccess: factory_erp.pack, or produce when the company says so); a
 * confirmed list cancelled and carton types set up with factory_erp.manage.
 */
class PackingController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private PackingLists $lists,
        private CartonTypes $types,
        private PackAccess $access,
        private Organizations $buyers,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:draft,confirmed,shipped,cancelled'],
            'order_id' => ['nullable', 'string', 'size:26'],
        ]);
        $lists = $this->lists->list($company, $this->floor->subtreeIds($unit), array_filter($filters));
        $orders = $this->floor->query(Order::class, $company)->whereKey($lists->pluck('order_id')->unique()->values()->all())->get(['id', 'number', 'po_number'])->keyBy('id');

        return response()->json([
            'data' => $lists->map(fn (PackingList $list) => [
                ...$this->row($list),
                'order_number' => $orders[$list->order_id]->number ?? null,
                'po_number' => $orders[$list->order_id]->po_number ?? null,
            ])->values(),
            'meta' => ['can_pack' => $this->access->allows($unit), 'can_manage' => Gate::allows('factory_erp.manage', $company)],
        ]);
    }

    /** What the screen needs to make a list for an order: what is left per variant, the boxes, the rules. */
    public function start(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->access->authorize($unit);
        $data = $request->validate(['order_id' => ['required', 'string', 'size:26']]);
        $order = $this->orderIn($unit, $company, $data['order_id']);
        $this->lists->assertOrder($order);
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->first();
        $left = $this->lists->left($company, $unit, $order);
        $context = $this->contexts->forOrganization($unit);

        return response()->json(['data' => [
            'order' => ['id' => $order->getKey(), 'number' => $order->number, 'po_number' => $order->po_number, 'status' => $order->status],
            'variants' => array_map(fn (string $key) => ['variant_key' => $key, 'left' => $left[$key]], $style ? VariantKey::sort($style, array_keys($left)) : array_keys($left)),
            'carton_types' => $this->types->list($company, true)->map(fn (CartonType $type) => $this->type($type))->values(),
            'rules' => [
                'part_carton' => (string) $this->rules->get('factory_erp.pack_part_carton', $context),
                'over_percent' => (int) $this->rules->get('factory_erp.pack_over_percent', $context),
            ],
        ]]);
    }

    public function show(string $organization, string $list): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return response()->json(['data' => $this->detail($unit, $company, $this->find($unit, $company, $list))]);
    }

    public function preview(PackingListRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->access->authorize($unit);
        $data = $request->validated();
        $order = $this->orderIn($unit, $company, $data['order_id']);

        return response()->json(['data' => $this->lists->preview($company, $unit, $order, $data)]);
    }

    public function store(PackingListRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->access->authorize($unit);
        $data = $request->validated();
        $order = $this->orderIn($unit, $company, $data['order_id']);
        $list = $this->lists->create($company, $unit, $order, $data, $request->user());

        return response()->json(['data' => $this->detail($unit, $company, $list)], $list->wasRecentlyCreated ? 201 : 200);
    }

    public function update(PackingListRequest $request, string $organization, string $list): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $list);
        $this->access->authorize($unit);

        return response()->json(['data' => $this->detail($unit, $company, $this->lists->update($company, $unit, $found, $request->validated(), $request->user()))]);
    }

    public function confirm(Request $request, string $organization, string $list): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $list);
        $this->access->authorize($unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->detail($unit, $company, $this->lists->confirm($company, $unit, $found, (int) $data['base_version'], $request->user()))]);
    }

    public function cancel(Request $request, string $organization, string $list): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $list);
        if ($found->status === 'draft') {
            $this->access->authorize($unit);
        } else {
            Gate::authorize('factory_erp.manage', $company);
        }
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['sometimes', 'nullable', 'string', 'max:300']]);
        $reason = isset($data['reason']) ? trim($data['reason']) : null;

        return response()->json(['data' => $this->detail($unit, $company, $this->lists->cancel($company, $found, (int) $data['base_version'], $reason === '' ? null : $reason, $request->user()))]);
    }

    /** A carton's code scanned (a barcode reader types it and presses Enter): packed, on a pallet when given. */
    public function scan(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->access->authorize($unit);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:48'],
            'pallet_no' => ['sometimes', 'nullable', 'string', 'max:20'],
            'op_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $done = $this->lists->scan($company, $unit, $data['code'], $data['pallet_no'] ?? null, $request->user());
        $counts = $this->lists->packedCounts($company, [$done['list']->getKey()])[$done['list']->getKey()] ?? ['packed' => 0, 'loaded' => 0];

        return response()->json([
            'data' => [
                'id' => $done['carton']->getKey(),
                ...$done['carton']->only(['carton_no', 'code', 'pieces', 'pallet_no', 'status']),
                'lines' => $this->lists->lines($company, $done['list'])[$done['carton']->getKey()] ?? [],
            ],
            'meta' => [
                'already' => $done['already'],
                'list' => ['id' => $done['list']->getKey(), 'number' => $done['list']->number, 'cartons' => $done['list']->cartons, 'packed' => $counts['packed'] + $counts['loaded']],
            ],
        ]);
    }

    public function unpack(Request $request, string $organization, string $list, string $carton): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $list);
        $this->access->authorize($unit);
        if ($found->status !== 'confirmed') {
            throw FactoryException::wrongStatus();
        }
        $this->lists->unpack($company, $found, $carton, $request->user());

        return response()->json(['data' => $this->detail($unit, $company, $found)]);
    }

    public function pallet(Request $request, string $organization, string $list): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $list);
        $this->access->authorize($unit);
        $data = $request->validate([
            'from_no' => ['required', 'integer', 'min:1', 'max:1000000'],
            'to_no' => ['required', 'integer', 'min:1', 'max:1000000'],
            'pallet_no' => ['present', 'nullable', 'string', 'max:20'],
        ]);
        $count = $this->lists->pallet($company, $found, (int) $data['from_no'], (int) $data['to_no'], $data['pallet_no']);

        return response()->json(['data' => $this->detail($unit, $company, $found), 'meta' => ['changed' => $count]]);
    }

    public function cartonTypes(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return response()->json([
            'data' => $this->types->list($company, false)->map(fn (CartonType $type) => $this->type($type))->values(),
            'meta' => ['can_manage' => Gate::allows('factory_erp.manage', $company)],
        ]);
    }

    public function storeCartonType(CartonTypeRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);

        return response()->json(['data' => $this->type($this->types->save($company, null, $request->validated(), $request->user()))], 201);
    }

    public function updateCartonType(CartonTypeRequest $request, string $organization, string $type): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);
        $found = $this->floor->query(CartonType::class, $company)->whereKey($type)->first() ?? throw FactoryException::notFound('carton_type');

        return response()->json(['data' => $this->type($this->types->save($company, $found, $request->validated(), $request->user()))]);
    }

    private function find($unit, $company, string $id): PackingList
    {
        return $this->floor->query(PackingList::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('packing_list');
    }

    /** @return array<string, mixed> */
    private function row(PackingList $list): array
    {
        return [
            'id' => $list->getKey(),
            ...$list->only(['unit_id', 'order_id', 'number', 'method', 'carton_type_id', 'net_grams_each', 'status', 'shipment_id', 'cartons', 'pieces',
                'net_grams', 'gross_grams', 'volume_cm3', 'note', 'cancel_reason', 'version']),
            'confirmed_at' => $list->confirmed_at?->toIso8601String(),
            'created_at' => $list->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function type(CartonType $type): array
    {
        return [
            'id' => $type->getKey(),
            ...$type->only(['code', 'name', 'length_mm', 'width_mm', 'height_mm', 'tare_grams', 'max_pieces', 'is_active', 'version']),
            'volume_cm3' => $type->volumeCm3(),
        ];
    }

    /** The list with its order, buyer, style, box, cartons and pieces per variant (the detail and the print). */
    private function detail($unit, $company, PackingList $list): array
    {
        $order = $this->floor->query(Order::class, $company)->whereKey($list->order_id)->firstOrFail();
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->first();
        $buyer = $order->buyer_id ? ($this->buyers->many($company, [$order->buyer_id])[$order->buyer_id] ?? null) : null;
        $type = $list->carton_type_id ? $this->floor->query(CartonType::class, $company)->whereKey($list->carton_type_id)->first() : null;
        $lines = $this->lists->lines($company, $list);
        $totals = $this->lists->variantTotals($company, $list);
        $keys = $style ? VariantKey::sort($style, array_keys($totals)) : array_keys($totals);
        $context = $this->contexts->forOrganization($unit);

        return [
            ...$this->row($list),
            'order' => ['id' => $order->getKey(), 'number' => $order->number, 'po_number' => $order->po_number, 'ship_on' => $order->ship_on?->toDateString(), 'status' => $order->status],
            'buyer_name' => $buyer['name'] ?? null,
            'style' => $style ? ['code' => $style->code, 'name' => $style->name] : null,
            'carton_type' => $type ? $this->type($type) : null,
            'cartons_list' => $this->lists->cartons($company, $list)->map(fn (PackingCarton $carton) => [
                'id' => $carton->getKey(),
                ...$carton->only(['carton_no', 'code', 'pieces', 'net_grams', 'gross_grams', 'pallet_no', 'status']),
                'packed_at' => $carton->packed_at?->toIso8601String(),
                'lines' => $lines[$carton->getKey()] ?? [],
            ])->values(),
            'totals' => array_map(fn (string $key) => ['variant_key' => $key, 'pieces' => $totals[$key]], $keys),
            'packed' => array_sum($this->lists->packedCounts($company, [$list->getKey()])[$list->getKey()] ?? []),
            'shipment_number' => $list->shipment_id ? $this->floor->query(Shipment::class, $company)->whereKey($list->shipment_id)->value('number') : null,
            'left' => $list->status === 'draft' ? $this->lists->left($company, $unit, $order, $list->getKey()) : null,
            'carton_label_size' => (string) $this->rules->get('factory_erp.carton_label_size', $context),
            'can' => [
                'pack' => $this->access->allows($unit),
                'manage' => Gate::allows('factory_erp.manage', $company),
            ],
        ];
    }
}
