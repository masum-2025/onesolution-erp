<?php

namespace App\Platform\Sites;

use App\Platform\Sites\Contracts\OrganizationWebsite;
use App\Platform\Tenancy\Enums\OrganizationStatus;
use App\Platform\Tenancy\Models\Organization;

/** The public websites of clients, whichever module makes them (SHOW-5a). */
class OrganizationWebsites
{
    /** The organization's published website, from the first module that has one. */
    public function of(Organization $organization): ?string
    {
        foreach (app()->tagged(OrganizationWebsite::TAG) as $site) {
            /** @var OrganizationWebsite $site */
            if (($address = $site->address($organization)) !== null) {
                return $address;
            }
        }

        return null;
    }

    /**
     * The website a guest sees first on a client's own address: the one published website in
     * the client's tree. None, or several (no way to know which), means the sign-in page.
     */
    public function forClient(Organization $root): ?string
    {
        $addresses = Organization::query()
            ->where('root_id', $root->getKey())->where('status', OrganizationStatus::Active)
            ->whereIn('id', SiteAddress::query()->select('organization_id'))
            ->get()->map(fn (Organization $organization) => $this->of($organization))->filter()->unique();

        return $addresses->count() === 1 ? $addresses->first() : null;
    }
}
