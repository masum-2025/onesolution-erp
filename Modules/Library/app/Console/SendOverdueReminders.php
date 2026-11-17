<?php

namespace Modules\Library\Console;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Console\Command;
use Modules\Library\Models\Loan;
use Modules\Library\Services\Reminders;

/**
 * Daily: late book reminders in every company with the library on (the
 * rule library.overdue_reminders decides per unit). Nothing while it is off.
 */
class SendOverdueReminders extends Command
{
    protected $signature = 'library:overdue-reminders';

    protected $description = 'Remind members about late library books (rule library.overdue_reminders)';

    public function handle(TenantDatabases $databases, ModuleResolver $modules, Reminders $reminders): int
    {
        $count = 0;
        foreach ([null, ...$databases->names()] as $database) {
            $databases->onConnection($databases->connectionFor($database), function () use ($modules, $reminders, &$count) {
                $companies = Loan::query()->withoutGlobalScope(OrganizationScope::class)->where('status', 'open')->distinct()->pluck('organization_id');
                foreach (Organization::query()->whereKey($companies->all())->get() as $company) {
                    if ($modules->isEnabled('library', $company)) {
                        $count += $reminders->send($company);
                    }
                }
            });
        }
        $this->info("Reminded {$count} loan(s).");

        return self::SUCCESS;
    }
}
