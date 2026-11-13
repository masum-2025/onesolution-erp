<?php

namespace Modules\Notices\Console;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Notices\Jobs\SendNotice;
use Modules\Notices\Models\Notice;
use Modules\Notices\Services\Notices;

/**
 * Every minute: scheduled notices whose time has come (their own time or
 * the end of quiet hours) are sent, where the module is on. Each moves to
 * "sending" once, so a second run sends nothing twice.
 */
class SendScheduledNotices extends Command
{
    protected $signature = 'notices:send-due';

    protected $description = 'Send the scheduled notices whose time has come.';

    public function handle(TenantDatabases $databases, ModuleResolver $modules, Notices $notices): int
    {
        $count = 0;
        foreach ([null, ...$databases->names()] as $database) {
            $databases->onConnection($databases->connectionFor($database), function () use ($modules, $notices, &$count) {
                $companies = Notice::query()->withoutGlobalScope(OrganizationScope::class)->where('status', Notice::SCHEDULED)
                    ->where('send_at', '<=', CarbonImmutable::now())->distinct()->pluck('organization_id');
                foreach (Organization::query()->whereKey($companies->all())->get() as $company) {
                    if (! $modules->isEnabled('notices', $company)) {
                        continue;
                    }
                    foreach ($notices->releaseDue($company) as $id) {
                        SendNotice::dispatch($company->getKey(), $id);
                        $count++;
                    }
                }
            });
        }
        $this->info("Sending {$count} notice(s).");

        return self::SUCCESS;
    }
}
