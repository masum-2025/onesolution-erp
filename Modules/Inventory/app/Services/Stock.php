<?php

namespace Modules\Inventory\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Inventory\Exceptions\InventoryException;
use Modules\Inventory\Models\Balance;
use Modules\Inventory\Models\Batch;
use Modules\Inventory\Models\BatchStock;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Models\Document;
use Modules\Inventory\Models\Item;
use Modules\Inventory\Models\Move;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;

/**
 * Inventory's public service for other modules (POS, later Factory): items
 * to sell, stock on hand, and stock going out (a sale) or coming back (a
 * return) for another module's record. Nothing is posted to the books here:
 * the calling module posts its own entry with the cost this returns.
 *
 * Idempotent: the same record (module, type, id) moves stock once; asking
 * again returns what was moved.
 */
class Stock
{
    public function __construct(private Inventories $inventories, private StockLedger $ledger) {}

    /**
     * Active items for selling: sku, barcode, name, unit, price, tax code, whether stock is kept.
     *
     * @param  list<string>|null  $ids
     * @return list<array<string, mixed>>
     */
    public function items(Organization $company, ?array $ids = null, ?string $search = null, int $limit = 500): array
    {
        $query = $this->inventories->query(Item::class, $company)->where('is_active', true)->orderBy('sku')->limit($limit);
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }
        $items = $query->get();
        if ($search !== null && trim($search) !== '') {
            $needle = mb_strtolower(trim($search));
            $items = $items->filter(fn (Item $item) => str_contains(mb_strtolower($item->sku), $needle) || $item->barcode === trim($search)
                || collect($item->texts('name'))->contains(fn ($text) => str_contains(mb_strtolower((string) $text), $needle)));
        }

        return $items->map(fn (Item $item) => [
            'id' => $item->getKey(), 'sku' => $item->sku, 'barcode' => $item->barcode, 'name' => $item->name, 'names' => $item->texts('name'),
            'unit_id' => $item->unit_id, 'kind' => $item->kind, 'track_batches' => $item->track_batches, 'sale_price_minor' => $item->sale_price_minor,
            'tax_code_id' => $item->tax_code_id, 'category_id' => $item->category_id, 'version' => $item->version,
        ])->values()->all();
    }

    /**
     * A warehouse of the company: its branch and whether it is in use; null when not the company's.
     *
     * @return array{id: string, unit_id: string, code: string, name: string, is_active: bool}|null
     */
    public function warehouse(Organization $company, string $id): ?array
    {
        $warehouse = $this->inventories->query(Warehouse::class, $company)->whereKey($id)->first();

        return $warehouse === null ? null : ['id' => $warehouse->getKey(), 'unit_id' => $warehouse->unit_id, 'code' => $warehouse->code, 'name' => $warehouse->name, 'is_active' => $warehouse->is_active];
    }

    /**
     * The company's warehouses in use (a factory issues materials from them).
     *
     * @return list<array{id: string, unit_id: string, code: string, name: string}>
     */
    public function warehouses(Organization $company): array
    {
        return $this->inventories->query(Warehouse::class, $company)->where('is_active', true)->orderBy('code')->get()
            ->map(fn (Warehouse $warehouse) => ['id' => $warehouse->getKey(), 'unit_id' => $warehouse->unit_id, 'code' => $warehouse->code, 'name' => $warehouse->name])->values()->all();
    }

    /**
     * Item categories in use: name in the reader's language (a counter groups its buttons by them).
     *
     * @return array<string, string>
     */
    public function categories(Organization $company): array
    {
        return $this->inventories->query(Category::class, $company)->where('is_active', true)->orderBy('code')->get()
            ->mapWithKeys(fn (Category $category) => [$category->getKey() => $category->name])->all();
    }

    /**
     * Units of measure: name and how many decimals a quantity may have.
     *
     * @return array<string, array{code: string, name: string, decimals: int}>
     */
    public function units(Organization $company): array
    {
        return $this->inventories->query(Unit::class, $company)->get()
            ->mapWithKeys(fn (Unit $unit) => [$unit->getKey() => ['code' => $unit->code, 'name' => $unit->name, 'decimals' => $unit->decimals]])->all();
    }

    /**
     * Quantity on hand per item in a warehouse.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int>
     */
    public function onHand(Organization $company, string $warehouseId, array $itemIds): array
    {
        return $this->inventories->query(Balance::class, $company)->where('warehouse_id', $warehouseId)->whereIn('item_id', $itemIds)
            ->pluck('quantity_milli', 'item_id')->map(fn ($quantity) => (int) $quantity)->all();
    }

    /**
     * The batches a warehouse holds (quantity above zero) of items, expiring
     * first, those without an expiry last (Pharmacy: FEFO that skips expired
     * batches, near-expiry lists). $warehouseId null: every warehouse in use.
     *
     * @param  list<string>|null  $itemIds  null: every item.
     * @return list<array{item_id: string, warehouse_id: string, batch_id: string, number: string, expires_on: string|null, quantity_milli: int}>
     */
    public function batchesOnHand(Organization $company, ?string $warehouseId, ?array $itemIds = null, ?string $expiringBy = null): array
    {
        if ($itemIds === []) {
            return [];
        }
        $warehouses = $warehouseId !== null ? [$warehouseId] : $this->inventories->query(Warehouse::class, $company)->where('is_active', true)->pluck('id')->all();
        $batches = $this->inventories->query(Batch::class, $company)
            ->when($itemIds !== null, fn ($query) => $query->whereIn('item_id', $itemIds))
            ->when($expiringBy !== null, fn ($query) => $query->whereNotNull('expires_on')->where('expires_on', '<=', $expiringBy))
            ->get(['id', 'item_id', 'number', 'expires_on', 'created_at'])->keyBy('id');
        if ($batches->isEmpty()) {
            return [];
        }

        return $this->inventories->query(BatchStock::class, $company)->whereIn('warehouse_id', $warehouses)->whereIn('batch_id', $batches->keys()->all())
            ->where('quantity_milli', '>', 0)->get(['batch_id', 'warehouse_id', 'quantity_milli'])
            ->map(function (BatchStock $row) use ($batches) {
                $batch = $batches[$row->batch_id];

                return ['item_id' => (string) $batch->item_id, 'warehouse_id' => (string) $row->warehouse_id, 'batch_id' => (string) $batch->getKey(), 'number' => (string) $batch->number,
                    'expires_on' => $batch->expires_on?->toDateString(), 'quantity_milli' => (int) $row->quantity_milli, 'created' => $batch->created_at?->getTimestamp() ?? 0];
            })
            ->sortBy(fn (array $row) => [$row['expires_on'] === null ? 1 : 0, $row['expires_on'] ?? '', $row['created']])
            ->map(fn (array $row) => array_diff_key($row, ['created' => true]))->values()->all();
    }

    /**
     * Quantity on hand per item across the company's warehouses in use (a
     * factory checking materials for an order). Items without stock are left out.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int>
     */
    public function onHandAll(Organization $company, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $warehouses = $this->inventories->query(Warehouse::class, $company)->where('is_active', true)->pluck('id');

        return $this->inventories->query(Balance::class, $company)->whereIn('warehouse_id', $warehouses)->whereIn('item_id', $itemIds)
            ->get(['item_id', 'quantity_milli'])->groupBy('item_id')
            ->map(fn ($rows) => (int) $rows->sum('quantity_milli'))->all();
    }

    /**
     * Stock leaves (quantities positive) or comes back (negative quantities) for another module's record.
     * Lines of non-stock items are passed over (cost 0). Returns the cost per line and in all.
     *
     * A line coming back may give the cost of one (what it left at), or its
     * exact value (value_minor: a factory returning part of what it took); $force
     * lets stock go below zero for something already done (an offline sale).
     *
     * @param  list<array{item_id: string, quantity_milli: int, batch_number?: string|null, unit_cost_minor?: int|null, value_minor?: int|null}>  $lines
     * @param  array{module: string, type: string, id: string, actor_id?: string|null}  $source
     * @return array{lines: list<int>, cost_minor: int, moved: bool}
     */
    public function take(Organization $company, string $warehouseId, array $lines, array $source, CarbonImmutable $on, bool $force = false): array
    {
        return $this->inventories->transaction($company, function () use ($company, $warehouseId, $lines, $source, $on, $force) {
            $done = $this->inventories->query(Move::class, $company)->where('source_module', $source['module'])->where('source_type', $source['type'])->where('source_id', $source['id'])->get();
            if ($done->isNotEmpty()) {
                $total = -(int) $done->sum('value_minor');

                return ['lines' => [], 'cost_minor' => $total, 'moved' => false];
            }
            $warehouse = $this->inventories->query(Warehouse::class, $company)->whereKey($warehouseId)->first() ?? throw InventoryException::notFound('warehouse');
            $items = $this->inventories->query(Item::class, $company)->whereIn('id', array_column($lines, 'item_id'))->get()->keyBy('id');
            $costs = [];
            foreach ($lines as $line) {
                $item = $items[$line['item_id']] ?? throw InventoryException::notFound('item');
                if (! $item->keepsStock()) {
                    $costs[] = 0;

                    continue;
                }
                $quantity = (int) $line['quantity_milli'];
                $kind = $quantity >= 0 ? 'sale' : 'return';
                // A return comes back at the cost given (what it left at), else today's.
                $cost = $quantity < 0 ? ($line['unit_cost_minor'] ?? $this->ledger->unitCost($company, $item, $warehouse)) : null;
                $moves = $this->ledger->move($company, $item, $warehouse, $kind, -$quantity, $cost,
                    ['source_module' => $source['module'], 'source_type' => $source['type'], 'source_id' => $source['id'], 'actor_id' => $source['actor_id'] ?? null],
                    $on, ['number' => $line['batch_number'] ?? null], $quantity < 0 ? ($line['value_minor'] ?? null) : null, $force);
                $costs[] = -array_sum(array_map(fn (Move $move) => $move->value_minor, $moves));
            }

            return ['lines' => $costs, 'cost_minor' => array_sum($costs), 'moved' => true];
        });
    }

    /**
     * Goods made by another module's record come into a warehouse at their
     * exact value (a factory's finished pieces at what they cost to make).
     * Once per record, like take(): asking again moves nothing.
     *
     * @param  array{module: string, type: string, id: string, actor_id?: string|null}  $source
     * @return array{value_minor: int, moved: bool}
     */
    public function produce(Organization $company, string $warehouseId, string $itemId, int $quantityMilli, int $valueMinor, array $source, CarbonImmutable $on): array
    {
        return $this->inventories->transaction($company, function () use ($company, $warehouseId, $itemId, $quantityMilli, $valueMinor, $source, $on) {
            $done = $this->inventories->query(Move::class, $company)->where('source_module', $source['module'])->where('source_type', $source['type'])->where('source_id', $source['id'])->get();
            if ($done->isNotEmpty()) {
                return ['value_minor' => (int) $done->sum('value_minor'), 'moved' => false];
            }
            $warehouse = $this->inventories->query(Warehouse::class, $company)->whereKey($warehouseId)->first() ?? throw InventoryException::notFound('warehouse');
            $item = $this->inventories->query(Item::class, $company)->whereKey($itemId)->first() ?? throw InventoryException::notFound('item');
            $this->ledger->move($company, $item, $warehouse, 'production', $quantityMilli, null,
                ['source_module' => $source['module'], 'source_type' => $source['type'], 'source_id' => $source['id'], 'actor_id' => $source['actor_id'] ?? null],
                $on, [], $valueMinor);

            return ['value_minor' => $valueMinor, 'moved' => true];
        });
    }

    /**
     * Goods bought come into a warehouse (Procurement: a delivery against a
     * purchase order): a goods receipt written and posted at the prices
     * given, against goods received not billed, as if made on the Receipts
     * screen. The op id makes it safe to ask again: the same receipt comes back.
     *
     * @param  list<array{item_id: string, quantity_milli: int, unit_cost_minor: int, batch_number?: string|null, expires_on?: string|null}>  $lines
     * @param  array{date: string, op_id: string, counterparty?: string|null, reference?: string|null}  $details
     * @return array{id: string, number: string, value_minor: int}
     */
    public function receiveGoods(Organization $company, string $warehouseId, array $lines, array $details, User $actor): array
    {
        $documents = app(Documents::class);

        return $this->inventories->transaction($company, function () use ($company, $warehouseId, $lines, $details, $actor, $documents) {
            $document = $documents->create($company, [
                'type' => 'receipt', 'warehouse_id' => $warehouseId, 'document_date' => $details['date'], 'op_id' => $details['op_id'],
                'counterparty' => isset($details['counterparty']) ? mb_substr($details['counterparty'], 0, 150) : null,
                'reference' => isset($details['reference']) ? mb_substr($details['reference'], 0, 80) : null, 'lines' => $lines,
            ], $actor);
            if ($document->status === Document::DRAFT) {
                $document = $documents->post($company, $document, $document->version, $actor);
            }

            return ['id' => $document->getKey(), 'number' => (string) $document->number, 'value_minor' => (int) $document->value_minor];
        });
    }

    /**
     * The supplier's draft bill (in Accounting) for a goods receipt made by
     * receiveGoods(), once; asking again for a billed receipt is refused.
     *
     * @return array{bill_id: string}
     */
    public function billGoods(Organization $company, string $documentId, string $partyId, ?string $issueDate, User $actor): array
    {
        $document = $this->inventories->query(Document::class, $company)->whereKey($documentId)->first() ?? throw InventoryException::notFound('document');
        $document = app(Documents::class)->bill($company, $document, $document->version, $partyId, $issueDate, $actor);

        return ['bill_id' => (string) $document->bill_id];
    }
}
