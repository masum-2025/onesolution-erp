<?php

namespace Database\Seeders;

use App\Platform\Packaging\Actions\ApplySectorPackage;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Database\Seeder;

/**
 * Local-only: puts the demo group on the "enterprise" plan (one company per sector: a multi-sector group, SHOW-5c) and gives the demo
 * school its sector package (modules, settings, roles), as onboarding does.
 */
class DemoModulesSeeder extends Seeder
{
    public function run(ApplySectorPackage $apply): void
    {
        $partner = Partner::query()->where('is_house', true)->firstOrFail();

        // Only the demo group and its school, never a real client of the platform.
        $group = DemoHierarchySeeder::group($partner);
        $company = $group === null ? null : Organization::query()->where('parent_id', $group->id)->where('type', OrganizationType::Company)->orderBy('created_at')->first();

        if ($group === null || $company === null) {
            return;
        }

        $group->forceFill(['plan_key' => 'enterprise'])->save();
        $apply->handle($company->fresh());
    }
}
