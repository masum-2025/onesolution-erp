<?php

namespace Modules\FixedAssets\Console;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Console\Command;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Services\Depreciation;
use Throwable;

/**
 * Monthly: last month's depreciation in every company with fixed assets on
 * and the rule fixed_assets.auto_depreciate on. Nothing while the module is
 * off. One company failing (a closed period, an unmapped account) is
 * reported and the others still run.
 */
class PostDepreciation extends Command
{
    protected $signature = 'fixed-assets:depreciate';

    protected $description = 'Post last month\'s depreciation where fixed_assets.auto_depreciate is on';

    public function handle(TenantDatabases $databases, ModuleResolver $modules, Depreciation $depreciation): int
    {
        $count = 0;
        foreach ([null, ...$databases->names()] as $database) {
            $databases->onConnection($databases->connectionFor($database), function () use ($modules, $depreciation, &$count) {
                $companies = Asset::query()->withoutGlobalScope(OrganizationScope::class)->where('status', '!=', 'disposed')->distinct()->pluck('organization_id');
                foreach (Organization::query()->whereKey($companies->all())->get() as $company) {
                    if (! $modules->isEnabled('fixed_assets', $company)) {
                        continue;
                    }
                    try {
                        $count += $depreciation->auto($company) === null ? 0 : 1;
                    } catch (Throwable $exception) {
                        $this->warn($company->displayName().': '.$exception->getMessage());
                        report($exception);
                    }
                }
            });
        }
        $this->info("Posted depreciation for {$count} company(ies).");

        return self::SUCCESS;
    }
}
