<?php

namespace App\Platform\Modules\Contracts;

use App\Platform\Tenancy\Models\Organization;

/**
 * Menu entries a module makes from its own data (VB-5c: one entry per
 * installed no-code app), next to the entries of its manifest. Asked only
 * while the module is on for the organization; the module checks its own
 * permissions against $held. Hiding an entry is never the protection: the
 * module's routes check the module and the permission again.
 *
 * Bound in the container under TAG.
 */
interface MenuSource
{
    public const TAG = 'modules.menu_sources';

    /** The module the entries belong to (they show only while it is on). */
    public function module(): string;

    /**
     * Entries in the menu's shape: key, label, route, icon, order, section, children[{key, label, route}].
     *
     * @param  list<string>  $held  the permissions the person holds here
     * @return list<array<string, mixed>>
     */
    public function items(Organization $organization, array $held): array;
}
