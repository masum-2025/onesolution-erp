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
 * Local-only demo knitwear factory (SHOW-5d): "Demo Garments", a garments company in the demo group with
 * the garments package, its merchandising, production, commercial, store and accounts people, then two
 * months of its work up to the day it runs (DemoGarmentsDays). It only adds: it stops when the company exists.
 * Logins (local only): garments.owner@, .merchandiser@, .production@, .commercial@, .store@, .qc@, .hr@ and
 * .accounts@demo.test, password DemoHealthSeeder::PASSWORD.
 */
class DemoGarmentsSeeder extends Seeder
{
    // The company, its people and their roles are made as for the health demos.
    use BuildsDemoHealthCompany;

    public const NAME = 'Demo Garments';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo garments skipped: run the demo hierarchy first.');

            return;
        }
        if (Organization::query()->where('parent_id', $group->id)->get()->contains(fn (Organization $org) => $org->name === self::NAME)) {
            $this->command?->warn('Demo garments skipped: it is there already.');

            return;
        }

        mt_srand(20261213);
        $now = CarbonImmutable::now('UTC');
        $clock = Carbon::getTestNow();
        try {
            Carbon::setTestNow($now->subDays(DemoGarmentsDays::DAYS + 1)->setTime(1, 0));
            $this->openCompany($group, ['en' => self::NAME, 'bn' => 'ডেমো গার্মেন্টস'], 'garments', 'Garments Owner', 'garments.owner@demo.test', [
                ['Sadia Merchandiser', 'garments.merchandiser@demo.test', ['merchandiser']],
                ['Rezaul Production', 'garments.production@demo.test', ['production_manager']],
                ['Mamun Commercial', 'garments.commercial@demo.test', ['commercial_officer']],
                ['Kabir Store', 'garments.store@demo.test', ['store_keeper']],
                ['Shirin Quality', 'garments.qc@demo.test', ['qc_inspector']],
                ['Hasan HR', 'garments.hr@demo.test', ['hr_officer']],
                ['Nipa Accounts', 'garments.accounts@demo.test', ['accountant']],
            ], 'factory');
            app(DemoGarmentsDays::class)->run($this->company, $this->people, $now);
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
