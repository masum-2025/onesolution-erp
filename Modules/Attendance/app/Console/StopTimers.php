<?php

namespace Modules\Attendance\Console;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Console\Command;
use Modules\Attendance\Models\Timer;
use Modules\Attendance\Services\Timers;

/**
 * Every hour: timers nobody stopped end once they ran longer than
 * attendance.timer_max_minutes, and wait for someone to say when the work
 * ended. Companies with Attendance off are skipped.
 */
class StopTimers extends Command
{
    protected $signature = 'attendance:stop-timers';

    protected $description = 'Stop attendance timers that ran longer than the rule allows.';

    public function handle(TenantDatabases $databases, ModuleResolver $modules, Timers $timers): int
    {
        $count = 0;
        foreach ([null, ...$databases->names()] as $database) {
            $databases->onConnection($databases->connectionFor($database), function () use ($modules, $timers, &$count) {
                $companies = Timer::query()->withoutGlobalScope(OrganizationScope::class)->whereNotNull('open_for')->distinct()->pluck('organization_id');
                foreach (Organization::query()->whereKey($companies->all())->get() as $company) {
                    $count += $modules->isEnabled('attendance', $company) ? $timers->stopOverdue($company) : 0;
                }
            });
        }
        $this->info("Stopped {$count} timer(s).");

        return self::SUCCESS;
    }
}
