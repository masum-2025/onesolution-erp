<?php

namespace Modules\Education\Console;

use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Console\Command;
use Modules\Education\Models\Admission;
use Modules\Education\Services\AdmissionIntake;

/**
 * EDU-3a: online applications whose phone was never confirmed within
 * AdmissionIntake::CONFIRM_HOURS are removed, with their files. Runs in
 * every client database.
 */
class PruneUnconfirmedApplications extends Command
{
    protected $signature = 'education:prune-applications';

    protected $description = 'Remove online applications whose phone was never confirmed';

    public function handle(TenantDatabases $databases, AdmissionIntake $intake): int
    {
        $count = 0;
        foreach ([null, ...$databases->names()] as $database) {
            $companies = $databases->onConnection($databases->connectionFor($database), fn () => Admission::query()
                ->withoutGlobalScope(OrganizationScope::class)->where('source', 'online')->whereNull('confirmed_at')->distinct()->pluck('organization_id')->all());
            foreach (Organization::query()->whereKey($companies)->get() as $company) {
                $count += $intake->prune($company);
            }
        }
        $this->info("Removed {$count} unconfirmed application(s).");

        return self::SUCCESS;
    }
}
