<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Events\CartonPacked;
use Modules\FactoryErp\Events\PackingConfirmed;
use Modules\FactoryErp\Events\PackingShipped;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\CartonType;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\PackingCarton;
use Modules\FactoryErp\Models\PackingCartonLine;
use Modules\FactoryErp\Models\PackingList;
use Modules\FactoryErp\Models\Sequence;
use Modules\FactoryErp\Support\PackingPlan;

/**
 * Packing lists of an order (finishing and packing).
 *
 * - Made from a plan (solid, ratio or assorted, see PackingPlan) on a
 *   confirmed or running order; the server works out every carton, its
 *   code (list number + carton number, for the label barcode and the pack
 *   scan), the weights (net per piece × pieces, + the empty box) and the
 *   volume. Carton numbers run on across the order's lists.
 * - Each variant at most the order's quantity plus rule
 *   factory_erp.pack_over_percent, less what the order's other lists
 *   (not cancelled) already hold. Not checked against finished goods:
 *   packing comes before the store receipt; the shipment checks that.
 * - A part carton (solid) by rule factory_erp.pack_part_carton: allow,
 *   or leave the rest for another list.
 * - draft (changed by replacing the plan) → confirmed (locked, audited) →
 *   shipped (MF-8 part 2); cancelled: a draft by the packer, a confirmed
 *   one by a manager with a reason. Never deleted.
 */
class PackingLists
{
    public function __construct(
        private Floor $floor,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * What the plan would make, nothing stored (the screen's preview).
     *
     * @param  array<string, mixed>  $data  Validated by PackingListRequest.
     * @return array{cartons: list<array<string, mixed>>, rest: array<string, int>, totals: array<string, int>, left: array<string, int>, summary: array<string, int>}
     */
    public function preview(Organization $company, Organization $unit, Order $order, array $data, ?PackingList $list = null): array
    {
        $this->assertOrder($order);
        $type = $this->cartonType($company, $data['carton_type_id'] ?? null);
        $left = $this->left($company, $unit, $order, $list?->getKey());
        $built = $this->build($unit, $data, $left, $type);
        $first = $this->nextCartonNo($company, $order, $list?->getKey());

        return [
            'cartons' => array_map(fn (array $carton, int $index) => ['carton_no' => $first + $index, ...$carton], $built['cartons'], array_keys($built['cartons'])),
            'rest' => $built['rest'],
            'totals' => PackingPlan::totals(array_column($built['cartons'], 'lines')),
            'left' => $left,
            'summary' => $this->summary($built['cartons'], $type),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  Validated by PackingListRequest.
     */
    public function create(Organization $company, Organization $unit, Order $order, array $data, User $actor): PackingList
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(PackingList::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }

        return $this->floor->transaction($company, function () use ($company, $unit, $order, $data, $actor) {
            $order = $this->floor->query(Order::class, $company)->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $plan = $this->preview($company, $unit, $order, $data);
            $list = $this->floor->query(PackingList::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $order->unit_id, 'order_id' => $order->getKey(), 'number' => $this->number($company, $unit),
                'method' => $data['method'], 'carton_type_id' => $data['carton_type_id'] ?? null, 'net_grams_each' => (int) ($data['net_grams_each'] ?? 0),
                'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, ...$plan['summary'],
            ]);
            $this->writeCartons($company, $list, $plan['cartons']);

            return $list;
        });
    }

    /**
     * Change a draft: its note, or its whole plan (cartons made again).
     *
     * @param  array<string, mixed>  $data  Validated by PackingListRequest.
     */
    public function update(Organization $company, Organization $unit, PackingList $list, array $data, User $actor): PackingList
    {
        return $this->floor->transaction($company, function () use ($company, $unit, $list, $data) {
            $list = $this->locked($company, $list, (int) $data['base_version']);
            if ($list->status !== 'draft') {
                throw FactoryException::wrongStatus();
            }
            if (array_key_exists('note', $data)) {
                $list->note = $data['note'];
            }
            if (isset($data['method'])) {
                $order = $this->floor->query(Order::class, $company)->whereKey($list->order_id)->lockForUpdate()->firstOrFail();
                $plan = $this->preview($company, $unit, $order, $data, $list);
                $list->fill(['method' => $data['method'], 'carton_type_id' => $data['carton_type_id'] ?? null, 'net_grams_each' => (int) ($data['net_grams_each'] ?? 0), ...$plan['summary']]);
                $this->floor->query(PackingCartonLine::class, $company)->where('packing_list_id', $list->getKey())->delete();
                $this->floor->query(PackingCarton::class, $company)->where('packing_list_id', $list->getKey())->delete();
                $this->writeCartons($company, $list, $plan['cartons']);
            }
            $list->version++;
            $list->save();

            return $list;
        });
    }

    /** Lock the list for shipping; pieces checked again against the order. */
    public function confirm(Organization $company, Organization $unit, PackingList $list, int $baseVersion, User $actor): PackingList
    {
        return $this->floor->transaction($company, function () use ($company, $unit, $list, $baseVersion, $actor) {
            $order = $this->floor->query(Order::class, $company)->whereKey($list->order_id)->lockForUpdate()->firstOrFail();
            $list = $this->locked($company, $list, $baseVersion);
            if ($list->status !== 'draft') {
                throw FactoryException::wrongStatus();
            }
            $this->assertOrder($order);
            if ($list->cartons === 0) {
                throw FactoryException::packingEmpty();
            }
            $this->assertWithin($this->variantTotals($company, $list), $this->left($company, $unit, $order, $list->getKey()));
            $list->forceFill(['status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $actor->getKey(), 'version' => $list->version + 1])->save();
            $this->audit->record('factory_erp.packing_confirmed', $list, old: ['status' => 'draft'],
                new: ['status' => 'confirmed', 'number' => $list->number, 'cartons' => $list->cartons, 'pieces' => $list->pieces], actor: $actor, organizationId: $company->getKey());
            PackingConfirmed::dispatch($company->getKey(), $list->getKey(), $list->order_id);

            return $list;
        });
    }

    /** A draft (by the packer) or a confirmed list not on a shipment (by a manager, checked by the caller). */
    public function cancel(Organization $company, PackingList $list, int $baseVersion, ?string $reason, User $actor): PackingList
    {
        return $this->floor->transaction($company, function () use ($company, $list, $baseVersion, $reason, $actor) {
            $list = $this->locked($company, $list, $baseVersion);
            if (! in_array($list->status, ['draft', 'confirmed'], true) || $list->shipment_id !== null) {
                throw FactoryException::wrongStatus();
            }
            if ($list->status === 'confirmed' && trim((string) $reason) === '') {
                throw ValidationException::withMessages(['reason' => __('factory_erp::factory.validation.packing_cancel_reason')]);
            }
            $old = $list->status;
            $list->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason, 'version' => $list->version + 1])->save();
            $this->audit->record('factory_erp.packing_cancelled', $list, old: ['status' => $old], new: ['status' => 'cancelled'], reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $list;
        });
    }

    /**
     * A carton's code scanned on the floor: planned → packed (who, when),
     * on a pallet when one is given. Scanning a packed carton again changes
     * nothing but the pallet (the same scan twice, or an offline replay,
     * counts once). Only cartons of confirmed lists at the actor's units.
     *
     * @return array{carton: PackingCarton, list: PackingList, already: bool}
     */
    public function scan(Organization $company, Organization $unit, string $code, ?string $pallet, User $actor): array
    {
        return $this->floor->transaction($company, function () use ($company, $unit, $code, $pallet, $actor) {
            $carton = $this->floor->query(PackingCarton::class, $company)->where('code', strtoupper(trim($code)))->lockForUpdate()->first()
                ?? throw FactoryException::notFound('carton');
            $list = $this->floor->query(PackingList::class, $company)->whereKey($carton->packing_list_id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
                ?? throw FactoryException::notFound('carton');
            if ($list->status !== 'confirmed') {
                throw FactoryException::cartonNotPackable($list->status);
            }
            $already = $carton->status !== 'planned';
            if (! $already) {
                $carton->forceFill(['status' => 'packed', 'packed_at' => now(), 'packed_by' => $actor->getKey()]);
            }
            if ($pallet !== null && trim($pallet) !== '') {
                $carton->pallet_no = trim($pallet);
            }
            $carton->save();
            if (! $already) {
                CartonPacked::dispatch($company->getKey(), $list->getKey(), $carton->getKey());
            }

            return ['carton' => $carton, 'list' => $list, 'already' => $already];
        });
    }

    /** A carton packed by mistake goes back to planned (not once it is loaded). */
    public function unpack(Organization $company, PackingList $list, string $cartonId, User $actor): PackingCarton
    {
        return $this->floor->transaction($company, function () use ($company, $list, $cartonId, $actor) {
            $carton = $this->floor->query(PackingCarton::class, $company)->whereKey($cartonId)->where('packing_list_id', $list->getKey())->lockForUpdate()->first()
                ?? throw FactoryException::notFound('carton');
            if ($carton->status !== 'packed') {
                throw FactoryException::wrongStatus();
            }
            $carton->forceFill(['status' => 'planned', 'packed_at' => null, 'packed_by' => null])->save();
            $this->audit->record('factory_erp.carton_unpacked', $list, new: ['carton_no' => $carton->carton_no, 'code' => $carton->code], actor: $actor, organizationId: $company->getKey());

            return $carton;
        });
    }

    /** Cartons from-to of a draft or confirmed list put on a pallet (null: taken off). Returns how many. */
    public function pallet(Organization $company, PackingList $list, int $from, int $to, ?string $pallet): int
    {
        if (! in_array($list->status, ['draft', 'confirmed'], true)) {
            throw FactoryException::wrongStatus();
        }
        if ($to < $from) {
            throw FactoryException::cartonRun($from, $to);
        }

        return $this->floor->query(PackingCarton::class, $company)->where('packing_list_id', $list->getKey())->whereBetween('carton_no', [$from, $to])
            ->update(['pallet_no' => $pallet === null || trim($pallet) === '' ? null : trim($pallet), 'updated_at' => now()]);
    }

    /** @return array{packed: int, loaded: int} by list id */
    public function packedCounts(Organization $company, array $listIds): array
    {
        $counts = [];
        if ($listIds === []) {
            return $counts;
        }
        foreach ($this->floor->query(PackingCarton::class, $company)->whereIn('packing_list_id', $listIds)->where('status', '!=', 'planned')->get(['packing_list_id', 'status']) as $carton) {
            $counts[$carton->packing_list_id] ??= ['packed' => 0, 'loaded' => 0];
            $counts[$carton->packing_list_id][$carton->status]++;
        }

        return $counts;
    }

    /**
     * Confirmed lists of the order that may go on a shipment (none taken by
     * another one); locked. Called inside the shipment's transaction.
     *
     * @param  list<string>  $ids
     * @return Collection<int, PackingList>
     */
    public function takeForShipment(Organization $company, string $orderId, string $shipmentId, array $ids): Collection
    {
        $lists = $this->floor->query(PackingList::class, $company)->whereKey($ids)->lockForUpdate()->get();
        if ($lists->count() !== count(array_unique($ids))) {
            throw FactoryException::notFound('packing_list');
        }
        foreach ($lists as $list) {
            if ($list->order_id !== $orderId || $list->status !== 'confirmed' || ($list->shipment_id !== null && $list->shipment_id !== $shipmentId)) {
                throw FactoryException::packingNotFree($list->number);
            }
        }
        $this->floor->query(PackingList::class, $company)->whereKey($ids)->update(['shipment_id' => $shipmentId, 'updated_at' => now()]);

        return $lists->sortBy('number')->values();
    }

    /** The shipment lets go of its lists (cartons typed instead, or other lists picked). */
    public function releaseFromShipment(Organization $company, string $shipmentId): void
    {
        $this->floor->query(PackingList::class, $company)->where('shipment_id', $shipmentId)->where('status', 'confirmed')->update(['shipment_id' => null, 'updated_at' => now()]);
    }

    /**
     * The shipment's carton rows from its lists: cartons in a row with the
     * same single variant, pieces, weights and box become one run; a
     * carton with several variants is one row per variant, weights and size
     * on its first row (the others share the carton).
     *
     * @param  Collection<int, PackingList>  $lists
     * @return list<array<string, mixed>>
     */
    public function shipmentCartons(Organization $company, Collection $lists): array
    {
        $types = $this->floor->query(CartonType::class, $company)->whereKey($lists->pluck('carton_type_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $rows = [];
        foreach ($lists as $list) {
            $type = $list->carton_type_id ? ($types[$list->carton_type_id] ?? null) : null;
            $size = ['length_mm' => $type?->length_mm ?? 0, 'width_mm' => $type?->width_mm ?? 0, 'height_mm' => $type?->height_mm ?? 0];
            $lines = $this->lines($company, $list);
            $run = null;
            foreach ($this->cartons($company, $list) as $carton) {
                $parts = $lines[$carton->getKey()] ?? [];
                if (count($parts) === 1) {
                    $row = ['packing_list_id' => $list->getKey(), 'shares_carton' => false, 'variant_key' => $parts[0]['variant_key'], 'pieces_each' => $parts[0]['pieces'],
                        'net_grams_each' => $carton->net_grams, 'gross_grams_each' => $carton->gross_grams, ...$size];
                    if ($run !== null && $run['to_no'] === $carton->carton_no - 1 && array_diff_key($run, ['from_no' => 1, 'to_no' => 1]) === $row) {
                        $run['to_no'] = $carton->carton_no;

                        continue;
                    }
                    if ($run !== null) {
                        $rows[] = $run;
                    }
                    $run = ['from_no' => $carton->carton_no, 'to_no' => $carton->carton_no, ...$row];

                    continue;
                }
                if ($run !== null) {
                    $rows[] = $run;
                    $run = null;
                }
                foreach ($parts as $index => $part) {
                    $first = $index === 0;
                    $rows[] = ['from_no' => $carton->carton_no, 'to_no' => $carton->carton_no, 'packing_list_id' => $list->getKey(), 'shares_carton' => ! $first,
                        'variant_key' => $part['variant_key'], 'pieces_each' => $part['pieces'],
                        'net_grams_each' => $first ? $carton->net_grams : 0, 'gross_grams_each' => $first ? $carton->gross_grams : 0,
                        'length_mm' => $first ? $size['length_mm'] : 0, 'width_mm' => $first ? $size['width_mm'] : 0, 'height_mm' => $first ? $size['height_mm'] : 0];
                }
            }
            if ($run !== null) {
                $rows[] = $run;
            }
        }

        return $rows;
    }

    /** The shipment left: its lists shipped and their cartons loaded. Called inside the shipment's transaction. */
    public function shipped(Organization $company, string $shipmentId, User $actor): void
    {
        $lists = $this->floor->query(PackingList::class, $company)->where('shipment_id', $shipmentId)->where('status', 'confirmed')->get();
        foreach ($lists as $list) {
            $list->forceFill(['status' => 'shipped', 'version' => $list->version + 1])->save();
            $this->floor->query(PackingCarton::class, $company)->where('packing_list_id', $list->getKey())->update(['status' => 'loaded', 'updated_at' => now()]);
            $this->audit->record('factory_erp.packing_shipped', $list, old: ['status' => 'confirmed'], new: ['status' => 'shipped', 'shipment_id' => $shipmentId], actor: $actor, organizationId: $company->getKey());
            PackingShipped::dispatch($company->getKey(), $list->getKey(), $shipmentId);
        }
    }

    /** @return bool whether the shipment has packing lists */
    public function onShipment(Organization $company, string $shipmentId): bool
    {
        return $this->floor->query(PackingList::class, $company)->where('shipment_id', $shipmentId)->exists();
    }

    /**
     * @param  list<string>  $units
     * @param  array{status?: string|null, order_id?: string|null}  $filters
     * @return Collection<int, PackingList>
     */
    public function list(Organization $company, array $units, array $filters): Collection
    {
        return $this->floor->query(PackingList::class, $company)->whereIn('unit_id', $units)
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['order_id']), fn ($query) => $query->where('order_id', $filters['order_id']))
            ->orderByDesc('id')->limit(500)->get();
    }

    /** @return Collection<int, PackingCarton> */
    public function cartons(Organization $company, PackingList $list): Collection
    {
        return $this->floor->query(PackingCarton::class, $company)->where('packing_list_id', $list->getKey())->orderBy('carton_no')->get();
    }

    /** @return array<string, list<array{variant_key: string, pieces: int}>> lines by carton id */
    public function lines(Organization $company, PackingList $list): array
    {
        $lines = [];
        foreach ($this->floor->query(PackingCartonLine::class, $company)->where('packing_list_id', $list->getKey())->orderBy('id')->get() as $line) {
            $lines[$line->carton_id][] = ['variant_key' => $line->variant_key, 'pieces' => $line->pieces];
        }

        return $lines;
    }

    /** @return array<string, int> pieces by variant */
    public function variantTotals(Organization $company, PackingList $list): array
    {
        $totals = [];
        foreach ($this->floor->query(PackingCartonLine::class, $company)->where('packing_list_id', $list->getKey())->get(['variant_key', 'pieces']) as $line) {
            $totals[$line->variant_key] = ($totals[$line->variant_key] ?? 0) + $line->pieces;
        }

        return $totals;
    }

    /**
     * Pieces of each variant this list may still hold: the order's quantity
     * plus the over-pack allowance, less the order's other lists.
     *
     * @return array<string, int>
     */
    public function left(Organization $company, Organization $unit, Order $order, ?string $exceptList = null): array
    {
        $over = (int) $this->rules->get('factory_erp.pack_over_percent', $this->contexts->forOrganization($unit));
        $left = [];
        foreach ($this->floor->query(OrderLine::class, $company)->where('order_id', $order->getKey())->where('quantity', '>', 0)->get() as $line) {
            $left[$line->variant_key] = intdiv($line->quantity * (100 + $over), 100);
        }
        $others = $this->floor->query(PackingList::class, $company)->where('order_id', $order->getKey())->where('status', '!=', 'cancelled')
            ->when($exceptList !== null, fn ($query) => $query->whereKeyNot($exceptList))->pluck('id');
        if ($others->isNotEmpty()) {
            foreach ($this->floor->query(PackingCartonLine::class, $company)->whereIn('packing_list_id', $others)->get(['variant_key', 'pieces']) as $line) {
                if (isset($left[$line->variant_key])) {
                    $left[$line->variant_key] -= $line->pieces;
                }
            }
        }

        return array_map(fn (int $pieces) => max(0, $pieces), $left);
    }

    /** The carton type, active and of this company (null: none picked). */
    public function cartonType(Organization $company, ?string $id): ?CartonType
    {
        if ($id === null) {
            return null;
        }

        return $this->floor->query(CartonType::class, $company)->whereKey($id)->where('is_active', true)->first() ?? throw FactoryException::notFound('carton_type');
    }

    public function assertOrder(Order $order): void
    {
        if (! in_array($order->status, ['confirmed', 'in_production'], true)) {
            throw FactoryException::packingOrderStatus();
        }
    }

    /**
     * Cartons with weights, checked against what is left and the box size.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $left
     * @return array{cartons: list<array{lines: array<string, int>, pieces: int, net_grams: int, gross_grams: int}>, rest: array<string, int>}
     */
    private function build(Organization $unit, array $data, array $left, ?CartonType $type): array
    {
        $method = (string) $data['method'];
        $plan = $data;
        if ($method === 'ratio' && ! isset($plan['cartons'])) {
            $plan['cartons'] = PackingPlan::ratioFits($plan['ratio'] ?? [], $left);
        }
        $part = (string) $this->rules->get('factory_erp.pack_part_carton', $this->contexts->forOrganization($unit)) === 'allow';
        $made = PackingPlan::cartons($method, $plan, $part);
        if ($made['cartons'] === []) {
            throw FactoryException::packingEmpty();
        }
        if (count($made['cartons']) > 5000) {
            throw ValidationException::withMessages(['cartons' => __('factory_erp::factory.validation.packing_too_many')]);
        }
        foreach (array_keys(PackingPlan::totals($made['cartons'])) as $key) {
            if (! array_key_exists($key, $left)) {
                throw FactoryException::notFound('variant');
            }
        }
        $this->assertWithin(PackingPlan::totals($made['cartons']), $left);
        $each = (int) ($data['net_grams_each'] ?? 0);
        $cartons = [];
        foreach ($made['cartons'] as $lines) {
            $pieces = array_sum($lines);
            if ($type?->max_pieces !== null && $pieces > $type->max_pieces) {
                throw FactoryException::cartonTooFull($pieces, $type->max_pieces);
            }
            $net = $pieces * $each;
            $cartons[] = ['lines' => $lines, 'pieces' => $pieces, 'net_grams' => $net, 'gross_grams' => $net + ($type?->tare_grams ?? 0)];
        }

        return ['cartons' => $cartons, 'rest' => $made['rest']];
    }

    /**
     * @param  array<string, int>  $wanted
     * @param  array<string, int>  $left
     */
    private function assertWithin(array $wanted, array $left): void
    {
        foreach ($wanted as $key => $pieces) {
            if ($pieces > ($left[$key] ?? 0)) {
                throw FactoryException::overStage('packed', (string) $key, $left[$key] ?? 0);
            }
        }
    }

    /**
     * @param  list<array{pieces: int, net_grams: int, gross_grams: int}>  $cartons
     * @return array{cartons: int, pieces: int, net_grams: int, gross_grams: int, volume_cm3: int}
     */
    private function summary(array $cartons, ?CartonType $type): array
    {
        return [
            'cartons' => count($cartons),
            'pieces' => array_sum(array_column($cartons, 'pieces')),
            'net_grams' => array_sum(array_column($cartons, 'net_grams')),
            'gross_grams' => array_sum(array_column($cartons, 'gross_grams')),
            'volume_cm3' => count($cartons) * ($type?->volumeCm3() ?? 0),
        ];
    }

    /** @param  list<array{carton_no: int, lines: array<string, int>, pieces: int, net_grams: int, gross_grams: int}>  $cartons */
    private function writeCartons(Organization $company, PackingList $list, array $cartons): void
    {
        foreach ($cartons as $carton) {
            $row = $this->floor->query(PackingCarton::class, $company)->create([
                'organization_id' => $company->getKey(), 'packing_list_id' => $list->getKey(), 'carton_no' => $carton['carton_no'],
                'code' => sprintf('%s-%04d', $list->number, $carton['carton_no']), 'pieces' => $carton['pieces'],
                'net_grams' => $carton['net_grams'], 'gross_grams' => $carton['gross_grams'],
            ]);
            foreach ($carton['lines'] as $key => $pieces) {
                $this->floor->query(PackingCartonLine::class, $company)->create([
                    'organization_id' => $company->getKey(), 'packing_list_id' => $list->getKey(), 'carton_id' => $row->getKey(), 'variant_key' => $key, 'pieces' => $pieces,
                ]);
            }
        }
    }

    /** Carton numbers run on across the order's lists that are not cancelled. */
    private function nextCartonNo(Organization $company, Order $order, ?string $exceptList): int
    {
        $lists = $this->floor->query(PackingList::class, $company)->where('order_id', $order->getKey())->where('status', '!=', 'cancelled')
            ->when($exceptList !== null, fn ($query) => $query->whereKeyNot($exceptList))->pluck('id');

        return $lists->isEmpty() ? 1 : (int) $this->floor->query(PackingCarton::class, $company)->whereIn('packing_list_id', $lists)->max('carton_no') + 1;
    }

    private function locked(Organization $company, PackingList $list, int $baseVersion): PackingList
    {
        $list = $this->floor->query(PackingList::class, $company)->whereKey($list->getKey())->lockForUpdate()->firstOrFail();
        if ($list->version !== $baseVersion) {
            throw FactoryException::versionConflict(['version' => $list->version]);
        }

        return $list;
    }

    private function number(Organization $company, Organization $unit): string
    {
        $year = (int) $this->floor->today($company)->format('Y');
        $sequence = $this->floor->query(Sequence::class, $company)->where('kind', 'packing')->where('year', $year)->lockForUpdate()->first()
            ?? new Sequence(['organization_id' => $company->getKey(), 'kind' => 'packing', 'year' => $year, 'next' => 1]);
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->rules->get('factory_erp.packing_prefix', $this->contexts->forOrganization($unit)), $year, $number);
    }
}
