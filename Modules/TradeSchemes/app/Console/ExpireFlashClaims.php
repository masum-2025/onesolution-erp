<?php

namespace Modules\TradeSchemes\Console;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\TradeSchemes\Services\FlashOffers;

/**
 * DL-5a-1, every hour: flash offer claims not ordered in time (rule
 * flash_claim_hold_hours) go back to their offers. Companies where Trade
 * schemes is off are skipped. Safe to run again.
 */
class ExpireFlashClaims extends Command
{
    protected $signature = 'trade-schemes:expire-flash-claims {--company=* : only these companies (ULIDs)}';

    protected $description = 'Give flash offer claims that were not ordered in time back to their offers';

    public function handle(TenantDatabases $databases, ModuleResolver $modules, FlashOffers $offers): int
    {
        $ids = [];
        foreach ([null, ...$databases->names()] as $database) {
            $connection = DB::connection($databases->connectionFor($database));
            if ($connection->getSchemaBuilder()->hasTable('ts_flash_claims')) {
                foreach ($connection->table('ts_flash_claims')->where('status', 'held')->where('hold_until', '<', now())->distinct()->pluck('organization_id') as $id) {
                    $ids[(string) $id] = true;
                }
            }
        }
        if ($this->option('company') !== []) {
            $ids = array_intersect_key($ids, array_flip((array) $this->option('company')));
        }

        $total = 0;
        foreach (Organization::query()->whereKey(array_keys($ids))->orderBy('id')->get() as $company) {
            if (! $modules->isEnabled('trade_schemes', $company)) {
                continue;
            }
            $total += $offers->expire($company);
        }
        $this->info("Released {$total} flash claim(s).");

        return self::SUCCESS;
    }
}
