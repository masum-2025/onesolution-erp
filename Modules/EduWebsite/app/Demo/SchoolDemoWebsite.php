<?php

namespace Modules\EduWebsite\Demo;

use App\Platform\Demo\Contracts\DemoWebsite;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\EduWebsite\Models\Site;
use Modules\EduWebsite\Services\Sites;

/**
 * A demo school's public website for "/demo/{product}" (RELEASE-2): the published
 * site at "/s/{slug}" on the app's own address, so it opens on any install
 * (localhost, one domain, a folder) without a sites domain or DNS.
 */
class SchoolDemoWebsite implements DemoWebsite
{
    public function __construct(private Sites $sites, private ModuleResolver $modules) {}

    public function address(Organization $organization): ?string
    {
        if (! $this->modules->isEnabled('edu_website', $organization)) {
            return null;
        }
        $site = $this->sites->of($organization);

        return $site !== null && $site->status === Site::PUBLISHED ? url('/s/'.$site->slug) : null;
    }
}
