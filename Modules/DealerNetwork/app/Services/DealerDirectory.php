<?php

namespace Modules\DealerNetwork\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Modules\DealerNetwork\Models\Assignment;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\Territory;
use Modules\DealerNetwork\Models\Tier;

/**
 * The dealer network for other modules (Dealer sales, Trade schemes, Field
 * force): dealers, tiers and territories as plain data, never the models.
 * A dealer is "visible" to a person at a unit when it belongs to that unit
 * or one below it and sits in a territory the person looks after (all of
 * them with dealer_network.view_all).
 */
class DealerDirectory
{
    public function __construct(private Network $network, private Coverage $coverage, private Territories $territories) {}

    /** @return array<string, mixed>|null */
    public function visible(Organization $unit, Organization $company, User $user, string $id): ?array
    {
        $dealer = $this->network->query(Dealer::class, $company)->whereKey($id)->first();
        if ($dealer === null || ! in_array($dealer->unit_id, $this->network->subtreeIds($unit), true)) {
            return null;
        }
        $territories = $this->coverage->visibleTerritories($unit, $company, $user);
        if ($territories !== null && ! in_array($dealer->territory_id, $territories, true)) {
            return null;
        }

        return $this->data($company, $dealer);
    }

    /**
     * Ids of the dealers in the territories the person looks after; null =
     * every territory (dealer_network.view_all). Units are not checked here.
     *
     * @return list<string>|null
     */
    public function visibleIds(Organization $unit, Organization $company, User $user): ?array
    {
        $territories = $this->coverage->visibleTerritories($unit, $company, $user);

        return $territories === null ? null : $this->network->query(Dealer::class, $company)->whereIn('territory_id', $territories)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /** A dealer of the company by id (portal: the record the member is linked to). @return array<string, mixed>|null */
    public function find(Organization $company, string $id): ?array
    {
        $dealer = $this->network->query(Dealer::class, $company)->whereKey($id)->first();

        return $dealer === null ? null : $this->data($company, $dealer);
    }

    /**
     * Dealers by id, for lists: id => [number, name, territory_id].
     *
     * @param  list<string>  $ids
     * @return array<string, array{number: string, name: string, territory_id: string}>
     */
    public function names(Organization $company, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->network->query(Dealer::class, $company)->whereKey(array_values(array_unique($ids)))->get(['id', 'number', 'name', 'territory_id'])
            ->mapWithKeys(fn (Dealer $dealer) => [(string) $dealer->getKey() => ['number' => $dealer->number, 'name' => $dealer->name, 'territory_id' => (string) $dealer->territory_id]])->all();
    }

    /**
     * The company's trading dealers (approved or suspended, not prospects or
     * closed), optionally only these ids, for whole-company work (Dealer
     * sales: ageing, health scores): id => [unit, number, name, territory, contact].
     *
     * @param  list<string>|null  $ids  null = every dealer
     * @return array<string, array{id: string, unit_id: string, number: string, name: string, status: string, territory_id: string, crm_contact_id: ?string}>
     */
    public function trading(Organization $company, ?array $ids = null): array
    {
        return $this->network->query(Dealer::class, $company)->whereIn('status', ['active', 'suspended'])
            ->when($ids !== null, fn ($query) => $query->whereKey(array_values(array_unique($ids))))
            ->orderBy('number')->get(['id', 'unit_id', 'number', 'name', 'status', 'territory_id', 'crm_contact_id'])
            ->mapWithKeys(fn (Dealer $dealer) => [(string) $dealer->getKey() => [
                'id' => (string) $dealer->getKey(), 'unit_id' => (string) $dealer->unit_id, 'number' => $dealer->number, 'name' => $dealer->name,
                'status' => $dealer->status, 'territory_id' => (string) $dealer->territory_id, 'crm_contact_id' => $dealer->crm_contact_id,
            ]])->all();
    }

    /**
     * The territory and every territory above it, nearest first.
     *
     * @return list<string>
     */
    public function territoryPath(Organization $company, string $territoryId): array
    {
        $parents = $this->network->query(Territory::class, $company)->pluck('parent_id', 'id')->all();
        $path = [];
        $at = $territoryId;
        while ($at !== null && array_key_exists($at, $parents) && ! in_array($at, $path, true)) {
            $path[] = (string) $at;
            $at = $parents[$at];
        }

        return $path;
    }

    public function hasTier(Organization $company, string $id): bool
    {
        return $this->network->query(Tier::class, $company)->whereKey($id)->exists();
    }

    public function hasTerritory(Organization $company, string $id): bool
    {
        return $this->network->query(Territory::class, $company)->whereKey($id)->exists();
    }

    /**
     * Names of tiers and territories in the locale, for lists.
     *
     * @param  list<string>  $tierIds
     * @param  list<string>  $territoryIds
     * @return array{tiers: array<string, string>, territories: array<string, string>}
     */
    public function labels(Organization $company, array $tierIds, array $territoryIds, ?string $locale = null): array
    {
        $tiers = $tierIds === [] ? [] : $this->network->query(Tier::class, $company)->whereKey(array_values(array_unique($tierIds)))->get()
            ->mapWithKeys(fn (Tier $tier) => [(string) $tier->getKey() => $tier->textIn('name', $locale)])->all();
        $territories = $territoryIds === [] ? [] : $this->network->query(Territory::class, $company)->whereKey(array_values(array_unique($territoryIds)))->get()
            ->mapWithKeys(fn (Territory $territory) => [(string) $territory->getKey() => $territory->textIn('name', $locale)])->all();

        return ['tiers' => $tiers, 'territories' => $territories];
    }

    /**
     * Active tiers and territories in the locale, for choosing in forms
     * (Trade schemes: a scheme or budget for a tier or territory).
     *
     * @return array{tiers: list<array{id: string, name: string}>, territories: list<array{id: string, name: string}>}
     */
    public function choices(Organization $company, ?string $locale = null): array
    {
        $tiers = $this->network->query(Tier::class, $company)->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get()
            ->map(fn (Tier $tier) => ['id' => (string) $tier->getKey(), 'name' => (string) $tier->textIn('name', $locale)])->values()->all();
        $territories = $this->network->query(Territory::class, $company)->where('is_active', true)->orderBy('code')->get()
            ->map(fn (Territory $territory) => ['id' => (string) $territory->getKey(), 'name' => (string) $territory->textIn('name', $locale)])->values()->all();

        return ['tiers' => $tiers, 'territories' => $territories];
    }

    /**
     * DL-5a-1: ids of the trading dealers an offer is for: one dealer, or
     * those of a tier and / or in a territory (or one below it); nothing
     * named = every trading dealer. Only dealers of these units when given.
     *
     * @param  list<string>|null  $unitIds
     * @return list<string>
     */
    public function audience(Organization $company, ?string $tierId, ?string $territoryId, ?string $dealerId, ?array $unitIds = null): array
    {
        $query = $this->network->query(Dealer::class, $company)->whereIn('status', ['active', 'suspended'])
            ->when($unitIds !== null, fn ($query) => $query->whereIn('unit_id', $unitIds));
        if ($dealerId !== null) {
            return $query->whereKey($dealerId)->pluck('id')->map(fn ($id) => (string) $id)->all();
        }
        $dealers = $query->when($tierId !== null, fn ($query) => $query->where('tier_id', $tierId))->get(['id', 'territory_id']);
        if ($territoryId === null) {
            return $dealers->pluck('id')->map(fn ($id) => (string) $id)->all();
        }
        $parents = $this->network->query(Territory::class, $company)->pluck('parent_id', 'id')->all();

        return $dealers->filter(function (Dealer $dealer) use ($parents, $territoryId) {
            $at = (string) $dealer->territory_id;
            for ($guard = 0; $at !== '' && $guard < 50; $guard++) {
                if ($at === $territoryId) {
                    return true;
                }
                $at = (string) ($parents[$at] ?? '');
            }

            return false;
        })->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    }

    /**
     * DL-5a-1: staff who look after these dealers (assigned to a dealer's
     * territory or one above it), for notices such as a flash offer.
     *
     * @param  list<string>  $dealerIds
     * @return list<string> user ids
     */
    public function staffCovering(Organization $company, array $dealerIds): array
    {
        if ($dealerIds === []) {
            return [];
        }
        $territories = $this->network->query(Dealer::class, $company)->whereKey(array_values(array_unique($dealerIds)))->pluck('territory_id')->unique();
        $paths = $territories->flatMap(fn ($id) => $this->territoryPath($company, (string) $id))->unique()->values()->all();

        return $this->network->query(Assignment::class, $company)->whereIn('territory_id', $paths)->pluck('user_id')
            ->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /**
     * FF-1: the territories the person looks after at the unit, with those below; null = all of them.
     *
     * @return list<string>|null
     */
    public function visibleTerritories(Organization $unit, Organization $company, User $user): ?array
    {
        return $this->coverage->visibleTerritories($unit, $company, $user);
    }

    /** @return list<string> The territory and everything below it. */
    public function territoriesBelow(Organization $company, string $territoryId): array
    {
        return $this->territories->withDescendants($company, [$territoryId]);
    }

    /**
     * FF-1: trading dealers and outlets visible to the person at the unit, by name, for choosing whom to visit.
     *
     * @return list<array{id: string, number: string, name: string, phone: ?string, address: mixed, territory_id: string, latitude_micro: ?int, longitude_micro: ?int}>
     */
    public function outlets(Organization $unit, Organization $company, User $user, ?string $search, int $limit): array
    {
        $territories = $this->coverage->visibleTerritories($unit, $company, $user);

        return $this->network->query(Dealer::class, $company)->whereIn('status', ['active', 'suspended'])->whereIn('unit_id', $this->network->subtreeIds($unit))
            ->when($territories !== null, fn ($query) => $query->whereIn('territory_id', $territories))
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';
                $query->where(fn ($query) => $query->whereLike('name', $like)->orWhereLike('number', $like)->orWhereLike('phone', $like));
            })
            ->orderBy('name')->orderBy('id')->limit($limit)->get()
            ->map(fn (Dealer $dealer) => [
                'id' => (string) $dealer->getKey(), 'number' => $dealer->number, 'name' => $dealer->name, 'phone' => $dealer->phone, 'address' => $dealer->address,
                'territory_id' => (string) $dealer->territory_id, 'latitude_micro' => $dealer->latitude_micro, 'longitude_micro' => $dealer->longitude_micro,
            ])->all();
    }

    /**
     * FF-1: saved points of active dealers and outlets between two
     * latitudes, only in territories the person is assigned to and those
     * below (dealer_network.view_all does not count here).
     *
     * @return list<array{id: string, name: string, latitude_micro: int, longitude_micro: int}>
     */
    public function assignedPoints(Organization $company, User $user, int $fromLatitude, int $toLatitude): array
    {
        $own = $this->network->query(Assignment::class, $company)->where('user_id', $user->getKey())->pluck('territory_id')->map(fn ($id) => (string) $id)->all();

        return $this->network->query(Dealer::class, $company)->where('status', 'active')->whereIn('territory_id', $this->territories->withDescendants($company, $own))
            ->whereBetween('latitude_micro', [$fromLatitude, $toLatitude])->whereNotNull('longitude_micro')->get(['id', 'name', 'latitude_micro', 'longitude_micro'])
            ->map(fn (Dealer $dealer) => ['id' => (string) $dealer->getKey(), 'name' => $dealer->name, 'latitude_micro' => $dealer->latitude_micro, 'longitude_micro' => $dealer->longitude_micro])->all();
    }

    /** @return array<string, mixed> */
    private function data(Organization $company, Dealer $dealer): array
    {
        $tier = $this->network->query(Tier::class, $company)->whereKey($dealer->tier_id)->first();

        return [
            'id' => (string) $dealer->getKey(),
            'unit_id' => (string) $dealer->unit_id,
            'number' => $dealer->number,
            'name' => $dealer->name,
            'status' => $dealer->status,
            'tier_id' => (string) $dealer->tier_id,
            'tier_kind' => $tier?->kind,
            'territory_id' => (string) $dealer->territory_id,
            'territory_path' => $this->territoryPath($company, (string) $dealer->territory_id),
            'crm_contact_id' => $dealer->crm_contact_id,
            'latitude_micro' => $dealer->latitude_micro,
            'longitude_micro' => $dealer->longitude_micro,
        ];
    }
}
