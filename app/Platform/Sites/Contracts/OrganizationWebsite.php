<?php

namespace App\Platform\Sites\Contracts;

use App\Platform\Tenancy\Models\Organization;

/**
 * A module that gives organizations a public website (EduWebsite today; a
 * hospital or shop website later) tells the platform where it is: for a
 * client's own address ("/" before signing in) and the product demos.
 * Its site has a SiteAddress. Implementations are tagged "organization.websites".
 */
interface OrganizationWebsite
{
    public const TAG = 'organization.websites';

    /** The full address of the organization's published website, or null (none, not published, module off). */
    public function address(Organization $organization): ?string;
}
