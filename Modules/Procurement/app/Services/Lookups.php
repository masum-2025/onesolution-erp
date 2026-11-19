<?php

namespace Modules\Procurement\Services;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Bills;
use Modules\Inventory\Services\Stock;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Models\SupplierProfile;

/**
 * What procurement reads from other modules, only through their public
 * services: items, units and warehouses (Inventory's Stock), vendors
 * (Accounting's Bills). Nothing here touches their tables.
 */
class Lookups
{
    public function __construct(private Procurements $procurements, private Stock $stock, private Bills $bills) {}

    /**
     * Lines checked against the items: the company's, in use, and quantities
     * with no more decimals than the item's unit allows.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, array<string, mixed>> The items, by id.
     */
    public function checkItems(Organization $company, array $lines, string $field = 'lines'): array
    {
        $ids = array_values(array_unique(array_column($lines, 'item_id')));
        $items = collect($this->stock->items($company, $ids, null, max(1, count($ids))))->keyBy('id')->all();
        $units = $this->stock->units($company);
        $errors = [];
        foreach ($lines as $index => $line) {
            $item = $items[$line['item_id']] ?? null;
            if ($item === null) {
                $errors["{$field}.{$index}.item_id"] = __('procurement::procurement.validation.item');

                continue;
            }
            $decimals = (int) ($units[$item['unit_id']]['decimals'] ?? 0);
            if (((int) $line['quantity_milli']) % (10 ** (3 - min(3, $decimals))) !== 0) {
                $errors["{$field}.{$index}.quantity_milli"] = __('procurement::procurement.validation.decimals', ['decimals' => $decimals]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $items;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>> Items by id (in use or not: names for old records).
     */
    public function items(Organization $company, array $ids): array
    {
        $ids = array_values(array_unique($ids));

        return $ids === [] ? [] : collect($this->stock->items($company, $ids, null, count($ids)))->keyBy('id')->all();
    }

    /** @return array{id: string, unit_id: string, code: string, name: string, is_active: bool} */
    public function warehouse(Organization $company, string $id): array
    {
        return $this->stock->warehouse($company, $id) ?? throw ProcurementException::notFound('warehouse');
    }

    /**
     * A vendor of the company, in use; and, where the unit's rule says so,
     * on the approved supplier list.
     *
     * @return array<string, mixed>
     */
    public function supplier(Organization $company, Organization $unit, string $partyId, bool $checkApproved = false): array
    {
        $vendor = $this->bills->vendors($company, [$partyId])[0] ?? throw ProcurementException::notFound('supplier');
        if (! $vendor['is_active']) {
            throw ProcurementException::supplierInactive($vendor['name']);
        }
        if ($checkApproved && $this->procurements->rule('approved_suppliers_only', $unit) === true
            && ! $this->procurements->query(SupplierProfile::class, $company)->where('party_id', $partyId)->where('approved', true)->exists()) {
            throw ProcurementException::supplierNotApproved($vendor['name']);
        }

        return $vendor;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>> Vendors by id.
     */
    public function vendors(Organization $company, array $ids): array
    {
        $ids = array_values(array_unique($ids));

        return $ids === [] ? [] : collect($this->bills->vendors($company, $ids))->keyBy('id')->all();
    }
}
