<?php

namespace Modules\OnlineExam\Console;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Services\Attempts;

/**
 * Tries whose time (and grace) is over are ended and marked, so a student
 * who lost the network still gets a result. Runs in every client
 * database; skips institutions with the module off.
 */
class EndOverdueAttempts extends Command
{
    protected $signature = 'online-exam:end-overdue';

    protected $description = 'End and mark online exam tries whose time is over';

    public function handle(TenantDatabases $databases, Attempts $attempts, ModuleResolver $modules): int
    {
        $count = 0;
        foreach ([null, ...$databases->names()] as $database) {
            $companies = $databases->onConnection($databases->connectionFor($database), fn () => Attempt::query()
                ->withoutGlobalScope(OrganizationScope::class)->where('status', 'in_progress')->where('due_at', '<', CarbonImmutable::now())
                ->distinct()->pluck('organization_id')->all());
            foreach (Organization::query()->whereKey($companies)->get() as $company) {
                if ($modules->isEnabled('online_exam', $company)) {
                    $count += $attempts->endOverdue($company);
                }
            }
        }
        $this->info("Ended {$count} try(ies).");

        return self::SUCCESS;
    }
}
