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
use Modules\FactoryErp\Events\LayCut;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Bundle;
use Modules\FactoryErp\Models\Cutting;
use Modules\FactoryErp\Models\CuttingLine;
use Modules\FactoryErp\Models\LayRoll;
use Modules\FactoryErp\Models\Marker;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\OutputLine;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * The cutting table: each lay cut for a confirmed or running order, pieces
 * per variant, numbered 1, 2, 3 within the order. A variant is cut at most to what was ordered plus the allowance (rule
 * factory_erp.over_cut_bp, basis points, rounded down). The first lay puts
 * a confirmed order into production. A wrong lay is voided with a reason
 * and stops counting; it is never deleted.
 *
 * MF-5a: a lay may come from a marker (pieces = its ratios × plies) with the
 * rolls spread (they add up to the plies); every lay is tied into bundles
 * (Bundles), voided with it.
 */
class Cuttings
{
    public function __construct(
        private Floor $floor,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private Markers $markers,
        private Bundles $bundles,
        private IncomingQuality $incoming,
    ) {}

    /** @return Collection<int, Cutting> */
    public function of(Organization $company, Order $order): Collection
    {
        return $this->floor->query(Cutting::class, $company)->where('order_id', $order->getKey())->orderByDesc('lay_number')->get();
    }

    /**
     * @param  list<string>  $cuttingIds
     * @return Collection<string, Collection<int, CuttingLine>>
     */
    public function lines(Organization $company, array $cuttingIds): Collection
    {
        return $this->floor->query(CuttingLine::class, $company)->whereIn('cutting_id', $cuttingIds)->get()->groupBy('cutting_id');
    }

    /**
     * @param  list<string>  $cuttingIds
     * @return Collection<string, Collection<int, LayRoll>>
     */
    public function rolls(Organization $company, array $cuttingIds): Collection
    {
        return $this->floor->query(LayRoll::class, $company)->whereIn('cutting_id', $cuttingIds)->orderBy('position')->get()->groupBy('cutting_id');
    }

    /**
     * Live bundles per lay.
     *
     * @param  list<string>  $cuttingIds
     * @return array<string, int>
     */
    public function bundleCounts(Organization $company, array $cuttingIds): array
    {
        return $this->floor->query(Bundle::class, $company)->whereIn('cutting_id', $cuttingIds)->whereNull('voided_at')->get(['cutting_id'])
            ->countBy('cutting_id')->all();
    }

    /**
     * Pieces cut so far per variant key (voided lays left out).
     *
     * @return array<string, int>
     */
    public function cut(Organization $company, Order $order): array
    {
        return $this->floor->query(CuttingLine::class, $company)->where('fac_cutting_lines.order_id', $order->getKey())
            ->join('fac_cuttings', 'fac_cuttings.id', '=', 'fac_cutting_lines.cutting_id')->whereNull('fac_cuttings.voided_at')
            ->get(['fac_cutting_lines.variant_key', 'fac_cutting_lines.quantity'])
            ->groupBy('variant_key')->map(fn ($lines) => (int) $lines->sum('quantity'))->all();
    }

    /**
     * @param  array<string, mixed>  $data  Validated by CuttingRequest.
     */
    public function record(Organization $company, Organization $unit, Order $order, array $data, User $actor): Cutting
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(Cutting::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        $today = $this->floor->today($company);
        $on = isset($data['cut_on']) ? CarbonImmutable::parse($data['cut_on'], 'UTC') : $today;
        if ($on->greaterThan($today)) {
            throw FactoryException::futureDate('cut_on');
        }
        [$marker, $cells] = $this->pieces($company, $order, $data);
        $rolls = array_values($data['rolls'] ?? []);
        if ($marker !== null && $rolls !== [] && array_sum(array_column($rolls, 'plies')) !== (int) $data['plies']) {
            throw FactoryException::rollPlies((int) $data['plies'], array_sum(array_column($rolls, 'plies')));
        }
        // Rolls that failed incoming inspection: the screen warns first; refused here where the company blocks them.
        if ($marker?->item_id !== null && $rolls !== []) {
            $bad = $this->incoming->badRolls($company, $marker->item_id, array_column($rolls, 'roll_no'));
            if ($bad !== [] && $this->incoming->settings($unit)['failed_roll_in_lay'] === 'block') {
                throw FactoryException::failedRolls($bad);
            }
        }
        $used = $rolls !== [] ? array_sum(array_column($rolls, 'used_milli')) : ($data['used_milli'] ?? null);
        if ($cells === []) {
            throw FactoryException::noPieces();
        }
        $allowanceBp = (int) $this->rules->get('factory_erp.over_cut_bp', $this->contexts->forOrganization($unit));

        [$cutting, $bundleCount] = $this->floor->transaction($company, function () use ($company, $unit, $order, $data, $on, $cells, $allowanceBp, $actor, $marker, $rolls, $used) {
            $order = $this->floor->query(Order::class, $company)->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, ['confirmed', 'in_production'], true)) {
                throw FactoryException::wrongStatus();
            }
            $ordered = $this->floor->query(OrderLine::class, $company)->where('order_id', $order->getKey())->get()
                ->mapWithKeys(fn (OrderLine $line) => [$line->variant_key => $line->quantity])->all();
            $cut = $this->cut($company, $order);
            foreach ($cells as $key => $quantity) {
                $allowed = intdiv(($ordered[$key] ?? 0) * (10000 + $allowanceBp), 10000);
                if (($cut[$key] ?? 0) + $quantity > $allowed) {
                    throw FactoryException::overCut((string) $key, max(0, $allowed - ($cut[$key] ?? 0)));
                }
            }

            $lay = (int) $this->floor->query(Cutting::class, $company)->where('order_id', $order->getKey())->max('lay_number') + 1;
            $cutting = $this->floor->query(Cutting::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'order_id' => $order->getKey(), 'lay_number' => $lay,
                'marker_id' => $marker?->getKey(), 'plies' => $marker === null ? null : (int) $data['plies'], 'used_milli' => $used,
                'table_no' => isset($data['table_no']) ? trim($data['table_no']) ?: null : null,
                'cut_on' => $on->toDateString(), 'pieces' => array_sum($cells), 'note' => $data['note'] ?? null,
                'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            foreach ($cells as $key => $quantity) {
                $this->floor->query(CuttingLine::class, $company)->create([
                    'organization_id' => $company->getKey(), 'cutting_id' => $cutting->getKey(), 'order_id' => $order->getKey(),
                    'variant_key' => (string) $key, 'quantity' => $quantity,
                ]);
            }
            foreach ($rolls as $position => $roll) {
                $this->floor->query(LayRoll::class, $company)->create([
                    'organization_id' => $company->getKey(), 'cutting_id' => $cutting->getKey(), 'order_id' => $order->getKey(), 'item_id' => $marker?->item_id,
                    'position' => $position + 1, 'roll_no' => isset($roll['roll_no']) ? trim($roll['roll_no']) ?: null : null,
                    'shade' => isset($roll['shade']) ? trim($roll['shade']) ?: null : null, 'width_milli' => $roll['width_milli'] ?? null,
                    'used_milli' => (int) $roll['used_milli'], 'plies' => (int) $roll['plies'], 'end_bit_milli' => (int) ($roll['end_bit_milli'] ?? 0),
                ]);
            }
            $bundles = $this->bundles->make($company, $unit, $order, $cutting, isset($data['bundle_size']) ? (int) $data['bundle_size'] : null);
            $this->audit->record('factory_erp.cutting_recorded', $cutting, new: ['order' => $order->number, 'lay' => $lay, 'pieces' => $cutting->pieces, 'marker' => $marker?->code, 'plies' => $cutting->plies, 'bundles' => $bundles->count()],
                actor: $actor, organizationId: $company->getKey());

            // Cloth cut: the order is in production.
            if ($order->status === 'confirmed') {
                $order->status = 'in_production';
                $order->version++;
                $order->save();
                $this->audit->record('factory_erp.order_in_production', $order, old: ['status' => 'confirmed'], new: ['status' => 'in_production'],
                    actor: $actor, organizationId: $company->getKey());
            }

            return [$cutting, $bundles->count()];
        });
        LayCut::dispatch($company->getKey(), $cutting->getKey(), $order->getKey(), $cutting->pieces);
        BundlesCreated::dispatch($company->getKey(), $cutting->getKey(), $order->getKey(), $bundleCount);

        return $cutting;
    }

    /**
     * The marker (null for a lay by pieces) and pieces per variant key.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?Marker, 1: array<string, int>}
     */
    private function pieces(Organization $company, Order $order, array $data): array
    {
        if (isset($data['marker_id'])) {
            $marker = $this->floor->query(Marker::class, $company)->whereKey($data['marker_id'])->where('order_id', $order->getKey())->first()
                ?? throw FactoryException::notFound('marker');
            if ($marker->status !== 'active') {
                throw FactoryException::markerRetired();
            }

            return [$marker, array_map(fn (int $ratio) => $ratio * (int) $data['plies'], $this->markers->ratioMap($company, $marker))];
        }
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->firstOrFail();
        $cells = [];
        foreach ($data['lines'] as $line) {
            $key = VariantKey::of($style, $line['variant'] ?? []);
            $cells[$key] = ($cells[$key] ?? 0) + (int) $line['quantity'];
        }

        return [null, array_filter($cells)];
    }

    /** A wrong lay stops counting; its pieces may be cut again. */
    public function void(Organization $company, Cutting $cutting, int $baseVersion, string $reason, User $actor): Cutting
    {
        return $this->floor->transaction($company, function () use ($company, $cutting, $baseVersion, $reason, $actor) {
            $cutting = $this->floor->query(Cutting::class, $company)->whereKey($cutting->getKey())->lockForUpdate()->firstOrFail();
            if ($cutting->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $cutting->version]);
            }
            $order = $this->floor->query(Order::class, $company)->whereKey($cutting->order_id)->firstOrFail();
            if ($cutting->voided_at !== null || ! in_array($order->status, ['confirmed', 'in_production'], true)) {
                throw FactoryException::wrongStatus();
            }
            // Bundles already scanned on the floor keep their lay.
            if ($this->floor->query(Bundle::class, $company)->where('cutting_id', $cutting->getKey())->whereNull('voided_at')->whereNotNull('stage_id')->exists()) {
                throw FactoryException::inUse('bundles_moved');
            }
            // Pieces already sewn stay covered by what was cut.
            $cut = $this->cut($company, $order);
            $sewn = $this->floor->query(OutputLine::class, $company)->where('fac_output_lines.order_id', $order->getKey())
                ->join('fac_outputs', 'fac_outputs.id', '=', 'fac_output_lines.output_id')->whereNull('fac_outputs.voided_at')
                ->get(['fac_output_lines.variant_key', 'fac_output_lines.good', 'fac_output_lines.rejects'])
                ->groupBy('variant_key')->map(fn ($lines) => (int) $lines->sum('good') + (int) $lines->sum('rejects'));
            foreach ($this->lines($company, [$cutting->getKey()])[$cutting->getKey()] ?? [] as $line) {
                $key = $line->variant_key;
                if (($cut[$key] ?? 0) - $line->quantity < ($sewn[$key] ?? 0)) {
                    throw FactoryException::inUse('cut');
                }
            }
            $this->floor->query(Bundle::class, $company)->where('cutting_id', $cutting->getKey())->whereNull('voided_at')->update(['voided_at' => now()]);
            $cutting->forceFill(['voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason, 'version' => $cutting->version + 1])->save();
            $this->audit->record('factory_erp.cutting_voided', $cutting, old: ['pieces' => $cutting->pieces], new: ['voided' => true],
                reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $cutting;
        });
    }
}
