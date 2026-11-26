<?php

namespace Modules\DealerNetwork\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Models\Assignment;
use Modules\DealerNetwork\Models\Territory;

/**
 * Which staff look after which territories, and so which dealers a person
 * may see: someone with dealer_network.view_all at the unit sees every
 * territory; anyone else only the territories assigned to them and
 * everything below those. Portal members are never assigned.
 */
class Coverage
{
    public function __construct(private Network $network, private Territories $territories, private AuditLogger $audit) {}

    /**
     * The territories the person may see at the unit; null = all of them.
     *
     * @return list<string>|null
     */
    public function visibleTerritories(Organization $unit, Organization $company, User $user): ?array
    {
        if (Gate::forUser($user)->allows('dealer_network.view_all', $unit)) {
            return null;
        }
        $own = $this->network->query(Assignment::class, $company)->where('user_id', $user->getKey())->pluck('territory_id')->map(fn ($id) => (string) $id)->all();

        return $this->territories->withDescendants($company, $own);
    }

    /** Refused unless the person may see the territory. */
    public function assertCovers(Organization $unit, Organization $company, User $user, string $territoryId): void
    {
        $visible = $this->visibleTerritories($unit, $company, $user);
        if ($visible !== null && ! in_array($territoryId, $visible, true)) {
            throw DealerNetworkException::outsideTerritories();
        }
    }

    /** @return Collection<int, Assignment> */
    public function assignments(Organization $company, ?string $territoryId = null): Collection
    {
        return $this->network->query(Assignment::class, $company)
            ->when($territoryId !== null, fn ($query) => $query->where('territory_id', $territoryId))
            ->orderBy('created_at')->get();
    }

    /** Staff (not portal members) active in the company or a unit below it. */
    public function staffIds(Organization $company): array
    {
        return OrganizationMembership::query()->whereIn('organization_id', $this->network->subtreeIds($company))
            ->where('status', MembershipStatus::Active)->where('membership_type', '!=', MembershipType::Portal->value)
            ->pluck('user_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    public function assign(Organization $company, string $userId, Territory $territory, User $actor): Assignment
    {
        if (! in_array($userId, $this->staffIds($company), true)) {
            throw ValidationException::withMessages(['user_id' => __('dealer_network::dealer_network.validation.not_staff')]);
        }
        if (! $territory->is_active) {
            throw DealerNetworkException::inactive($territory->code);
        }

        return $this->network->transaction($company, function () use ($company, $userId, $territory, $actor) {
            $existing = $this->network->query(Assignment::class, $company)->where('user_id', $userId)->where('territory_id', $territory->getKey())->first();
            if ($existing !== null) {
                return $existing;
            }
            $assignment = new Assignment(['organization_id' => $company->getKey(), 'user_id' => $userId, 'territory_id' => $territory->getKey(), 'assigned_by' => $actor->getKey()]);
            $assignment->save();
            $this->audit->record('dealer_network.assignment_created', $assignment, new: ['user_id' => $userId, 'territory' => $territory->code], actor: $actor, organizationId: $company->getKey());

            return $assignment;
        });
    }

    public function unassign(Organization $company, Assignment $assignment, User $actor): void
    {
        $old = ['user_id' => $assignment->user_id, 'territory_id' => $assignment->territory_id];
        $assignment->delete();
        $this->audit->record('dealer_network.assignment_removed', $assignment, old: $old, actor: $actor, organizationId: $company->getKey());
    }
}
