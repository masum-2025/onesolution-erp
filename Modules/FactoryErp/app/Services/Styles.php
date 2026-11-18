<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\BomLine;
use Modules\FactoryErp\Models\Operation;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;
use Modules\Inventory\Services\Stock;

/**
 * A buyer's styles (products) and what each is made of. The buyer is a CRM
 * organization contact tagged "buyer". A style takes the attributes of an
 * attribute set (Size, Colour; Wood, Finish; none) and keeps its own
 * values for each, in order; a value still used by an order cannot be taken
 * out, and the set changes only while no order has pieces. Consumption is
 * written per piece or per dozen, fixed for the style when it is made (rule
 * factory_erp.consumption_basis). The bill of materials is replaced as a
 * whole, every line an active Inventory item, for every piece or the
 * variants its pattern matches.
 */
class Styles
{
    public const BUYER_TAG = 'buyer';

    /** What the audit log keeps of a style. */
    private const AUDITED = ['buyer_id', 'code', 'name', 'product_type', 'attribute_set_id', 'stage_template_id', 'variant_values', 'is_active'];

    public function __construct(
        private Floor $floor,
        private ProductSetup $setup,
        private Fields $fields,
        private Organizations $buyers,
        private Stock $stock,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return Collection<int, BomLine> */
    public function bom(Organization $company, Style $style): Collection
    {
        return $this->floor->query(BomLine::class, $company)->where('style_id', $style->getKey())->orderBy('sort_order')->orderBy('created_at')->get();
    }

    /** @return Collection<int, Operation> */
    public function operations(Organization $company, Style $style): Collection
    {
        return $this->floor->query(Operation::class, $company)->where('style_id', $style->getKey())->orderBy('sort_order')->orderBy('created_at')->get();
    }

    /**
     * Standard minutes of one piece of each style (thousandths): the sum of its operations.
     *
     * @param  list<string>  $styleIds
     * @return array<string, int>
     */
    public function smv(Organization $company, array $styleIds): array
    {
        return $this->floor->query(Operation::class, $company)->whereIn('style_id', $styleIds)->get(['style_id', 'smv_milli'])
            ->groupBy('style_id')->map(fn ($operations) => (int) $operations->sum('smv_milli'))->all();
    }

    /**
     * Whether new lines change what an operator is paid: a rate set or changed for an operation (by name).
     *
     * @param  list<array{name: string, piece_rate_minor?: int|null}>  $lines
     */
    public function ratesChange(Organization $company, Style $style, array $lines): bool
    {
        $now = $this->operations($company, $style)->mapWithKeys(fn (Operation $operation) => [mb_strtolower($operation->name) => $operation->piece_rate_minor])->all();
        foreach ($lines as $line) {
            $rate = isset($line['piece_rate_minor']) ? (int) $line['piece_rate_minor'] : null;
            if ($rate !== ($now[mb_strtolower(trim($line['name']))] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replace a style's operation bulletin.
     *
     * @param  list<array{name: string, machine?: ?string, smv_milli: int, piece_rate_minor?: int|null}>  $lines
     */
    public function saveOperations(Organization $company, Style $style, int $baseVersion, array $lines, User $actor): Style
    {
        $names = array_map(fn (array $line) => mb_strtolower(trim($line['name'])), $lines);
        if (count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['lines' => __('factory_erp::factory.validation.operation_twice')]);
        }

        return $this->floor->transaction($company, function () use ($company, $style, $baseVersion, $lines, $actor) {
            $style = $this->floor->query(Style::class, $company)->whereKey($style->getKey())->lockForUpdate()->firstOrFail();
            if ($style->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $style->version]);
            }
            $old = $this->operations($company, $style)->map(fn (Operation $operation) => $operation->only(['name', 'smv_milli', 'piece_rate_minor']))->values()->all();
            $this->floor->query(Operation::class, $company)->where('style_id', $style->getKey())->delete();
            foreach (array_values($lines) as $order => $line) {
                $this->floor->query(Operation::class, $company)->create([
                    'organization_id' => $company->getKey(), 'style_id' => $style->getKey(), 'name' => trim($line['name']), 'machine' => $line['machine'] ?? null,
                    'smv_milli' => (int) $line['smv_milli'], 'piece_rate_minor' => isset($line['piece_rate_minor']) ? (int) $line['piece_rate_minor'] : null, 'sort_order' => $order,
                ]);
            }
            $style->version++;
            $style->save();
            // Piece rates are pay: the old and new ones are kept in the audit log.
            $this->audit->record('factory_erp.operations_saved', $style, old: ['operations' => $old],
                new: ['operations' => array_map(fn (array $line) => ['name' => trim($line['name']), 'smv_milli' => (int) $line['smv_milli'], 'piece_rate_minor' => $line['piece_rate_minor'] ?? null], array_values($lines))],
                actor: $actor, organizationId: $company->getKey());

            return $style;
        });
    }

    /**
     * Make (style null) or change a style.
     *
     * @param  array<string, mixed>  $data  Validated by StyleRequest.
     */
    public function save(Organization $company, ?Style $style, array $data, User $actor): Style
    {
        if (isset($data['buyer_id']) && ! $this->buyers->has($company, $data['buyer_id'], self::BUYER_TAG)) {
            throw FactoryException::notABuyer();
        }
        if (($data['stage_template_id'] ?? null) !== null) {
            $this->setup->assertActiveTemplate($company, $data['stage_template_id']);
        }
        // The attributes (in the set's order) with this style's values; kept on the style.
        $setChanged = $style === null || (array_key_exists('attribute_set_id', $data) && $data['attribute_set_id'] !== $style->attribute_set_id);
        if ($setChanged || isset($data['variant_values'])) {
            $setId = array_key_exists('attribute_set_id', $data) ? $data['attribute_set_id'] : $style?->attribute_set_id;
            $codes = $setChanged
                ? ($setId === null ? [] : $this->setup->activeAttributes($company, $setId)->pluck('code')->all())
                : array_column(VariantKey::axes($style), 'code');
            $data['variant_values'] = self::axes($codes, (array) ($data['variant_values'] ?? []));
        }
        // Finished pieces go into the store as an Inventory item that keeps stock.
        if (($data['finished_item_id'] ?? null) !== null) {
            $item = $this->stock->items($company, [$data['finished_item_id']])[0] ?? null;
            if ($item === null || $item['kind'] !== 'stock') {
                throw FactoryException::notAnItem('finished_item_id');
            }
        }
        $extra = array_key_exists('extra', $data)
            ? $this->fields->apply($company, 'style', (array) $data['extra'], $style?->extra ?? [], $style === null)
            : ($style === null ? $this->fields->apply($company, 'style', [], [], true) : null);

        return $this->floor->transaction($company, function () use ($company, $style, $data, $extra, $setChanged, $actor) {
            if ($style !== null) {
                $style = $this->floor->query(Style::class, $company)->whereKey($style->getKey())->lockForUpdate()->firstOrFail();
                if ($style->version !== (int) $data['base_version']) {
                    throw FactoryException::versionConflict(['version' => $style->version]);
                }
                if (isset($data['variant_values'])) {
                    $this->assertKeepsUsedValues($company, $style, $data['variant_values'], $setChanged);
                }
                $old = $style->only(self::AUDITED);
                $style->fill(array_intersect_key($data, array_flip(['buyer_id', 'code', 'name', 'product_type', 'attribute_set_id', 'stage_template_id', 'variant_values', 'finished_item_id', 'note', 'is_active'])));
                $style->version++;
            } else {
                $old = null;
                $style = new Style([
                    'organization_id' => $company->getKey(), 'buyer_id' => $data['buyer_id'], 'code' => $data['code'], 'name' => $data['name'],
                    'product_type' => $data['product_type'] ?? null, 'attribute_set_id' => $data['attribute_set_id'] ?? null,
                    'stage_template_id' => $data['stage_template_id'] ?? null, 'variant_values' => $data['variant_values'], 'note' => $data['note'] ?? null,
                    'finished_item_id' => $data['finished_item_id'] ?? null,
                    'consumption_basis' => (string) $this->rules->get('factory_erp.consumption_basis', $this->contexts->forOrganization($company)),
                ]);
            }
            if ($extra !== null) {
                $style->extra = $extra ?: null;
            }
            if ($this->floor->query(Style::class, $company)->where('code', $style->code)->when($style->exists, fn ($query) => $query->whereKeyNot($style->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('factory_erp::factory.validation.code_taken')]);
            }
            $style->save();
            $this->audit->record($old === null ? 'factory_erp.style_created' : 'factory_erp.style_updated', $style, old: $old ?? [],
                new: $style->only([...self::AUDITED, 'finished_item_id']), actor: $actor, organizationId: $company->getKey());

            return $style;
        });
    }

    /**
     * Replace a style's bill of materials.
     *
     * @param  list<array{item_id: string, consumption_milli: int, wastage_bp?: int|null, variant?: array<string, string>|null, note?: ?string}>  $lines
     */
    public function saveBom(Organization $company, Style $style, int $baseVersion, array $lines, User $actor): Style
    {
        $items = collect($this->stock->items($company, array_values(array_unique(array_column($lines, 'item_id')))))->keyBy('id');
        $wastage = (int) $this->rules->get('factory_erp.default_wastage_bp', $this->contexts->forOrganization($company));
        foreach ($lines as $index => $line) {
            if (! $items->has($line['item_id'])) {
                throw FactoryException::notAnItem();
            }
            $lines[$index]['variant_key'] = VariantKey::pattern($style, array_filter((array) ($line['variant'] ?? []), fn ($value) => $value !== null && $value !== ''));
        }

        return $this->floor->transaction($company, function () use ($company, $style, $baseVersion, $lines, $wastage, $actor) {
            $style = $this->floor->query(Style::class, $company)->whereKey($style->getKey())->lockForUpdate()->firstOrFail();
            if ($style->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $style->version]);
            }
            $this->floor->query(BomLine::class, $company)->where('style_id', $style->getKey())->delete();
            foreach (array_values($lines) as $order => $line) {
                $this->floor->query(BomLine::class, $company)->create([
                    'organization_id' => $company->getKey(), 'style_id' => $style->getKey(), 'item_id' => $line['item_id'],
                    'consumption_milli' => (int) $line['consumption_milli'], 'wastage_bp' => (int) ($line['wastage_bp'] ?? $wastage),
                    'variant_key' => $line['variant_key'], 'note' => $line['note'] ?? null, 'sort_order' => $order,
                ]);
            }
            $style->version++;
            $style->save();
            $this->audit->record('factory_erp.bom_saved', $style, new: ['lines' => count($lines)], actor: $actor, organizationId: $company->getKey());

            return $style;
        });
    }

    /**
     * The style's attributes in the set's order, each with its values (trimmed, unique, at least one).
     *
     * @param  list<string>  $codes
     * @param  array<string, mixed>  $values  {"size": ["S", "M"], ...}
     * @return list<array{code: string, values: list<string>}>
     */
    private static function axes(array $codes, array $values): array
    {
        foreach (array_keys($values) as $code) {
            if (! in_array($code, $codes, true)) {
                throw ValidationException::withMessages(["variant_values.{$code}" => __('factory_erp::factory.validation.not_an_attribute')]);
            }
        }
        $axes = [];
        foreach ($codes as $code) {
            $list = ProductSetup::clean((array) ($values[$code] ?? []));
            if ($list === []) {
                throw ValidationException::withMessages(["variant_values.{$code}" => __('factory_erp::factory.validation.list_empty')]);
            }
            $axes[] = ['code' => $code, 'values' => $list];
        }

        return $axes;
    }

    /**
     * A value an order has pieces in, or a BOM line is for, stays; the attribute set changes only while none is used.
     *
     * @param  list<array{code: string, values: list<string>}>  $axes
     */
    private function assertKeepsUsedValues(Organization $company, Style $style, array $axes, bool $setChanged): void
    {
        $used = $this->floor->query(OrderLine::class, $company)->whereIn('order_id', $this->floor->query(Order::class, $company)->where('style_id', $style->getKey())->select('id'))
            ->where('quantity', '>', 0)->distinct()->pluck('variant_key')
            ->merge($this->floor->query(BomLine::class, $company)->where('style_id', $style->getKey())->whereNotNull('variant_key')->distinct()->pluck('variant_key'));
        if ($used->isEmpty()) {
            return;
        }
        if ($setChanged) {
            throw FactoryException::inUse('attribute_set');
        }
        foreach ($used as $key) {
            foreach (VariantKey::values((string) $key) as $index => $value) {
                if ($value !== '' && ! in_array($value, $axes[$index]['values'] ?? [], true)) {
                    throw FactoryException::valueInUse($value);
                }
            }
        }
    }
}
