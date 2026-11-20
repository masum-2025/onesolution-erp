<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Who does the commercial (export) work at a unit: back-to-back L/Cs,
 * amendments, permits and later documents and realisation: factory_erp.commercial;
 * when rule factory_erp.commercial_needs_own_permission is off, factory_erp.merchandise too.
 */
class CommercialAccess
{
    public function __construct(private RuleResolver $rules, private RuleContextFactory $contexts) {}

    public function allows(Organization $unit, ?User $user = null): bool
    {
        $gate = $user === null ? Gate::getFacadeRoot() : Gate::forUser($user);
        if ($gate->allows('factory_erp.commercial', $unit)) {
            return true;
        }

        return ! (bool) $this->rules->get('factory_erp.commercial_needs_own_permission', $this->contexts->forOrganization($unit)) && $gate->allows('factory_erp.merchandise', $unit);
    }

    public function authorize(Organization $unit): void
    {
        if (! $this->allows($unit)) {
            // Same check the gate does, so the message and status match other refusals.
            Gate::authorize('factory_erp.commercial', $unit);

            throw new AuthorizationException;
        }
    }
}
