<?php

namespace Database\Seeders;

use App\Platform\Access\AccessResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Local-only demo vehicle dealer (SHOW-5c-2): "Demo Motors", a motorcycle brand's distributor in the demo
 * group with the vehicle dealer package, its sales, warehouse and showroom people, then a month of its work
 * up to the day it runs (DemoMotorsDays). It only adds: it stops when the company exists.
 * Logins (local only): motors.owner@, .manager@, .officer@, .marketing@, .depot@, .credit@, .accounts@
 * and .cashier@demo.test, password DemoHealthSeeder::PASSWORD.
 */
class DemoMotorsSeeder extends Seeder
{
    // The company, its people and their roles are made as for the health demos.
    use BuildsDemoHealthCompany;

    public const NAME = 'Demo Motors';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo motors skipped: run the demo hierarchy first.');

            return;
        }
        if (Organization::query()->where('parent_id', $group->id)->get()->contains(fn (Organization $org) => $org->name === self::NAME)) {
            $this->command?->warn('Demo motors skipped: it is there already.');

            return;
        }

        mt_srand(20261212);
        $now = CarbonImmutable::now('UTC');
        $clock = Carbon::getTestNow();
        try {
            Carbon::setTestNow($now->subDays(DemoMotorsDays::DAYS + 1)->setTime(1, 0));
            $this->openCompany($group, ['en' => self::NAME, 'bn' => 'ডেমো মোটরস'], 'vehicle_dealer', 'Motors Owner', 'motors.owner@demo.test', [
                ['Tariq Manager', 'motors.manager@demo.test', ['distribution_manager']],
                ['Riaz Officer', 'motors.officer@demo.test', ['territory_officer']],
                ['Farhana Marketing', 'motors.marketing@demo.test', ['trade_marketing_manager']],
                ['Hanif Warehouse', 'motors.depot@demo.test', ['depot_keeper', 'store_keeper']],
                ['Shirin Credit', 'motors.credit@demo.test', ['credit_controller']],
                ['Mostafa Accounts', 'motors.accounts@demo.test', ['accountant']],
                ['Pavel Cashier', 'motors.cashier@demo.test', ['cashier', 'sales_person']],
            ], 'retail');
            app(DemoMotorsDays::class)->run($this->company, $this->people, $now);
        } finally {
            Carbon::setTestNow($clock);
            app(CurrentContext::class)->clear();
            app(AccessResolver::class)->forget();
        }

        foreach (array_keys($this->people) as $email) {
            $this->command?->info("Demo login: {$email} / ".DemoHealthSeeder::PASSWORD);
        }
    }
}
