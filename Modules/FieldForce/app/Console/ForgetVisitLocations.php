<?php

namespace Modules\FieldForce\Console;

use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Console\Command;
use Modules\FieldForce\Models\Visit;
use Modules\FieldForce\Services\Visits;

/**
 * Every night: where visits were made is forgotten once older than each
 * company's rule (field_force.location_retention_days); how far from the
 * outlet stays. Runs even where Field force is off (the points are still
 * personal data).
 */
class ForgetVisitLocations extends Command
{
    protected $signature = 'field-force:forget-locations';

    protected $description = 'Forget the points of old visits (privacy rule).';

    public function handle(TenantDatabases $databases, Visits $visits): int
    {
        $count = 0;
        foreach ([null, ...$databases->names()] as $database) {
            $databases->onConnection($databases->connectionFor($database), function () use ($visits, &$count) {
                $companies = Visit::query()->withoutGlobalScope(OrganizationScope::class)->whereNotNull('latitude_micro')->distinct()->pluck('organization_id');
                foreach (Organization::query()->whereKey($companies->all())->get() as $company) {
                    $count += $visits->forget($company);
                }
            });
        }
        $this->info("Forgot {$count} location(s).");

        return self::SUCCESS;
    }
}
