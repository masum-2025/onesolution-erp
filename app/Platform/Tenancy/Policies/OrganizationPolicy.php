<?php

namespace App\Platform\Tenancy\Policies;

use App\Models\User;
use App\Platform\Access\AccessResolver;
use App\Platform\Access\RefusedPermission;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\Response;

/**
 * Visibility is enforced by the lookup (Organization::visibleTo). On top of
 * it: owners and staff read the structure (portal users never do), and every
 * change needs a permission that reaches the target (AccessResolver).
 */
class OrganizationPolicy
{
    public function __construct(private CurrentContext $context, private AccessResolver $access) {}

    public function viewAny(User $user): Response
    {
        return $this->allowIf($this->isActingUser($user) && ! $this->access->isPortal());
    }

    public function view(User $user, Organization $organization): Response
    {
        return $this->viewAny($user);
    }

    public function create(User $user, Organization $parent): Response
    {
        return $this->permits($user, 'organizations.manage', $parent);
    }

    public function update(User $user, Organization $organization): Response
    {
        return $this->permits($user, 'organizations.manage', $organization);
    }

    public function move(User $user, Organization $organization, ?Organization $newParent = null): Response
    {
        $from = $this->permits($user, 'organizations.move', $organization);

        return $from->denied() || $newParent === null ? $from : $this->permits($user, 'organizations.move', $newParent);
    }

    public function manageMembers(User $user, Organization $organization): Response
    {
        return $this->permits($user, 'members.manage', $organization);
    }

    /**
     * Making someone an owner, or changing an owner's membership, is for owners only.
     */
    public function manageOwnership(User $user, Organization $organization): Response
    {
        $members = $this->permits($user, 'members.manage', $organization);

        return $members->denied() ? $members : $this->allowIf($this->access->isOwner());
    }

    public function manageRoles(User $user, Organization $organization): Response
    {
        return $this->permits($user, 'roles.manage', $organization);
    }

    /**
     * Seeing roles and permissions: needed to define roles or to give them.
     */
    public function viewRoles(User $user, Organization $organization): Response
    {
        return $this->permits($user, ['roles.manage', 'members.manage'], $organization);
    }

    /**
     * @param  string|list<string>  $permissions  any one of them is enough
     */
    private function permits(User $user, string|array $permissions, Organization $organization): Response
    {
        if (! $this->isActingUser($user)) {
            return $this->allowIf(false);
        }

        foreach ((array) $permissions as $permission) {
            if ($this->access->allows($permission, $organization)) {
                return Response::allow();
            }
        }

        return new RefusedPermission((array) $permissions, $organization);
    }

    private function isActingUser(User $user): bool
    {
        return $this->context->hasOrganization() && $this->context->user()?->is($user) === true;
    }

    private function allowIf(bool $allowed): Response
    {
        return $allowed ? Response::allow() : Response::deny(__('tenancy.errors.forbidden'));
    }
}
