<?php

namespace Modules\ProductDev\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\Procurement\Services\Prices;
use Modules\ProductDev\Events\CostSheetApproved;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Models\CostComponent;
use Modules\ProductDev\Models\CostSheet;
use Modules\ProductDev\Models\CostSheetLine;

/**
 * Cost sheets: what one style costs and its price, revision by revision.
 * One sheet not yet approved per style at a time. A new one starts from the
 * style's bill of materials and standard minutes (FactoryErp), the last
 * purchase prices in its currency (Procurement, when on) and the unit's
 * rules (cost per minute, overhead, profit), or from the last revision.
 * Checked by someone else where rule product_dev.cost_approval says so (at
 * the sheet's unit); never changed once approved (a change is a new
 * revision; approving it supersedes the earlier one). Every step is audited.
 *
 * Amounts are for per_pieces pieces (12 when the style's consumption is per
 * dozen) in integer minor units, rounded half up per line:
 *   material = consumption x (1 + wastage) x unit price
 *   labour   = standard minutes x per_pieces x cost per minute
 *   percent  = rate x (materials + labour + fixed)
 *   overhead = overhead rate x everything above; profit = profit rate x total cost
 *   price    = total cost + profit; piece price = price / per_pieces
 */
class CostSheets
{
    public function __construct(
        private Workshop $workshop,
        private Numbers $numbers,
        private StyleCosting $styles,
        private Prices $prices,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @return Collection<int, CostSheet>
     */
    public function list(Organization $company, array $unitIds, ?string $status = null, ?string $styleId = null): Collection
    {
        return $this->workshop->query(CostSheet::class, $company)->whereIn('unit_id', $unitIds)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($styleId !== null, fn ($query) => $query->where('style_id', $styleId))
            ->orderByDesc('created_at')->limit(300)->get();
    }

    /** @return Collection<int, CostSheetLine> */
    public function lines(Organization $company, CostSheet $sheet): Collection
    {
        return $this->workshop->query(CostSheetLine::class, $company)->where('cost_sheet_id', $sheet->getKey())->orderBy('sort_order')->get();
    }

    /** The style's sheet in force: the last one approved. */
    public function approvedFor(Organization $company, string $styleId): ?CostSheet
    {
        return $this->workshop->query(CostSheet::class, $company)->where('style_id', $styleId)->where('status', 'approved')->orderByDesc('revision')->first();
    }

    /**
     * A new draft revision for the style at the unit: from the bill of
     * materials ("bom", and always for the first one) or from the last
     * revision ("last"); the same op id again returns it.
     *
     * @param  array<string, mixed>  $data  Validated by CostSheetRequest.
     */
    public function create(Organization $company, Organization $unit, string $styleId, array $data, User $actor): CostSheet
    {
        if (! empty($data['op_id']) && ($done = $this->workshop->query(CostSheet::class, $company)->where('op_id', $data['op_id'])->first()) !== null) {
            return $done;
        }
        $costing = $this->styles->costing($company, $styleId) ?? throw ProductDevException::notFound('style');

        return $this->workshop->transaction($company, function () use ($company, $unit, $styleId, $data, $actor, $costing) {
            $sheets = $this->workshop->query(CostSheet::class, $company)->where('style_id', $styleId)->orderByDesc('revision')->lockForUpdate()->get();
            if (($open = $sheets->first(fn (CostSheet $sheet) => in_array($sheet->status, CostSheet::OPEN, true))) !== null) {
                throw ProductDevException::openCostSheet($open->number, $open->revision);
            }
            $previous = ($data['from'] ?? 'last') === 'last' ? $sheets->first() : null;
            $currency = $data['currency_code'] ?? $previous?->currency_code ?? $this->cpmRule($unit)['currency_code'] ?? $this->workshop->currency($company);
            $last = $sheets->first();

            $sheet = new CostSheet;
            $sheet->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'style_id' => $styleId, 'status' => 'draft',
                'number' => $last?->number ?? $this->numbers->next($company, 'cost_sheet', $this->workshop->today($company)),
                'revision' => ($last?->revision ?? 0) + 1, 'currency_code' => $currency, 'per_pieces' => $costing['per'],
                'smv_milli' => $previous?->smv_milli ?? $costing['smv_milli'],
                'cost_per_minute_milli' => $previous !== null && $previous->currency_code === $currency ? $previous->cost_per_minute_milli : $this->cpmIn($unit, $currency),
                'overhead_bp' => $previous?->overhead_bp ?? (int) $this->workshop->rule('overhead_bp', $unit),
                'profit_bp' => $previous?->profit_bp ?? (int) $this->workshop->rule('profit_bp', $unit),
                'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ]);
            $lines = $previous !== null
                ? $this->lines($company, $previous)->map(fn (CostSheetLine $line) => $line->only(['component_id', 'kind', 'item_id', 'description', 'consumption_milli', 'wastage_bp', 'unit_price_minor', 'rate_bp', 'amount_minor']))->all()
                : $this->fromBom($company, $costing['bom'], $currency);
            $this->write($company, $sheet, $lines);
            $this->audit->record('product_dev.cost_sheet_created', $sheet, old: $previous === null ? [] : $this->values($previous), new: $this->values($sheet), actor: $actor, organizationId: $company->getKey());

            return $sheet;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Organization $company, CostSheet $sheet, int $baseVersion, array $data, User $actor): CostSheet
    {
        return $this->workshop->transaction($company, function () use ($company, $sheet, $baseVersion, $data, $actor) {
            $sheet = $this->workshop->locked($company, $sheet, $baseVersion, ['draft']);
            $old = $this->values($sheet);
            $sheet->fill(array_intersect_key($data, array_flip(['currency_code', 'smv_milli', 'cost_per_minute_milli', 'overhead_bp', 'profit_bp', 'note'])));
            $sheet->version++;
            $lines = $data['lines'] ?? $this->lines($company, $sheet)->map(fn (CostSheetLine $line) => $line->only(['component_id', 'kind', 'item_id', 'description', 'consumption_milli', 'wastage_bp', 'unit_price_minor', 'rate_bp', 'amount_minor']))->all();
            $this->write($company, $sheet, $lines);
            $this->audit->record('product_dev.cost_sheet_updated', $sheet, old: $old, new: $this->values($sheet), actor: $actor, organizationId: $company->getKey());

            return $sheet;
        });
    }

    /** Sent for checking, or approved at once where the unit's rule needs no approval. */
    public function submit(Organization $company, CostSheet $sheet, int $baseVersion, User $actor): CostSheet
    {
        $approved = false;
        $sheet = $this->workshop->transaction($company, function () use ($company, $sheet, $baseVersion, $actor, &$approved) {
            $sheet = $this->workshop->locked($company, $sheet, $baseVersion, ['draft']);
            if ($sheet->price_minor === 0) {
                throw ProductDevException::emptySheet();
            }
            if ($this->needsApproval($sheet)) {
                return $this->moved($company, $sheet, 'submitted', ['return_reason' => null], $actor);
            }
            $approved = true;

            return $this->approveNow($company, $sheet, $actor);
        });
        if ($approved) {
            CostSheetApproved::dispatch($company->getKey(), $sheet->getKey(), $sheet->style_id);
        }

        return $sheet;
    }

    /** Checked by someone other than who wrote it; the style's earlier approved one is superseded. */
    public function approve(Organization $company, CostSheet $sheet, int $baseVersion, User $actor): CostSheet
    {
        $sheet = $this->workshop->transaction($company, function () use ($company, $sheet, $baseVersion, $actor) {
            $sheet = $this->notOwn($this->workshop->locked($company, $sheet, $baseVersion, ['submitted']), $actor);

            return $this->approveNow($company, $sheet, $actor);
        });
        CostSheetApproved::dispatch($company->getKey(), $sheet->getKey(), $sheet->style_id);

        return $sheet;
    }

    /** Sent back to who wrote it with the reason; a draft again. */
    public function giveBack(Organization $company, CostSheet $sheet, int $baseVersion, string $reason, User $actor): CostSheet
    {
        return $this->workshop->transaction($company, function () use ($company, $sheet, $baseVersion, $reason, $actor) {
            $sheet = $this->notOwn($this->workshop->locked($company, $sheet, $baseVersion, ['submitted']), $actor);

            return $this->moved($company, $sheet, 'draft', ['return_reason' => $reason], $actor, 'returned', $reason);
        });
    }

    public function needsApproval(CostSheet $sheet): bool
    {
        return $this->workshop->rule('cost_approval', $this->workshop->unit($sheet->unit_id)) === true;
    }

    /**
     * The cost per minute the unit's rule gives, as {currency_code, milli_minor}; empty when not set.
     *
     * @return array{currency_code?: string, milli_minor?: int}
     */
    public function cpmRule(Organization $unit): array
    {
        return (array) ($this->workshop->rule('cost_per_minute', $unit) ?? []);
    }

    /**
     * The amounts of the lines and the sheet's totals (nothing saved).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{lines: list<array<string, mixed>>, material_minor: int, labour_minor: int, other_minor: int, overhead_minor: int, total_cost_minor: int, profit_minor: int, price_minor: int, piece_price_minor: int}
     */
    public static function compute(int $per, int $smvMilli, int $cpmMilli, int $overheadBp, int $profitBp, array $lines): array
    {
        $material = $fixed = $percentRates = 0;
        foreach ($lines as $index => $line) {
            if ($line['kind'] === 'material') {
                $quantity = self::divide((int) $line['consumption_milli'] * (10000 + (int) $line['wastage_bp']), 10000);
                $lines[$index]['amount_minor'] = self::divide($quantity * (int) $line['unit_price_minor'], 1000);
                $material += $lines[$index]['amount_minor'];
            } elseif ($line['kind'] === 'fixed') {
                $fixed += (int) $line['amount_minor'];
            }
        }
        $labour = self::divide($smvMilli * $per * $cpmMilli, 1000000);
        $base = $material + $labour + $fixed;
        $percent = 0;
        foreach ($lines as $index => $line) {
            if ($line['kind'] === 'percent') {
                $lines[$index]['amount_minor'] = self::divide($base * (int) $line['rate_bp'], 10000);
                $percent += $lines[$index]['amount_minor'];
            }
        }
        $subtotal = $base + $percent;
        $overhead = self::divide($subtotal * $overheadBp, 10000);
        $total = $subtotal + $overhead;
        $profit = self::divide($total * $profitBp, 10000);

        return [
            'lines' => array_values($lines), 'material_minor' => $material, 'labour_minor' => $labour, 'other_minor' => $fixed + $percent,
            'overhead_minor' => $overhead, 'total_cost_minor' => $total, 'profit_minor' => $profit, 'price_minor' => $total + $profit,
            'piece_price_minor' => self::divide($total + $profit, max(1, $per)),
        ];
    }

    /** Half up, for amounts that are never negative. */
    public static function divide(int $top, int $bottom): int
    {
        return intdiv($top + intdiv($bottom, 2), $bottom);
    }

    /** The cost per minute (thousandths of a minor unit) the unit's rule gives in this currency; 0 otherwise. */
    private function cpmIn(Organization $unit, string $currency): int
    {
        $rule = $this->cpmRule($unit);

        return ($rule['currency_code'] ?? null) === $currency ? (int) ($rule['milli_minor'] ?? 0) : 0;
    }

    /**
     * Material lines from the bill of materials, under the first material
     * component, priced at the last purchase price in the currency.
     *
     * @param  list<array{item_id: string, consumption_milli: int, wastage_bp: int}>  $bom
     * @return list<array<string, mixed>>
     */
    private function fromBom(Organization $company, array $bom, string $currency): array
    {
        $component = $this->workshop->query(CostComponent::class, $company)->where('kind', 'material')->where('is_active', true)->orderBy('sort_order')->first();
        $prices = $this->prices->last($company, array_column($bom, 'item_id'), $currency);

        return array_map(fn (array $line) => [
            'component_id' => $component?->getKey(), 'kind' => 'material', 'item_id' => $line['item_id'], 'description' => null,
            'consumption_milli' => $line['consumption_milli'], 'wastage_bp' => $line['wastage_bp'],
            'unit_price_minor' => $prices[$line['item_id']]['unit_price_minor'] ?? 0, 'rate_bp' => 0, 'amount_minor' => 0,
        ], $bom);
    }

    /**
     * The lines replaced and the totals worked out; the sheet saved.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function write(Organization $company, CostSheet $sheet, array $lines): void
    {
        $lines = $this->checked($company, $lines);
        $totals = self::compute($sheet->per_pieces, $sheet->smv_milli, $sheet->cost_per_minute_milli, $sheet->overhead_bp, $sheet->profit_bp, $lines);
        $sheet->forceFill(array_diff_key($totals, ['lines' => true]))->save();
        $this->workshop->query(CostSheetLine::class, $company)->where('cost_sheet_id', $sheet->getKey())->delete();
        foreach ($totals['lines'] as $order => $line) {
            (new CostSheetLine([
                'organization_id' => $company->getKey(), 'cost_sheet_id' => $sheet->getKey(), 'component_id' => $line['component_id'] ?? null,
                'kind' => $line['kind'], 'item_id' => $line['kind'] === 'material' ? ($line['item_id'] ?? null) : null, 'description' => $line['description'] ?? null,
                'consumption_milli' => $line['kind'] === 'material' ? (int) $line['consumption_milli'] : 0,
                'wastage_bp' => $line['kind'] === 'material' ? (int) $line['wastage_bp'] : 0,
                'unit_price_minor' => $line['kind'] === 'material' ? (int) $line['unit_price_minor'] : 0,
                'rate_bp' => $line['kind'] === 'percent' ? (int) $line['rate_bp'] : 0,
                'amount_minor' => (int) $line['amount_minor'], 'sort_order' => $order,
            ]))->save();
        }
    }

    /**
     * Each line's component (when named) is the company's and of the line's
     * kind; the inputs its kind needs are there.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function checked(Organization $company, array $lines): array
    {
        $ids = array_values(array_unique(array_filter(array_column($lines, 'component_id'))));
        $components = $this->workshop->query(CostComponent::class, $company)->whereKey($ids)->get()->keyBy('id');
        $errors = [];
        foreach (array_values($lines) as $index => $line) {
            $id = $line['component_id'] ?? null;
            if ($id !== null && (($components[$id] ?? null)?->kind !== $line['kind'])) {
                $errors["lines.{$index}.component_id"] = __('product_dev::product_dev.validation.component');
            }
            $needs = ['material' => ['consumption_milli', 'unit_price_minor'], 'fixed' => ['amount_minor'], 'percent' => ['rate_bp']][$line['kind']] ?? [];
            foreach ($needs as $field) {
                if (! isset($line[$field])) {
                    $errors["lines.{$index}.{$field}"] = __('validation.required', ['attribute' => str_replace('_', ' ', $field)]);
                }
            }
            $lines[$index] = [
                'wastage_bp' => 0, 'consumption_milli' => 0, 'unit_price_minor' => 0, 'rate_bp' => 0, 'amount_minor' => 0, 'item_id' => null, 'description' => null,
                ...array_filter($line, fn ($value) => $value !== null),
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return array_values($lines);
    }

    private function approveNow(Organization $company, CostSheet $sheet, User $actor): CostSheet
    {
        $this->workshop->query(CostSheet::class, $company)->where('style_id', $sheet->style_id)->where('status', 'approved')->lockForUpdate()->get()
            ->each(fn (CostSheet $earlier) => $earlier->forceFill(['status' => 'superseded', 'version' => $earlier->version + 1])->save());

        return $this->moved($company, $sheet, 'approved', ['approved_by' => $actor->getKey(), 'approved_at' => now(), 'return_reason' => null], $actor);
    }

    private function notOwn(CostSheet $sheet, User $actor): CostSheet
    {
        if ($sheet->created_by === $actor->getKey()) {
            throw ProductDevException::ownRecord();
        }

        return $sheet;
    }

    /** @param  array<string, mixed>  $extra */
    private function moved(Organization $company, CostSheet $sheet, string $status, array $extra, User $actor, ?string $action = null, ?string $reason = null): CostSheet
    {
        $sheet->forceFill(['status' => $status, ...$extra, 'version' => $sheet->version + 1])->save();
        $this->audit->record('product_dev.cost_sheet_'.($action ?? $status), $sheet, new: $this->values($sheet), reason: $reason, actor: $actor, organizationId: $company->getKey());

        return $sheet;
    }

    /** @return array<string, mixed> */
    private function values(CostSheet $sheet): array
    {
        return $sheet->only(['number', 'revision', 'status', 'currency_code', 'per_pieces', 'smv_milli', 'cost_per_minute_milli', 'overhead_bp', 'profit_bp',
            'material_minor', 'labour_minor', 'other_minor', 'total_cost_minor', 'price_minor', 'piece_price_minor']);
    }
}
