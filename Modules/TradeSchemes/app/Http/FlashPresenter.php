<?php

namespace Modules\TradeSchemes\Http;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Models\FlashClaim;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\SchemeItem;
use Modules\TradeSchemes\Models\SchemeSlab;
use Modules\TradeSchemes\Services\FlashOffers;
use Modules\TradeSchemes\Services\Schemes;

/**
 * DL-5a-1: flash offers as the API shows them: what they give, how much is
 * left (in all and for a dealer), seconds to the end for the countdown, and
 * for staff the stock on hand of the items against what is set aside.
 */
class FlashPresenter
{
    public function __construct(
        private FlashOffers $offers,
        private Schemes $schemes,
        private SchemesPresenter $presenter,
        private DealerDirectory $directory,
        private Stock $stock,
    ) {}

    /**
     * For staff: each offer as a scheme, with what is left and the stock on hand.
     *
     * @param  Collection<int, Scheme>  $offers
     * @return list<array<string, mixed>>
     */
    public function forStaff(Organization $company, Collection $offers, User $viewer): array
    {
        $taken = $this->offers->taken($company, $offers->map(fn (Scheme $scheme) => (string) $scheme->getKey())->all());
        $lookups = $this->presenter->schemeLookups($company, $offers);

        return $offers->map(function (Scheme $scheme) use ($company, $taken, $lookups, $viewer) {
            $gives = $this->gives($company, $scheme);
            $itemIds = array_values(array_filter(array_column($gives['items'], 'item_id')));

            return [
                ...$this->presenter->scheme($scheme, $lookups, $viewer),
                ...$this->clock($scheme, $taken[(string) $scheme->getKey()] ?? 0),
                ...$gives,
                // Stock on hand in every warehouse of the items named, to see whether what is set aside is really there.
                'on_hand_milli' => $itemIds === [] ? null : (int) array_sum($this->stock->onHandAll($company, $itemIds)),
            ];
        })->values()->all();
    }

    /**
     * For a dealer (staff on the dealer's page, or the dealer in the portal): no budgets, notes or people.
     *
     * @param  Collection<int, Scheme>  $offers
     * @return list<array<string, mixed>>
     */
    public function forDealer(Organization $company, Collection $offers, string $dealerId): array
    {
        $ids = $offers->map(fn (Scheme $scheme) => (string) $scheme->getKey())->all();
        $taken = $this->offers->taken($company, $ids);
        $mine = $this->offers->taken($company, $ids, $dealerId);
        $held = collect($ids)->mapWithKeys(fn (string $id) => [$id => 0])->all();
        foreach ($this->offers->heldBy($company, $dealerId, $ids) as $claim) {
            $held[$claim->scheme_id] += $claim->left();
        }

        return $offers->map(function (Scheme $scheme) use ($company, $taken, $mine, $held) {
            $id = (string) $scheme->getKey();
            $clock = $this->clock($scheme, $taken[$id] ?? 0);
            $mayTake = $scheme->dealer_cap_milli === null ? $clock['left_milli'] : min($clock['left_milli'], max(0, $scheme->dealer_cap_milli - ($mine[$id] ?? 0)));

            return [
                'id' => $id, 'number' => $scheme->number, 'name' => $scheme->textIn('name'), 'kind' => $scheme->kind, 'basis' => $scheme->basis,
                'currency' => $scheme->currency, 'dealer_cap_milli' => $scheme->dealer_cap_milli,
                ...$clock,
                'held_milli' => $held[$id] ?? 0, 'may_claim_milli' => $mayTake,
                ...$this->gives($company, $scheme),
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, FlashClaim>  $claims
     * @return list<array<string, mixed>>
     */
    public function claims(Organization $company, Collection $claims): array
    {
        $dealers = $this->directory->names($company, $claims->pluck('dealer_id')->unique()->values()->all());
        $users = $this->presenter->userNames($claims->flatMap(fn (FlashClaim $claim) => [$claim->claimed_by, $claim->released_by])->filter()->values()->all());

        return $claims->map(fn (FlashClaim $claim) => [
            'id' => $claim->getKey(), 'scheme_id' => $claim->scheme_id, 'dealer_id' => $claim->dealer_id,
            'dealer_number' => $dealers[$claim->dealer_id]['number'] ?? null, 'dealer_name' => $dealers[$claim->dealer_id]['name'] ?? null,
            'quantity_milli' => $claim->quantity_milli, 'used_milli' => $claim->used_milli, 'left_milli' => $claim->left(),
            'status' => $claim->status, 'hold_until' => $claim->hold_until->toIso8601String(), 'via' => $claim->via,
            'claimed_by' => $users[$claim->claimed_by] ?? null, 'released_by' => $claim->released_by === null ? null : ($users[$claim->released_by] ?? null),
            'claimed_at' => $claim->created_at?->toIso8601String(), 'version' => $claim->version,
        ])->values()->all();
    }

    /** @return array{starts_at: ?string, ends_at: ?string, total_cap_milli: ?int, taken_milli: int, left_milli: int, state: string, seconds_to_start: int, seconds_left: int} */
    private function clock(Scheme $scheme, int $taken): array
    {
        $now = now();
        $state = $scheme->status !== 'active' ? $scheme->status : ($now->lessThan($scheme->starts_at) ? 'upcoming' : ($now->lessThan($scheme->ends_at) ? 'live' : 'over'));

        return [
            'starts_at' => $scheme->starts_at?->toIso8601String(), 'ends_at' => $scheme->ends_at?->toIso8601String(),
            'total_cap_milli' => $scheme->total_cap_milli, 'taken_milli' => $taken, 'left_milli' => max(0, (int) $scheme->total_cap_milli - $taken),
            'state' => $state,
            'seconds_to_start' => $state === 'upcoming' ? (int) $now->diffInSeconds($scheme->starts_at) : 0,
            'seconds_left' => in_array($state, ['upcoming', 'live'], true) ? (int) $now->diffInSeconds($scheme->ends_at) : 0,
        ];
    }

    /** @return array{items: list<array<string, mixed>>, slabs: list<array<string, mixed>>} What the offer counts and gives. */
    private function gives(Organization $company, Scheme $scheme): array
    {
        $items = $this->schemes->items($company, $scheme);
        $slabs = $this->schemes->slabs($company, $scheme);
        $names = collect($this->stock->items($company, [...$items->pluck('item_id')->filter()->all(), ...$slabs->pluck('free_item_id')->filter()->all()], null, 600))->keyBy('id');
        $categories = $items->pluck('category_id')->filter()->isEmpty() ? [] : $this->stock->categories($company);

        return [
            'items' => $items->map(fn (SchemeItem $item) => [
                'item_id' => $item->item_id, 'sku' => $names[$item->item_id]['sku'] ?? null, 'item_name' => $names[$item->item_id]['name'] ?? null,
                'category_id' => $item->category_id, 'category_name' => $item->category_id === null ? null : ($categories[$item->category_id] ?? null),
            ])->values()->all(),
            'slabs' => $slabs->map(fn (SchemeSlab $slab) => [
                'threshold' => $slab->threshold, 'discount_bp' => $slab->discount_bp,
                'free_item_id' => $slab->free_item_id, 'free_item_name' => $slab->free_item_id === null ? null : ($names[$slab->free_item_id]['name'] ?? null),
                'free_quantity_milli' => $slab->free_quantity_milli, 'repeat' => $slab->repeat,
            ])->values()->all(),
        ];
    }
}
