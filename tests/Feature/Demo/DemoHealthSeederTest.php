<?php

use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccessSeeder;
use Database\Seeders\DemoDiagnosticSeeder;
use Database\Seeders\DemoHealthSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Database\Seeders\DemoPharmacySeeder;
use Modules\Diagnostics\Models\Commission;
use Modules\Diagnostics\Models\Order;
use Modules\Diagnostics\Models\OrderTest;
use Modules\Diagnostics\Models\Payout;
use Modules\Diagnostics\Services\DiagnosticsStore;
use Modules\Inpatient\Models\Admission;
use Modules\Inpatient\Services\InpatientStore;
use Modules\Outpatient\Models\Consultation;
use Modules\Outpatient\Models\Serial;
use Modules\Outpatient\Services\OutpatientStore;
use Modules\PatientBilling\Models\Bill;
use Modules\PatientBilling\Models\CashDay;
use Modules\PatientBilling\Services\PatientBillingStore;
use Modules\Patients\Models\Patient;
use Modules\Patients\Services\PatientsStore;
use Modules\Pharmacy\Models\Purchase;
use Modules\Pharmacy\Models\SaleLink;
use Modules\Pharmacy\Models\SupplierReturn;
use Modules\Pharmacy\Services\PharmacyStore;

/*
 * SHOW-5b: the demo hospital's, diagnostic centre's and pharmacy's two weeks of work, made through the modules' own services on any day;
 * nothing dated after the moment it runs; run twice it adds nothing; nothing leaves the platform.
 */

it('fills the demo hospital with two weeks of work, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class, DemoAccessSeeder::class]);
    // As Demos::prepare does: a public demo's tree sends nothing.
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed(DemoHealthSeeder::class);

    $hospital = Organization::query()->where('sector_key', 'hospital')->sole();
    $outdoor = fn (string $model) => app(OutpatientStore::class)->query($model, $hospital);
    $lab = app(DiagnosticsStore::class)->query(OrderTest::class, $hospital);
    $bills = fn () => app(PatientBillingStore::class)->query(Bill::class, $hospital);

    expect($outdoor(Serial::class)->where('status', Serial::DONE)->count())->toBeGreaterThan(20)
        ->and($outdoor(Consultation::class)->where('status', Consultation::FINISHED)->count())->toBe($outdoor(Serial::class)->where('status', Serial::DONE)->count())
        ->and((clone $lab)->where('status', OrderTest::VERIFIED)->count())->toBeGreaterThan(5)
        ->and((clone $lab)->where('status', OrderTest::RESULTED)->exists())->toBeTrue()
        ->and($bills()->where('status', Bill::FINAL)->count())->toBeGreaterThan(20)
        ->and($bills()->where('status', Bill::FINAL)->whereColumn('paid_minor', '<', 'total_minor')->exists())->toBeTrue()
        ->and(app(PatientBillingStore::class)->query(CashDay::class, $hospital)->where('status', '!=', CashDay::OPEN)->count())->toBe(14)
        ->and(app(PharmacyStore::class)->query(SaleLink::class, $hospital)->whereNotNull('consultation_id')->exists())->toBeTrue()
        ->and(app(PharmacyStore::class)->query(SaleLink::class, $hospital)->whereNull('consultation_id')->count())->toBeGreaterThan(30)
        ->and(app(InpatientStore::class)->query(Admission::class, $hospital)->pluck('status')->sort()->values()->all())->toBe([Admission::ADMITTED, Admission::DISCHARGED])
        // Nothing after the moment it ran, nothing sent.
        ->and($outdoor(Consultation::class)->where('finished_at', '>', now())->exists())->toBeFalse()
        ->and(app(PharmacyStore::class)->query(SaleLink::class, $hospital)->where('sold_at', '>', now())->exists())->toBeFalse()
        ->and(NotificationDelivery::query()->count())->toBe(0);

    // The school beside it in the demo group sees none of the hospital's patients.
    $school = Organization::query()->where('sector_key', 'school')->sole();
    expect(app(PatientsStore::class)->query(Patient::class, $school)->count())->toBe(0);

    $before = [$outdoor(Serial::class)->count(), $bills()->count()];
    $this->seed(DemoHealthSeeder::class);
    expect([$outdoor(Serial::class)->count(), $bills()->count()])->toBe($before);
})->with(['a weekday evening' => '2026-12-09 12:00:00', 'just into a new fiscal year' => '2027-07-03 06:00:00']);

it('fills the demo diagnostic centre and pharmacy with their work, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class]);
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed([DemoDiagnosticSeeder::class, DemoPharmacySeeder::class]);

    $centre = Organization::query()->where('sector_key', 'diagnostic')->sole();
    $lab = fn (string $model) => app(DiagnosticsStore::class)->query($model, $centre);
    expect($lab(Order::class)->where('status', 'delivered')->count())->toBeGreaterThan(40)
        ->and($lab(Order::class)->whereNotNull('referrer_id')->exists())->toBeTrue()
        ->and($lab(OrderTest::class)->where('status', OrderTest::RESULTED)->exists())->toBeTrue()
        ->and($lab(Commission::class)->exists())->toBeTrue()
        ->and($lab(Payout::class)->exists())->toBeTrue()
        ->and(app(PatientBillingStore::class)->query(CashDay::class, $centre)->where('status', '!=', CashDay::OPEN)->count())->toBe(14)
        ->and($lab(Order::class)->where('created_at', '>', now())->exists())->toBeFalse();

    $pharmacy = Organization::query()->where('sector_key', 'pharmacy')->sole();
    $sales = fn () => app(PharmacyStore::class)->query(SaleLink::class, $pharmacy);
    expect($sales()->count())->toBeGreaterThan(250)
        ->and($sales()->whereNotNull('prescriber_bmdc')->exists())->toBeTrue()
        ->and($sales()->where('sold_at', '>', now())->exists())->toBeFalse()
        ->and(app(PharmacyStore::class)->query(Purchase::class, $pharmacy)->count())->toBe(3)
        ->and(app(PharmacyStore::class)->query(SupplierReturn::class, $pharmacy)->sole()->status)->toBe('approved')
        ->and(NotificationDelivery::query()->count())->toBe(0)
        // Neither sees the other's records.
        ->and(app(PharmacyStore::class)->query(SaleLink::class, $centre)->count())->toBe(0)
        ->and(app(PatientsStore::class)->query(Patient::class, $pharmacy)->count())->toBe(0);

    $before = [Organization::query()->count(), $sales()->count(), $lab(Order::class)->count()];
    $this->seed([DemoDiagnosticSeeder::class, DemoPharmacySeeder::class]);
    expect([Organization::query()->count(), $sales()->count(), $lab(Order::class)->count()])->toBe($before);
})->with(['a weekday evening' => '2026-12-09 12:00:00', 'just into a new fiscal year' => '2027-07-03 06:00:00']);
