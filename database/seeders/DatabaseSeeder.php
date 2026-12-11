<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** What every install needs (the installer runs the same list). */
    public const BASE = [HousePartnerSeeder::class, RulesSeeder::class, CountriesSeeder::class, AccessSeeder::class, PackagingSeeder::class, BillingSeeder::class, LegalSeeder::class];

    /** Local demo data; DemoHouseSeeder adds the demo owner login. */
    public const DEMO = [DemoHierarchySeeder::class, DemoModulesSeeder::class, DemoAccessSeeder::class, DemoEducationSeeder::class, DemoPartnerSeeder::class, DemoHouseSeeder::class, DemoIdentitySeeder::class, DemoStockSeeder::class, DemoCrmSeeder::class, DemoHealthSeeder::class, DemoDiagnosticSeeder::class, DemoPharmacySeeder::class, DemoDistributionSeeder::class, DemoMotorsSeeder::class, DemoGarmentsSeeder::class, DemoFactorySeeder::class];

    /**
     * Seed the application's database.
     *
     * Model events stay on: ULIDs, tree guards and audit entries rely on them.
     */
    public function run(): void
    {
        $this->call(self::BASE);

        if (app()->environment('local')) {
            $this->call(self::DEMO);
        }
    }
}
