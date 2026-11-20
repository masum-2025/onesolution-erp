<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Who may make and pack packing lists at a unit: factory_erp.pack; when
 * rule factory_erp.pack_needs_own_permission is off (small factories
 * where one person does both), factory_erp.produce too.
 */
class PackAccess
{
    public function __construct(private RuleResolver $rules, private RuleContextFactory $contexts) {}

    public function allows(Organization $unit, ?User $user = null): bool
    {
        $gate = $user === null ? Gate::getFacadeRoot() : Gate::forUser($user);
        if ($gate->allows('factory_erp.pack', $unit)) {
            return true;
        }

        return ! (bool) $this->rules->get('factory_erp.pack_needs_own_permission', $this->contexts->forOrganization($unit)) && $gate->allows('factory_erp.produce', $unit);
    }

    public function authorize(Organization $unit): void
    {
        if (! $this->allows($unit)) {
            // Same check the gate does, so the message and status match other refusals.
            Gate::authorize('factory_erp.pack', $unit);

            throw new AuthorizationException;
        }
    }
}
