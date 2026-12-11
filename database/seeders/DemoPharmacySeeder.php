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
 * Local-only demo pharmacy (SHOW-5b): "Demo Pharmacy", a pharmacy company in the demo group with the
 * pharmacy package and the 100 medicines, then a month of its work up to the day it runs
 * (DemoPharmacyDays). It only adds: it stops when the pharmacy exists.
 * Logins (local only): pharmacy.owner@, pharmacy.seller@ and pharmacy.store@demo.test,
 * password DemoHealthSeeder::PASSWORD.
 */
class DemoPharmacySeeder extends Seeder
{
    use BuildsDemoHealthCompany;

    public const NAME = 'Demo Pharmacy';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo pharmacy skipped: run the demo hierarchy first.');

            return;
        }
        if (Organization::query()->where('parent_id', $group->id)->get()->contains(fn (Organization $org) => $org->name === self::NAME)) {
            $this->command?->warn('Demo pharmacy skipped: it is there already.');

            return;
        }

        mt_srand(20261210);
        $now = CarbonImmutable::now('UTC');
        $clock = Carbon::getTestNow();
        try {
            Carbon::setTestNow($now->subDays(DemoPharmacyDays::DAYS)->setTime(1, 0));
            $owner = $this->openCompany($group, ['en' => self::NAME, 'bn' => 'ডেমো ফার্মেসি'], 'pharmacy', 'Pharmacy Owner', 'pharmacy.owner@demo.test', [
                ['Sohag Seller', 'pharmacy.seller@demo.test', ['pharmacist', 'cashier']],
                ['Moni Store', 'pharmacy.store@demo.test', ['store_keeper']],
            ]);
            $this->medicines($owner);
            app(DemoPharmacyDays::class)->run($this->company, $this->people, $now);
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
