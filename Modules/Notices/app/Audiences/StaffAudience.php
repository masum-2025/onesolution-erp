<?php

namespace Modules\Notices\Audiences;

use App\Models\User;
use App\Platform\Access\Models\Role;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Staff of a unit and the units below it (owners and staff, active; portal
 * members never): all of them, those holding some roles, or chosen people.
 * Works in every sector.
 */
class StaffAudience
{
    /**
     * Roles that can be picked from a unit: its own, those above it and below it.
     *
     * @param  list<string>  $unitIds
     * @return list<array{id: string, name: array<string, string>}>
     */
    public function roles(Organization $unit, array $unitIds): array
    {
        return Role::query()->whereIn('organization_id', [...array_map('strval', $unit->ancestorIds()), ...$unitIds])->orderBy('key')->get()
            ->map(fn (Role $role) => ['id' => (string) $role->getKey(), 'name' => $role->texts('name')])->values()->all();
    }

    /**
     * @param  list<string>  $unitIds  The unit and the units below it.
     * @param  list<string>  $roleIds  Empty: everyone.
     * @return list<array<string, mixed>>
     */
    public function staff(array $unitIds, array $roleIds): array
    {
        $memberships = DB::table('organization_user')->whereIn('organization_id', $unitIds)->where('status', MembershipStatus::Active->value)
            ->whereIn('membership_type', [MembershipType::Owner->value, MembershipType::Staff->value])
            ->when($roleIds !== [], fn ($query) => $query->whereIn('id', DB::table('membership_roles')->whereIn('role_id', $roleIds)->select('membership_id')));

        return $this->people(User::query()->whereIn('id', $memberships->select('user_id'))->orderBy('name')->get()->all(), 'staff');
    }

    /**
     * Chosen people: only active members (any kind) of the unit or below.
     *
     * @param  list<string>  $unitIds
     * @param  list<string>  $userIds
     * @return list<array<string, mixed>>
     */
    public function chosen(array $unitIds, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $members = DB::table('organization_user')->whereIn('organization_id', $unitIds)->where('status', MembershipStatus::Active->value)
            ->whereIn('user_id', $userIds)->select('user_id');

        return $this->people(User::query()->whereIn('id', $members)->orderBy('name')->get()->all(), 'person');
    }

    /** Whether every chosen person is an active member of the unit or below. */
    public function allMembers(array $unitIds, array $userIds): bool
    {
        $userIds = array_values(array_unique($userIds));

        return DB::table('organization_user')->whereIn('organization_id', $unitIds)->where('status', MembershipStatus::Active->value)
            ->whereIn('user_id', $userIds)->distinct()->count('user_id') === count($userIds);
    }

    /**
     * @param  list<User>  $users
     * @return list<array<string, mixed>>
     */
    private function people(array $users, string $kind): array
    {
        return array_map(fn (User $user) => [
            'kind' => $kind,
            'user_id' => (string) $user->getKey(),
            'name' => (string) $user->name,
            'email' => $user->email,
            // Only a verified phone gets SMS.
            'phone' => $user->phone_verified_at !== null ? $user->phone : null,
            'locale' => $user->locale,
            'subject_type' => null,
            'subject_id' => null,
            'values' => ['name' => (string) $user->name],
        ], $users);
    }
}
