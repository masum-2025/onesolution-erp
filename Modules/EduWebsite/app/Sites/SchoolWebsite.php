<?php

namespace Modules\EduWebsite\Sites;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Sites\Contracts\OrganizationWebsite;
use App\Platform\Sites\SiteAddress;
use App\Platform\Tenancy\Models\Organization;
use Modules\EduWebsite\Models\Site;
use Modules\EduWebsite\Services\Sites;

/**
 * Where a school's published website is: its own proven domain, else "/s/{slug}"
 * on the address being visited, so it opens on any install (localhost, one
 * domain, a client's domain) without a sites domain or DNS.
 */
class SchoolWebsite implements OrganizationWebsite
{
    public function __construct(private Sites $sites, private ModuleResolver $modules) {}

    public function address(Organization $organization): ?string
    {
        if (! $this->modules->isEnabled(Sites::MODULE, $organization)) {
            return null;
        }
        $site = $this->sites->of($organization);
        if ($site === null || $site->status !== Site::PUBLISHED) {
            return null;
        }
        $domain = SiteAddress::query()->where('organization_id', $organization->getKey())->where('module', Sites::MODULE)
            ->whereNotNull('domain_verified_at')->value('domain');

        return $domain === null ? url('/s/'.$site->slug) : 'https://'.$domain;
    }
}
