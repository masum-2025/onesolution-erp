<?php

namespace Modules\DealerSales\Console;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\DealerSales\Services\HealthScores;

/**
 * DL-3a-2, each night: every trading dealer of every company that sells to
 * dealers gets today's health score (warnings and auto holds by rule).
 * Companies where Dealer sales is off are skipped. Safe to run again the
 * same day (one score per dealer and day).
 */
class ScoreDealerHealth extends Command
{
    protected $signature = 'dealer-sales:score-health {--company=* : only these companies (ULIDs)}';

    protected $description = 'Work out today\'s dealer health scores (early warning and auto credit hold)';

    public function handle(TenantDatabases $databases, ModuleResolver $modules, HealthScores $health): int
    {
        $ids = [];
        foreach ([null, ...$databases->names()] as $database) {
            $connection = DB::connection($databases->connectionFor($database));
            foreach (['ds_orders', 'ds_credit_profiles', 'ds_collections'] as $table) {
                if ($connection->getSchemaBuilder()->hasTable($table)) {
                    foreach ($connection->table($table)->distinct()->pluck('organization_id') as $id) {
                        $ids[(string) $id] = true;
                    }
                }
            }
        }
        if ($this->option('company') !== []) {
            $ids = array_intersect_key($ids, array_flip((array) $this->option('company')));
        }

        $totals = ['scored' => 0, 'warned' => 0, 'held' => 0];
        foreach (Organization::query()->whereKey(array_keys($ids))->orderBy('id')->get() as $company) {
            if (! $modules->isEnabled('dealer_sales', $company)) {
                continue;
            }
            $done = $health->scoreCompany($company);
            foreach ($done as $key => $count) {
                $totals[$key] += $count;
            }
            $this->line("{$company->displayName()}: {$done['scored']} scored, {$done['warned']} warned, {$done['held']} put on hold.");
        }
        $this->info("Scored {$totals['scored']} dealer(s); {$totals['warned']} warned, {$totals['held']} put on hold.");

        return self::SUCCESS;
    }
}
