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
 * Local-only demo plastic moulding factory (SHOW-5d-2): "Demo Factory", a factory company in the demo group
 * with the factory package, its production, store, quality, HR and accounts people, then its weeks of work
 * up to the day it runs (DemoFactoryDays). It only adds: it stops when the company exists. The garments and
 * factory demos are in the same sector group, so each demo page links the other.
 * Logins (local only): factory.owner@, .production@, .store@, .qc@, .hr@ and .accounts@demo.test,
 * password DemoHealthSeeder::PASSWORD.
 */
class DemoFactorySeeder extends Seeder
{
    // The company, its people and their roles are made as for the health demos.
    use BuildsDemoHealthCompany;

    public const NAME = 'Demo Factory';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo factory skipped: run the demo hierarchy first.');

            return;
        }
        if (Organization::query()->where('parent_id', $group->id)->get()->contains(fn (Organization $org) => $org->name === self::NAME)) {
            $this->command?->warn('Demo factory skipped: it is there already.');

            return;
        }

        mt_srand(20261214);
        $now = CarbonImmutable::now('UTC');
        $clock = Carbon::getTestNow();
        try {
            Carbon::setTestNow($now->subDays(DemoFactoryDays::DAYS + 1)->setTime(1, 0));
            $this->openCompany($group, ['en' => self::NAME, 'bn' => 'ডেমো ফ্যাক্টরি'], 'factory', 'Factory Owner', 'factory.owner@demo.test', [
                ['Jahid Production', 'factory.production@demo.test', ['production_manager']],
                ['Rana Store', 'factory.store@demo.test', ['store_keeper']],
                ['Liza Quality', 'factory.qc@demo.test', ['qc_inspector']],
                ['Mitu HR', 'factory.hr@demo.test', ['hr_officer']],
                ['Arif Accounts', 'factory.accounts@demo.test', ['accountant']],
            ], 'factory');
            app(DemoFactoryDays::class)->run($this->company, $this->people, $now);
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
