<?php

use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoFactorySeeder;
use Database\Seeders\DemoGarmentsSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\Capa;
use Modules\FactoryErp\Models\Downtime;
use Modules\FactoryErp\Models\InlineCheck;
use Modules\FactoryErp\Models\Order as FactoryOrder;
use Modules\FactoryErp\Models\Output;
use Modules\FactoryErp\Models\PieceTicket;
use Modules\FactoryErp\Models\Realisation;
use Modules\FactoryErp\Models\Shipment;
use Modules\FactoryErp\Services\Floor;
use Modules\Attendance\Models\Punch;
use Modules\Attendance\Services\Workplace;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Merchandising\Models\Inquiry;
use Modules\Payroll\Models\Run;
use Modules\Payroll\Services\Payrolls;
use Modules\Merchandising\Models\Quotation;
use Modules\Merchandising\Models\TnaTask;
use Modules\Merchandising\Services\Merchandise;
use Modules\Procurement\Models\Order as PurchaseOrder;
use Modules\Procurement\Models\Receipt;
use Modules\Procurement\Services\Procurements;
use Modules\ProductDev\Models\CostSheet;
use Modules\ProductDev\Models\Sample;
use Modules\ProductDev\Services\Workshop;
use Modules\ProductionPlanning\Models\Plan;
use Modules\ProductionPlanning\Services\Planner;

/*
 * SHOW-5d: the demo garments factory's three months of orders, floor, export and workers, made through the modules' own services on
 * any day; nothing dated after the moment it runs; run twice it adds nothing; nothing leaves the platform.
 */

it('fills the demo garments factory with three months of orders, floor, export and workers, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class]);
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed(DemoGarmentsSeeder::class);

    $company = Organization::query()->where('sector_key', 'garments')->sole();
    $merch = fn (string $model) => app(Merchandise::class)->query($model, $company);
    $buy = fn (string $model) => app(Procurements::class)->query($model, $company);

    $floor = fn (string $model) => app(Floor::class)->query($model, $company);

    expect($floor(FactoryOrder::class)->pluck('status')->sort()->values()->all())->toBe(['confirmed', 'in_production', 'shipped'])
        ->and($merch(Inquiry::class)->pluck('status')->sort()->values()->all())->toBe(['lost', 'quoted', 'won', 'won', 'won'])
        ->and($merch(Quotation::class)->where('status', 'sent')->count())->toBe(1)
        ->and($merch(TnaTask::class)->whereNotNull('actual_on')->count())->toBeGreaterThan(3)
        ->and($merch(TnaTask::class)->whereNull('actual_on')->where('planned_on', '<', now()->toDateString())->exists())->toBeTrue()
        ->and(app(Workshop::class)->query(Sample::class, $company)->where('status', 'approved')->count())->toBe(2)
        ->and(app(Workshop::class)->query(Sample::class, $company)->where('status', 'sent')->count())->toBe(1)
        ->and(app(Workshop::class)->query(CostSheet::class, $company)->where('status', 'approved')->count())->toBe(3)
        ->and($buy(PurchaseOrder::class)->count())->toBe(3)
        ->and($buy(Receipt::class)->count())->toBe(3)
        ->and($buy(Receipt::class)->whereNotNull('bill_id')->count())->toBe(2)
        ->and(app(Planner::class)->query(Plan::class, $company)->where('status', 'firm')->count())->toBe(4)
        // SHOW-5d-1b: the earlier order shipped and paid, the polo on the lines.
        ->and($floor(Shipment::class)->where('status', 'shipped')->count())->toBe(1)
        ->and($floor(Realisation::class)->count())->toBe(1)
        ->and($floor(BackToBackLc::class)->pluck('status')->sort()->values()->all())->toBe(['accepted', 'paid'])
        ->and($floor(Capa::class)->where('status', 'open')->count())->toBe(1)
        ->and($floor(Output::class)->where('order_id', $floor(FactoryOrder::class)->where('status', 'in_production')->value('id'))->sum('good'))->toBeGreaterThan(500)
        ->and($floor(InlineCheck::class)->count())->toBeGreaterThan(5)
        ->and($floor(Downtime::class)->count())->toBe(1)
        ->and($floor(Output::class)->where('worked_on', '>', now()->addDay()->toDateString())->exists())->toBeFalse()
        // SHOW-5d-1c: the workers, their punches, piece tickets and payroll.
        ->and(count(app(EmployeeDirectory::class)->inUnits($company, [$company->id])))->toBe(28)
        ->and(app(Workplace::class)->query(Punch::class, $company)->count())->toBeGreaterThan(1000)
        ->and(app(Workplace::class)->query(Punch::class, $company)->where('punched_at', '>', now())->exists())->toBeFalse()
        ->and($floor(PieceTicket::class)->sum('amount_minor'))->toBeGreaterThan(0)
        ->and(app(Payrolls::class)->query(Run::class, $company)->orderBy('period')->pluck('status')->all())->toBe([Run::PAID, Run::PENDING])
        // Nothing after the moment it ran, nothing sent.
        ->and($merch(Inquiry::class)->where('created_at', '>', now())->exists())->toBeFalse()
        ->and($buy(Receipt::class)->where('created_at', '>', now())->exists())->toBeFalse()
        ->and(NotificationDelivery::query()->count())->toBe(0);

    // The school beside it in the demo group sees none of the factory's orders.
    $school = Organization::query()->where('sector_key', 'school')->sole();
    expect(app(Merchandise::class)->query(Inquiry::class, $school)->count())->toBe(0);

    $before = $merch(Inquiry::class)->count();
    $this->seed(DemoGarmentsSeeder::class);
    expect($merch(Inquiry::class)->count())->toBe($before);
})->with(['a weekday evening' => '2026-12-09 12:00:00', 'just into a new fiscal year' => '2027-07-03 06:00:00']);

it('fills the demo plastic factory with weeks of making and delivering, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class]);
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed(DemoFactorySeeder::class);

    $company = Organization::query()->where('sector_key', 'factory')->sole();
    $floor = fn (string $model) => app(Floor::class)->query($model, $company);

    expect($floor(FactoryOrder::class)->pluck('status')->sort()->values()->all())->toBe(['confirmed', 'in_production', 'shipped', 'shipped'])
        ->and($floor(Shipment::class)->where('status', 'shipped')->count())->toBe(3)
        ->and($floor(Shipment::class)->whereNull('invoice_id')->exists())->toBeFalse()
        ->and($floor(Output::class)->where('worked_on', '>', now()->addDay()->toDateString())->exists())->toBeFalse()
        ->and($floor(Downtime::class)->count())->toBe(1)
        ->and(count(app(EmployeeDirectory::class)->inUnits($company, [$company->id])))->toBe(18)
        ->and(app(Workplace::class)->query(Punch::class, $company)->where('punched_at', '>', now())->exists())->toBeFalse()
        ->and(app(Payrolls::class)->query(Run::class, $company)->orderBy('period')->pluck('status')->all())->toBe([Run::PAID, Run::PENDING])
        ->and(NotificationDelivery::query()->count())->toBe(0);

    $before = $floor(FactoryOrder::class)->count();
    $this->seed(DemoFactorySeeder::class);
    expect(app(Floor::class)->query(FactoryOrder::class, $company)->count())->toBe($before);
})->with(['a weekday evening' => '2026-12-09 12:00:00', 'just into a new fiscal year' => '2027-07-03 06:00:00']);
