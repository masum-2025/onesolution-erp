<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Cutting;
use Modules\FactoryErp\Models\Marker;
use Modules\FactoryErp\Models\MarkerRatio;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * Markers (cutting layouts) of an order: pieces of each ordered variant per
 * ply, the length and width in the material item's own unit (the item must
 * be in the style's bill of materials), how well it uses the material. Once
 * a lay used a marker only its note changes; a marker no longer wanted is
 * retired (lays already cut keep it).
 */
class Markers
{
    public function __construct(private Floor $floor, private Styles $styles, private AuditLogger $audit) {}

    /** @return Collection<int, Marker> */
    public function of(Organization $company, Order $order): Collection
    {
        return $this->floor->query(Marker::class, $company)->where('order_id', $order->getKey())->orderBy('created_at')->get();
    }

    /**
     * @param  list<string>  $markerIds
     * @return Collection<string, Collection<int, MarkerRatio>>
     */
    public function ratios(Organization $company, array $markerIds): Collection
    {
        return $this->floor->query(MarkerRatio::class, $company)->whereIn('marker_id', $markerIds)->get()->groupBy('marker_id');
    }

    /** @return array<string, int> Pieces of each variant one ply gives. */
    public function ratioMap(Organization $company, Marker $marker): array
    {
        return ($this->ratios($company, [$marker->getKey()])[$marker->getKey()] ?? collect())
            ->mapWithKeys(fn (MarkerRatio $ratio) => [$ratio->variant_key => $ratio->ratio])->all();
    }

    public function used(Organization $company, Marker $marker): bool
    {
        return $this->floor->query(Cutting::class, $company)->where('marker_id', $marker->getKey())->whereNull('voided_at')->exists();
    }

    /**
     * @param  array<string, mixed>  $data  Validated by MarkerRequest.
     */
    public function create(Organization $company, Order $order, array $data, User $actor): Marker
    {
        $this->open($order);
        $ratios = $this->ratioCells($company, $order, $data['ratios']);
        $this->checkItem($company, $order, $data['item_id'] ?? null);

        return $this->floor->transaction($company, function () use ($company, $order, $data, $ratios, $actor) {
            $count = $this->floor->query(Marker::class, $company)->where('order_id', $order->getKey())->lockForUpdate()->pluck('id')->count();
            $code = trim((string) ($data['code'] ?? '')) ?: 'M'.($count + 1);
            if ($this->floor->query(Marker::class, $company)->where('order_id', $order->getKey())->where('code', $code)->exists()) {
                throw FactoryException::markerCodeTaken();
            }
            $marker = $this->floor->query(Marker::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $order->unit_id, 'order_id' => $order->getKey(), 'code' => $code,
                'item_id' => $data['item_id'] ?? null, 'length_milli' => (int) $data['length_milli'], 'width_milli' => $data['width_milli'] ?? null,
                'efficiency_bp' => $data['efficiency_bp'] ?? null, 'pieces_per_ply' => array_sum($ratios), 'note' => $data['note'] ?? null,
                'created_by' => $actor->getKey(),
            ]);
            $this->writeRatios($company, $marker, $ratios);
            $this->audit->record('factory_erp.marker_created', $marker, new: ['order' => $order->number, 'code' => $code, 'ratios' => $ratios, 'length_milli' => $marker->length_milli],
                actor: $actor, organizationId: $company->getKey());

            return $marker;
        });
    }

    /**
     * @param  array<string, mixed>  $data  Validated by MarkerRequest (with base_version).
     */
    public function update(Organization $company, Order $order, Marker $marker, array $data, User $actor): Marker
    {
        $this->open($order);
        $ratios = isset($data['ratios']) ? $this->ratioCells($company, $order, $data['ratios']) : null;
        if (array_key_exists('item_id', $data)) {
            $this->checkItem($company, $order, $data['item_id']);
        }

        return $this->floor->transaction($company, function () use ($company, $marker, $data, $ratios, $actor) {
            $marker = $this->floor->query(Marker::class, $company)->whereKey($marker->getKey())->lockForUpdate()->firstOrFail();
            if ($marker->version !== (int) $data['base_version']) {
                throw FactoryException::versionConflict(['version' => $marker->version]);
            }
            $shape = array_intersect(array_keys($data), ['code', 'item_id', 'length_milli', 'width_milli', 'efficiency_bp', 'ratios']);
            if ($shape !== [] && $this->used($company, $marker)) {
                throw FactoryException::inUse('marker');
            }
            if (isset($data['code']) && trim($data['code']) !== $marker->code
                && $this->floor->query(Marker::class, $company)->where('order_id', $marker->order_id)->where('code', trim($data['code']))->exists()) {
                throw FactoryException::markerCodeTaken();
            }
            $old = $marker->only(['code', 'item_id', 'length_milli', 'width_milli', 'efficiency_bp', 'note']);
            foreach (['code', 'item_id', 'length_milli', 'width_milli', 'efficiency_bp', 'note'] as $field) {
                if (array_key_exists($field, $data)) {
                    $marker->{$field} = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }
            if ($ratios !== null) {
                $this->floor->query(MarkerRatio::class, $company)->where('marker_id', $marker->getKey())->delete();
                $this->writeRatios($company, $marker, $ratios);
                $marker->pieces_per_ply = array_sum($ratios);
            }
            $marker->version++;
            $marker->save();
            $this->audit->record('factory_erp.marker_updated', $marker, old: $old,
                new: [...$marker->only(array_keys($old)), ...($ratios === null ? [] : ['ratios' => $ratios])], actor: $actor, organizationId: $company->getKey());

            return $marker;
        });
    }

    public function retire(Organization $company, Marker $marker, int $baseVersion, User $actor): Marker
    {
        return $this->floor->transaction($company, function () use ($company, $marker, $baseVersion, $actor) {
            $marker = $this->floor->query(Marker::class, $company)->whereKey($marker->getKey())->lockForUpdate()->firstOrFail();
            if ($marker->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $marker->version]);
            }
            if ($marker->status !== 'active') {
                throw FactoryException::wrongStatus();
            }
            $marker->forceFill(['status' => 'retired', 'version' => $marker->version + 1])->save();
            $this->audit->record('factory_erp.marker_retired', $marker, old: ['status' => 'active'], new: ['status' => 'retired'],
                actor: $actor, organizationId: $company->getKey());

            return $marker;
        });
    }

    private function open(Order $order): void
    {
        if (! in_array($order->status, ['confirmed', 'in_production'], true)) {
            throw FactoryException::wrongStatus();
        }
    }

    /**
     * Ratios by variant key: only variants the order has pieces of.
     *
     * @param  list<array{variant?: array<string, string>, ratio: int}>  $lines
     * @return array<string, int>
     */
    private function ratioCells(Organization $company, Order $order, array $lines): array
    {
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->firstOrFail();
        $ordered = $this->floor->query(OrderLine::class, $company)->where('order_id', $order->getKey())->where('quantity', '>', 0)->pluck('variant_key')->all();
        $cells = [];
        foreach ($lines as $line) {
            $key = VariantKey::of($style, $line['variant'] ?? []);
            if (! in_array($key, $ordered, true)) {
                throw FactoryException::notInOrder($key);
            }
            $cells[$key] = ($cells[$key] ?? 0) + (int) $line['ratio'];
        }
        $cells = array_filter($cells);
        if ($cells === []) {
            throw FactoryException::noPieces();
        }

        return $cells;
    }

    /** The marker's material must be in the style's bill of materials. */
    private function checkItem(Organization $company, Order $order, ?string $itemId): void
    {
        if ($itemId === null) {
            return;
        }
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->firstOrFail();
        if (! $this->styles->bom($company, $style)->contains('item_id', $itemId)) {
            throw FactoryException::notInBom('item_id');
        }
    }

    /** @param  array<string, int>  $ratios */
    private function writeRatios(Organization $company, Marker $marker, array $ratios): void
    {
        foreach ($ratios as $key => $ratio) {
            $this->floor->query(MarkerRatio::class, $company)->create([
                'organization_id' => $company->getKey(), 'marker_id' => $marker->getKey(), 'variant_key' => (string) $key, 'ratio' => $ratio,
            ]);
        }
    }
}
