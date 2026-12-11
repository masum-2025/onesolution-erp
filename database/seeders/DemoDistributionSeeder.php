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
 * Local-only demo distributor (SHOW-5c-1): "Demo Distribution", an FMCG distribution company in the
 * demo group with the distribution package, its sales and depot people and three SRs, then a month of
 * its work up to the day it runs (DemoDistributionDays). It only adds: it stops when the company exists.
 * Logins (local only): distribution.owner@, .manager@, .officer@, .marketing@, .depot@, .credit@,
 * .accounts@ and distribution.sr1@ to sr3@demo.test, password DemoHealthSeeder::PASSWORD.
 */
class DemoDistributionSeeder extends Seeder
{
    // The company, its people and their roles are made as for the health demos.
    use BuildsDemoHealthCompany;

    public const NAME = 'Demo Distribution';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo distribution skipped: run the demo hierarchy first.');

            return;
        }
        if (Organization::query()->where('parent_id', $group->id)->get()->contains(fn (Organization $org) => $org->name === self::NAME)) {
            $this->command?->warn('Demo distribution skipped: it is there already.');

            return;
        }

        mt_srand(20261211);
        $now = CarbonImmutable::now('UTC');
        $clock = Carbon::getTestNow();
        try {
            Carbon::setTestNow($now->subDays(DemoDistributionDays::DAYS + 1)->setTime(1, 0));
            $this->openCompany($group, ['en' => self::NAME, 'bn' => 'ডেমো ডিস্ট্রিবিউশন'], 'distribution', 'Distribution Owner', 'distribution.owner@demo.test', [
                ['Kamrul Manager', 'distribution.manager@demo.test', ['distribution_manager']],
                ['Shafiq Officer', 'distribution.officer@demo.test', ['territory_officer']],
                ['Lima Marketing', 'distribution.marketing@demo.test', ['trade_marketing_manager']],
                ['Babul Depot', 'distribution.depot@demo.test', ['depot_keeper', 'store_keeper']],
                ['Nasima Credit', 'distribution.credit@demo.test', ['credit_controller']],
                ['Rubel Accounts', 'distribution.accounts@demo.test', ['accountant']],
                ['Masum SR', 'distribution.sr1@demo.test', ['field_sales_rep']],
                ['Jewel SR', 'distribution.sr2@demo.test', ['field_sales_rep']],
                ['Sumon SR', 'distribution.sr3@demo.test', ['field_sales_rep']],
            ], 'retail');
            app(DemoDistributionDays::class)->run($this->company, $this->people, $now);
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
