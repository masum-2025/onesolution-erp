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
 * Local-only demo of the general package (SHOW-5e-1): "Demo Consultancy", an IT and consulting firm in the
 * demo group ("Any business" on the website), with its manager, HR, accounts, sales and project people, then
 * its weeks of work up to the day it runs (DemoGeneralDays). It only adds: it stops when the company exists.
 * Logins (local only): general.owner@, .manager@, .hr@, .accounts@, .sales@, .dev1@, .dev2@ and .design@demo.test,
 * password DemoHealthSeeder::PASSWORD.
 */
class DemoGeneralSeeder extends Seeder
{
    // The company, its people and their roles are made as for the health demos.
    use BuildsDemoHealthCompany;

    public const NAME = 'Demo Consultancy';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo consultancy skipped: run the demo hierarchy first.');

            return;
        }
        if (Organization::query()->where('parent_id', $group->id)->get()->contains(fn (Organization $org) => $org->name === self::NAME)) {
            $this->command?->warn('Demo consultancy skipped: it is there already.');

            return;
        }

        mt_srand(20261215);
        $now = CarbonImmutable::now('UTC');
        $clock = Carbon::getTestNow();
        try {
            Carbon::setTestNow($now->subDays(DemoGeneralDays::DAYS + 1)->setTime(1, 0));
            $this->openCompany($group, ['en' => self::NAME, 'bn' => 'ডেমো কনসালটেন্সি'], 'general', 'Consultancy Owner', 'general.owner@demo.test', [
                ['Tanzil Manager', 'general.manager@demo.test', ['manager', 'sales_manager']],
                ['Mitu HR', 'general.hr@demo.test', ['hr_officer']],
                ['Arif Accounts', 'general.accounts@demo.test', ['accountant']],
                ['Shuvo Sales', 'general.sales@demo.test', ['sales_person']],
                ['Nadia Developer', 'general.dev1@demo.test', ['staff']],
                ['Rakib Developer', 'general.dev2@demo.test', ['staff']],
                ['Sadia Designer', 'general.design@demo.test', ['staff']],
            ], 'general');
            app(DemoGeneralDays::class)->run($this->company, $this->people, $now);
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
