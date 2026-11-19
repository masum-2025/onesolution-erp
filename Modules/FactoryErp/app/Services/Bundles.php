<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Events\BundlesCreated;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Bundle;
use Modules\FactoryErp\Models\Cutting;
use Modules\FactoryErp\Models\CuttingLine;
use Modules\FactoryErp\Models\LayRoll;
use Modules\FactoryErp\Models\Marker;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Recut;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * A lay's pieces tied into bundles: one variant and one shade each, at most
 * the bundle size (rule factory_erp.bundle_size, or the size asked for).
 * From a marker lay every copy of a variant in the marker is a stack through
 * all plies; each shade's plies (rolls of one shade next to each other) are
 * split into bundles with their ply range. A lay without a marker splits
 * each variant's pieces. Bundles are numbered on within the order and carry
 * a code to scan (rule factory_erp.bundle_code_prefix + order + number).
 * Bundling a lay again voids its bundles and makes new ones, until a piece
 * of one of them was cut again. Re-cut pieces replace damaged ones.
 */
class Bundles
{
    public function __construct(
        private Floor $floor,
        private Markers $markers,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return Collection<int, Bundle> Live bundles of an order (or one lay of it). */
    public function of(Organization $company, Order $order, ?string $cuttingId = null): Collection
    {
        return $this->floor->query(Bundle::class, $company)->where('order_id', $order->getKey())->whereNull('voided_at')
            ->when($cuttingId !== null, fn ($query) => $query->where('cutting_id', $cuttingId))->orderBy('number')->get();
    }

    public function byCode(Organization $company, string $code): ?Bundle
    {
        return $this->floor->query(Bundle::class, $company)->where('code', trim($code))->first();
    }

    /**
     * Pieces cut again per bundle.
     *
     * @param  list<string>  $bundleIds
     * @return array<string, int>
     */
    public function recutPieces(Organization $company, array $bundleIds): array
    {
        return $this->floor->query(Recut::class, $company)->whereIn('bundle_id', $bundleIds)->get(['bundle_id', 'quantity'])
            ->groupBy('bundle_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
    }

    /** @return array<string, int> Pieces cut again per variant of an order. */
    public function recutByVariant(Organization $company, Order $order): array
    {
        return $this->floor->query(Recut::class, $company)->where('fac_recuts.order_id', $order->getKey())
            ->join('fac_bundles', 'fac_bundles.id', '=', 'fac_recuts.bundle_id')
            ->get(['fac_bundles.variant_key', 'fac_recuts.quantity'])
            ->groupBy('variant_key')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
    }

    /** @return Collection<int, Recut> */
    public function recuts(Organization $company, Order $order): Collection
    {
        return $this->floor->query(Recut::class, $company)->where('order_id', $order->getKey())->orderByDesc('created_at')->get();
    }

    /**
     * Split a lay into bundles; called inside the lay's transaction.
     *
     * @return Collection<int, Bundle>
     */
    public function make(Organization $company, Organization $unit, Order $order, Cutting $cutting, ?int $size): Collection
    {
        $size ??= (int) $this->rules->get('factory_erp.bundle_size', $this->contexts->forOrganization($unit));
        $size = max(1, $size);
        $prefix = (string) $this->rules->get('factory_erp.bundle_code_prefix', $this->contexts->forOrganization($unit));
        $number = (int) $this->floor->query(Bundle::class, $company)->where('order_id', $order->getKey())->max('number');

        $made = collect();
        $add = function (string $key, int $quantity, ?int $from, ?int $to, ?string $shade) use (&$number, $made, $company, $order, $cutting, $prefix) {
            $number++;
            $made->push($this->floor->query(Bundle::class, $company)->create([
                'organization_id' => $company->getKey(), 'cutting_id' => $cutting->getKey(), 'order_id' => $order->getKey(), 'number' => $number,
                'code' => $prefix.$order->number.'-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT),
                'variant_key' => $key, 'quantity' => $quantity, 'ply_from' => $from, 'ply_to' => $to, 'shade' => $shade,
            ]));
        };

        // Bundles numbered in the style's order (S, M, L, XL), whatever order the rows were stored in.
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->firstOrFail();
        $marker = $cutting->marker_id === null ? null : $this->floor->query(Marker::class, $company)->whereKey($cutting->marker_id)->first();
        if ($marker !== null && $cutting->plies !== null) {
            $blocks = self::shadeBlocks($this->floor->query(LayRoll::class, $company)->where('cutting_id', $cutting->getKey())->orderBy('position')->get(), $cutting->plies);
            $ratios = $this->markers->ratioMap($company, $marker);
            foreach (VariantKey::sort($style, array_map('strval', array_keys($ratios))) as $key) {
                $ratio = $ratios[$key];
                for ($copy = 0; $copy < $ratio; $copy++) {
                    foreach ($blocks as [$first, $last, $shade]) {
                        for ($from = $first; $from <= $last; $from += $size) {
                            $to = min($last, $from + $size - 1);
                            $add((string) $key, $to - $from + 1, $from, $to, $shade);
                        }
                    }
                }
            }
        } else {
            $lines = $this->floor->query(CuttingLine::class, $company)->where('cutting_id', $cutting->getKey())->get()->keyBy('variant_key');
            foreach (VariantKey::sort($style, array_map('strval', $lines->keys()->all())) as $key) {
                for ($left = $lines[$key]->quantity; $left > 0; $left -= $size) {
                    $add($key, min($size, $left), null, null, null);
                }
            }
        }

        return $made;
    }

    /**
     * Ply ranges of one shade: rolls next to each other with the same shade
     * join; without rolls the whole lay is one block.
     *
     * @param  Collection<int, LayRoll>  $rolls
     * @return list<array{0: int, 1: int, 2: ?string}>
     */
    public static function shadeBlocks(Collection $rolls, int $plies): array
    {
        if ($rolls->isEmpty()) {
            return [[1, $plies, null]];
        }
        $blocks = [];
        $ply = 1;
        foreach ($rolls as $roll) {
            $last = array_key_last($blocks);
            if ($last !== null && $blocks[$last][2] === $roll->shade) {
                $blocks[$last][1] += $roll->plies;
            } else {
                $blocks[] = [$ply, $ply + $roll->plies - 1, $roll->shade];
            }
            $ply += $roll->plies;
        }

        return $blocks;
    }

    /**
     * Bundle a lay again (another size): its bundles are voided and new ones made.
     *
     * @return Collection<int, Bundle>
     */
    public function rebundle(Organization $company, Organization $unit, Order $order, Cutting $cutting, int $baseVersion, ?int $size, User $actor): Collection
    {
        $made = $this->floor->transaction($company, function () use ($company, $unit, $order, $cutting, $baseVersion, $size, $actor) {
            $cutting = $this->floor->query(Cutting::class, $company)->whereKey($cutting->getKey())->lockForUpdate()->firstOrFail();
            if ($cutting->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $cutting->version]);
            }
            if ($cutting->voided_at !== null || ! in_array($order->status, ['confirmed', 'in_production'], true)) {
                throw FactoryException::wrongStatus();
            }
            $old = $this->floor->query(Bundle::class, $company)->where('cutting_id', $cutting->getKey())->whereNull('voided_at')->get();
            if ($this->floor->query(Recut::class, $company)->whereIn('bundle_id', $old->modelKeys())->exists()) {
                throw FactoryException::inUse('bundles');
            }
            if ($old->contains(fn (Bundle $bundle) => $bundle->stage_id !== null)) {
                throw FactoryException::inUse('bundles_moved');
            }
            $this->floor->query(Bundle::class, $company)->whereKey($old->modelKeys())->update(['voided_at' => now()]);
            $made = $this->make($company, $unit, $order, $cutting, $size);
            $cutting->forceFill(['version' => $cutting->version + 1])->save();
            $this->audit->record('factory_erp.bundles_remade', $cutting, old: ['bundles' => $old->count()], new: ['bundles' => $made->count(), 'size' => $size],
                actor: $actor, organizationId: $company->getKey());

            return $made;
        });
        BundlesCreated::dispatch($company->getKey(), $cutting->getKey(), $order->getKey(), $made->count());

        return $made;
    }

    /**
     * @param  array{quantity: int, reason: string, cut_on?: string, op_id?: ?string}  $data
     */
    public function recut(Organization $company, Order $order, Bundle $bundle, array $data, User $actor): Recut
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(Recut::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        $today = $this->floor->today($company);
        $on = isset($data['cut_on']) ? CarbonImmutable::parse($data['cut_on'], 'UTC') : $today;
        if ($on->greaterThan($today)) {
            throw FactoryException::futureDate('cut_on');
        }
        if ($bundle->voided_at !== null || ! in_array($order->status, ['confirmed', 'in_production'], true)) {
            throw FactoryException::wrongStatus();
        }
        if ((int) $data['quantity'] > $bundle->quantity) {
            throw FactoryException::recutTooMany($bundle->quantity);
        }

        return $this->floor->transaction($company, function () use ($company, $order, $bundle, $data, $on, $actor) {
            $recut = $this->floor->query(Recut::class, $company)->create([
                'organization_id' => $company->getKey(), 'bundle_id' => $bundle->getKey(), 'order_id' => $order->getKey(), 'quantity' => (int) $data['quantity'],
                'reason' => trim($data['reason']), 'cut_on' => $on->toDateString(), 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $this->audit->record('factory_erp.bundle_recut', $recut, new: ['bundle' => $bundle->code, 'quantity' => $recut->quantity],
                reason: $recut->reason, actor: $actor, organizationId: $company->getKey());

            return $recut;
        });
    }
}
