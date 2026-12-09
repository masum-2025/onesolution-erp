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
 * Local-only demo diagnostic centre (SHOW-5b): "Demo Diagnostic Centre", a diagnostic company in the
 * demo group with the diagnostic package, the 20 lab tests with prices and report parameters, four
 * referring doctors with their commission, then two weeks of its work up to the day it runs
 * (DemoDiagnosticDays). It only adds: it stops when the centre exists.
 * Logins (local only): diagnostic.owner@, diagnostic.desk@, diagnostic.lab@ and
 * diagnostic.pathologist@demo.test, password DemoHealthSeeder::PASSWORD.
 */
class DemoDiagnosticSeeder extends Seeder
{
    use BuildsDemoHealthCompany;

    public const NAME = 'Demo Diagnostic Centre';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo diagnostic centre skipped: run the demo hierarchy first.');

            return;
        }
        if (Organization::query()->where('parent_id', $group->id)->get()->contains(fn (Organization $org) => $org->name === self::NAME)) {
            $this->command?->warn('Demo diagnostic centre skipped: it is there already.');

            return;
        }

        mt_srand(20261209);
        $now = CarbonImmutable::now('UTC');
        $clock = Carbon::getTestNow();
        try {
            Carbon::setTestNow($now->subDays(DemoDiagnosticDays::DAYS)->setTime(1, 0));
            $owner = $this->openCompany($group, ['en' => self::NAME, 'bn' => 'ডেমো ডায়াগনস্টিক সেন্টার'], 'diagnostic', 'Diagnostic Owner', 'diagnostic.owner@demo.test', [
                ['Jesmin Desk', 'diagnostic.desk@demo.test', ['receptionist', 'billing_officer']],
                ['Rana Lab', 'diagnostic.lab@demo.test', ['lab_technician']],
                ['Dr. Selina Pathologist', 'diagnostic.pathologist@demo.test', ['pathologist']],
            ]);
            $this->labTests($owner);
            app(DemoDiagnosticDays::class)->run($this->company, $this->people, $now);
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
