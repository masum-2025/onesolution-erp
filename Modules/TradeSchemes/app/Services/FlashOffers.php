<?php

namespace Modules\TradeSchemes\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\DealerSales\Services\SalesFacts;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Events\FlashOfferClaimed;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\FlashClaim;
use Modules\TradeSchemes\Models\FlashClaimUse;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\SchemeItem;

/**
 * DL-5a-1: flash offers. An approved flash scheme is live between its
 * times; a dealer it is for (or staff for the dealer) claims a quantity,
 * which is held for the dealer for rule flash_claim_hold_hours. Claims are
 * taken one at a time on the locked offer, so the offer never gives away
 * more than its total, nor a dealer more than its most; the same op_id
 * claims once. While held, the dealer's orders get the offer on what is
 * still held (SchemeEngine); deliveries use the claim up; what is not
 * ordered in time is released back to the offer (nightly and hourly job).
 * What is "set aside" is the offer's own total, not stock in Inventory.
 */
class FlashOffers
{
    public function __construct(
        private SchemeBooks $books,
        private SalesFacts $facts,
        private Stock $stock,
        private AuditLogger $audit,
    ) {}

    /**
     * Flash offers of these units that are live or yet to start (approved, end not passed), soonest end first.
     *
     * @param  list<string>  $unitIds
     * @return Collection<int, Scheme>
     */
    public function live(Organization $company, array $unitIds): Collection
    {
        return $this->books->query(Scheme::class, $company)->whereIn('unit_id', $unitIds)->where('is_flash', true)
            ->where('status', 'active')->where('ends_at', '>', now())->orderBy('ends_at')->orderBy('number')->get();
    }

    /**
     * Flash offers live now for the dealer (its unit and the units above).
     *
     * @param  array<string, mixed>  $dealer  From DealerDirectory.
     * @return Collection<int, Scheme>
     */
    public function forDealer(Organization $company, array $dealer): Collection
    {
        $unitIds = $this->books->upwardIds($company, $this->books->unit($dealer['unit_id']));

        return $this->books->query(Scheme::class, $company)->whereIn('unit_id', $unitIds)->where('is_flash', true)->where('status', 'active')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->orderBy('ends_at')->get()
            ->filter(fn (Scheme $scheme) => $this->isFor($company, $scheme, $dealer))->values();
    }

    /** @param  array<string, mixed>  $dealer */
    public function isFor(Organization $company, Scheme $scheme, array $dealer): bool
    {
        if (! in_array($scheme->unit_id, $this->books->upwardIds($company, $this->books->unit($dealer['unit_id'])), true)) {
            return false;
        }
        if ($scheme->dealer_id !== null) {
            return $scheme->dealer_id === $dealer['id'];
        }

        return ($scheme->tier_id === null || $scheme->tier_id === ($dealer['tier_id'] ?? null))
            && ($scheme->territory_id === null || in_array($scheme->territory_id, $dealer['territory_path'] ?? [], true));
    }

    /**
     * What each offer has given away (held claims in full, the used part of
     * the rest), optionally for one dealer only.
     *
     * @param  list<string>  $schemeIds
     * @return array<string, int>
     */
    public function taken(Organization $company, array $schemeIds, ?string $dealerId = null): array
    {
        if ($schemeIds === []) {
            return [];
        }
        $base = fn () => $this->books->query(FlashClaim::class, $company)->whereIn('scheme_id', $schemeIds)
            ->when($dealerId !== null, fn ($query) => $query->where('dealer_id', $dealerId))->groupBy('scheme_id');
        $held = $base()->where('status', 'held')->selectRaw('scheme_id, SUM(quantity_milli) as taken')->pluck('taken', 'scheme_id');
        $used = $base()->where('status', '!=', 'held')->selectRaw('scheme_id, SUM(used_milli) as taken')->pluck('taken', 'scheme_id');
        $taken = [];
        foreach ($schemeIds as $id) {
            $taken[$id] = (int) ($held[$id] ?? 0) + (int) ($used[$id] ?? 0);
        }

        return $taken;
    }

    /**
     * A claim on a live offer for a dealer it is for; held for the dealer
     * until rule flash_claim_hold_hours from now. The same op_id gives the
     * same claim back.
     *
     * @param  array<string, mixed>  $dealer  From DealerDirectory (the caller checked it may be seen).
     * @param  'staff'|'portal'  $via
     */
    public function claim(Organization $company, Scheme $scheme, array $dealer, int $quantityMilli, ?string $opId, User $actor, string $via): FlashClaim
    {
        if ($opId !== null) {
            $again = $this->books->query(FlashClaim::class, $company)->where('op_id', $opId)->first();
            if ($again !== null) {
                return $again;
            }
        }
        $unit = $this->books->unit($dealer['unit_id']);
        if (! (bool) $this->books->rule('flash_offers', $unit)) {
            throw TradeSchemesException::flashOff();
        }
        if ($quantityMilli <= 0) {
            throw ValidationException::withMessages(['quantity_milli' => __('validation.min.numeric', ['attribute' => 'quantity_milli', 'min' => 1])]);
        }
        $holdHours = (int) $this->books->rule('flash_claim_hold_hours', $unit);

        $claim = $this->books->transaction($company, function () use ($company, $scheme, $dealer, $quantityMilli, $opId, $actor, $via, $holdHours) {
            // One claim at a time per offer: the offer row is locked while what is left is counted.
            $offer = $this->books->query(Scheme::class, $company)->whereKey($scheme->getKey())->lockForUpdate()->firstOrFail();
            if (! $offer->is_flash || $offer->status !== 'active' || now()->lessThan($offer->starts_at) || now()->greaterThanOrEqualTo($offer->ends_at)) {
                throw TradeSchemesException::flashNotOpen();
            }
            if (! $this->isFor($company, $offer, $dealer)) {
                throw TradeSchemesException::flashNotForDealer();
            }
            $id = (string) $offer->getKey();
            $left = $offer->total_cap_milli - ($this->taken($company, [$id])[$id] ?? 0);
            if ($quantityMilli > $left) {
                throw TradeSchemesException::flashSoldOut(self::quantity(max(0, $left)));
            }
            if ($offer->dealer_cap_milli !== null) {
                $dealerLeft = $offer->dealer_cap_milli - ($this->taken($company, [$id], $dealer['id'])[$id] ?? 0);
                if ($quantityMilli > $dealerLeft) {
                    throw TradeSchemesException::flashDealerCap(self::quantity(max(0, $dealerLeft)));
                }
            }
            $claim = new FlashClaim([
                'organization_id' => $company->getKey(), 'scheme_id' => $id, 'dealer_id' => $dealer['id'], 'quantity_milli' => $quantityMilli,
                'status' => 'held', 'hold_until' => now()->addHours($holdHours), 'claimed_by' => $actor->getKey(), 'via' => $via, 'op_id' => $opId,
            ]);
            $claim->save();
            $this->audit->record('trade_schemes.flash_claimed', $claim, new: $this->values($claim), actor: $actor, organizationId: $company->getKey());

            return $claim;
        });
        FlashOfferClaimed::dispatch((string) $company->getKey(), (string) $claim->scheme_id, (string) $claim->getKey(), (string) $claim->dealer_id);

        return $claim;
    }

    /** Staff give a held claim back to the offer (what was delivered stays used). */
    public function release(Organization $company, FlashClaim $claim, int $baseVersion, User $actor): FlashClaim
    {
        return $this->books->transaction($company, function () use ($company, $claim, $baseVersion, $actor) {
            $claim = $this->books->locked($company, $claim, $baseVersion, ['held']);
            $old = $this->values($claim);
            $claim->fill(['status' => 'released', 'released_by' => $actor->getKey()]);
            $claim->version++;
            $claim->save();
            $this->audit->record('trade_schemes.flash_released', $claim, old: $old, new: $this->values($claim), actor: $actor, organizationId: $company->getKey());

            return $claim;
        });
    }

    /** Held claims whose time is up go back to their offers. @return int How many. */
    public function expire(Organization $company): int
    {
        $count = 0;
        $this->books->query(FlashClaim::class, $company)->where('status', 'held')->where('hold_until', '<', now())->orderBy('id')
            ->chunkById(200, function (Collection $claims) use ($company, &$count) {
                foreach ($claims as $claim) {
                    $this->books->query(FlashClaim::class, $company)->whereKey($claim->getKey())->where('status', 'held')
                        ->update(['status' => 'expired', 'version' => $claim->version + 1, 'updated_at' => now()]);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Goods went out: for each flash offer the delivery carries, the paid
     * lines it counts use up the dealer's claims, oldest first (a claim
     * that ran out of time still takes what its order was given). The same
     * delivery is never counted twice.
     *
     * @return int How much was used (milli).
     */
    public function useFromDelivery(Organization $company, string $deliveryId): int
    {
        $delivery = $this->facts->delivery($company, $deliveryId);
        if ($delivery === null) {
            return 0;
        }
        $schemeIds = collect($delivery['lines'])->flatMap(fn (array $line) => array_column($line['schemes'] ?? [], 'id'))->unique()->values()->all();
        $offers = $schemeIds === [] ? collect() : $this->books->query(Scheme::class, $company)->whereKey($schemeIds)->where('is_flash', true)->get();
        if ($offers->isEmpty()) {
            return 0;
        }
        $paid = collect($delivery['lines'])->reject(fn (array $line) => $line['is_free'])
            ->groupBy('item_id')->map(fn (Collection $lines, string $itemId) => ['item_id' => $itemId, 'quantity_milli' => (int) $lines->sum('quantity_milli')]);
        $categories = collect($this->stock->items($company, $paid->keys()->all(), null, max(1, $paid->count())))->pluck('category_id', 'id');
        $engine = app(SchemeEngine::class);

        return $this->books->transaction($company, function () use ($company, $delivery, $offers, $paid, $categories, $engine) {
            $total = 0;
            foreach ($offers as $offer) {
                $items = $this->books->query(SchemeItem::class, $company)->where('scheme_id', $offer->getKey())->get();
                $remaining = (int) ($engine->counted($offer, $items, $paid, $categories)?->sum('quantity_milli') ?? 0);
                $claims = $this->books->query(FlashClaim::class, $company)->where('scheme_id', $offer->getKey())->where('dealer_id', $delivery['dealer_id'])
                    ->whereIn('status', ['held', 'expired'])->whereColumn('used_milli', '<', 'quantity_milli')->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
                if ($claims->isEmpty() || $this->books->query(FlashClaimUse::class, $company)->where('delivery_id', $delivery['id'])->whereIn('claim_id', $claims->modelKeys())->exists()) {
                    continue;
                }
                foreach ($claims as $claim) {
                    $take = min($remaining, $claim->quantity_milli - $claim->used_milli);
                    if ($take <= 0) {
                        break;
                    }
                    (new FlashClaimUse(['organization_id' => $company->getKey(), 'claim_id' => $claim->getKey(), 'delivery_id' => $delivery['id'], 'quantity_milli' => $take]))->save();
                    $claim->used_milli += $take;
                    if ($claim->used_milli >= $claim->quantity_milli && $claim->status === 'held') {
                        $claim->status = 'used';
                    }
                    $claim->version++;
                    $claim->save();
                    $remaining -= $take;
                    $total += $take;
                }
            }

            return $total;
        });
    }

    /**
     * An offer's claims, newest first; only these dealers' when given.
     *
     * @param  list<string>|null  $dealerIds
     * @return Collection<int, FlashClaim>
     */
    public function claims(Organization $company, Scheme $scheme, ?array $dealerIds = null): Collection
    {
        return $this->books->query(FlashClaim::class, $company)->where('scheme_id', $scheme->getKey())
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(500)->get();
    }

    /**
     * The dealer's claims still held (in time) on these offers.
     *
     * @param  list<string>  $schemeIds
     * @return Collection<int, FlashClaim>
     */
    public function heldBy(Organization $company, string $dealerId, array $schemeIds): Collection
    {
        return $schemeIds === [] ? collect() : $this->books->query(FlashClaim::class, $company)->where('dealer_id', $dealerId)->whereIn('scheme_id', $schemeIds)
            ->where('status', 'held')->where('hold_until', '>', now())->get();
    }

    /** @param  list<string>|null  $dealerIds  Only these dealers' claims (null = any). */
    public function findClaim(Organization $company, string $id, ?array $dealerIds = null): FlashClaim
    {
        return $this->books->query(FlashClaim::class, $company)->whereKey($id)
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))->first()
            ?? throw TradeSchemesException::notFound('flash_claim');
    }

    /** A quantity in thousandths as people read it ("12.5"). */
    public static function quantity(int $milli): string
    {
        return rtrim(rtrim(number_format($milli / 1000, 3, '.', ''), '0'), '.');
    }

    /** @return array<string, mixed> */
    private function values(FlashClaim $claim): array
    {
        return [
            'scheme_id' => $claim->scheme_id, 'dealer_id' => $claim->dealer_id, 'quantity_milli' => $claim->quantity_milli, 'used_milli' => $claim->used_milli,
            'status' => $claim->status, 'hold_until' => $claim->hold_until?->toIso8601String(), 'via' => $claim->via,
        ];
    }
}
