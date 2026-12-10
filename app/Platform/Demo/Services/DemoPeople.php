<?php

namespace App\Platform\Demo\Services;

use App\Platform\Access\Models\Role;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Models\DemoPerson;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Collection;

/**
 * Whom a demo can be seen as (SHOW-5h): besides the owner (the demo's visitor), one person for every role in the
 * demo company (a teacher, an accountant, a dealer in the portal…), picked from the demo
 * data's own read-only people. Which roles there are is data (the seeders' role
 * templates), never code: a new sector's demo brings its own.
 */
class DemoPeople
{
    /** Buttons shown at once on the demo page; the rest open under "More". */
    public const AT_ONCE = 6;

    /**
     * Picks the people of a demo that has none yet (run again, it changes nothing).
     * The group demo ("all") has only its visitor: its companies have their own demos.
     *
     * @return Collection<int, DemoPerson>
     */
    public function pick(Demo $demo): Collection
    {
        if ($demo->product === Demos::ALL || DemoPerson::query()->where('demo_id', $demo->getKey())->exists()) {
            return $this->of($demo, all: true);
        }

        $memberships = OrganizationMembership::query()->with(['roles' => fn ($query) => $query->orderBy('key')])
            ->whereIn('organization_id', Organization::query()->subtreeOf($demo->organization)->select('id'))
            ->where('status', MembershipStatus::Active)->where('user_id', '!=', $demo->user_id)
            // Only the demo data's own people: read-only, with an address nobody can own.
            ->whereHas('user', fn ($query) => $query->where('is_demo', true)->where('email', 'like', '%@demo.test'))
            ->orderBy('created_at')->orderBy('id')->get();

        $picked = [];
        foreach ($memberships as $membership) {
            // The owner's view is the demo's own visitor (the first button).
            if ($membership->membership_type === MembershipType::Owner) {
                continue;
            }
            $role = $membership->roles->first();
            $kind = $membership->membership_type === MembershipType::Portal ? DemoPerson::PORTAL : DemoPerson::STAFF;
            // A staff member without a role shows nothing of its own.
            if ($kind === DemoPerson::STAFF && $role === null) {
                continue;
            }
            $picked[$kind.':'.($role === null ? '' : $this->roleKey($role))] ??= ['membership' => $membership, 'role' => $role, 'kind' => $kind];
        }

        // The staff as the demo data brought them in, the portal last.
        $order = [DemoPerson::STAFF => 0, DemoPerson::PORTAL => 1];
        $rows = collect($picked)->values()->sortBy(fn (array $one, int $index) => $order[$one['kind']] * 10000 + $index)->values();
        $rows->each(fn (array $one, int $index) => DemoPerson::create([
            'demo_id' => $demo->getKey(), 'membership_id' => $one['membership']->getKey(), 'role_id' => $one['role']?->getKey(),
            'kind' => $one['kind'], 'sort_order' => $index,
        ]));

        return $this->of($demo, all: true);
    }

    /**
     * @return Collection<int, DemoPerson> The people shown on the demo page, in order.
     */
    public function of(Demo $demo, bool $all = false): Collection
    {
        return DemoPerson::query()->with(['role', 'membership.organization'])->where('demo_id', $demo->getKey())
            ->when(! $all, fn ($query) => $query->where('is_shown', true))
            ->orderBy('sort_order')->get();
    }

    /**
     * One of the people of this demo, still one of the demo data's own read-only people; else null.
     * Never anyone else: a visitor can only pick from this list.
     */
    public function find(Demo $demo, string $id): ?DemoPerson
    {
        $person = DemoPerson::query()->with('membership.user')->where('demo_id', $demo->getKey())->where('is_shown', true)->whereKey($id)->first();
        $membership = $person?->membership;
        $user = $membership?->user;

        return $user !== null && $membership->status === MembershipStatus::Active && $user->is_demo && str_ends_with($user->email, '@demo.test') ? $person : null;
    }

    /** The same role in every company (a role template), else the company's own key. */
    private function roleKey(Role $role): string
    {
        return (string) ($role->template_key ?? $role->key);
    }
}
