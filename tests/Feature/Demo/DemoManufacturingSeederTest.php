<?php

use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoGarmentsSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Modules\FactoryErp\Models\Order as FactoryOrder;
use Modules\FactoryErp\Services\Floor;
use Modules\Merchandising\Models\Inquiry;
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
 * SHOW-5d: the demo garments factory's two months of orders, made through the modules' own services on
 * any day; nothing dated after the moment it runs; run twice it adds nothing; nothing leaves the platform.
 */

it('fills the demo garments factory with two months of orders, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class]);
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed(DemoGarmentsSeeder::class);

    $company = Organization::query()->where('sector_key', 'garments')->sole();
    $merch = fn (string $model) => app(Merchandise::class)->query($model, $company);
    $buy = fn (string $model) => app(Procurements::class)->query($model, $company);

    expect(app(Floor::class)->query(FactoryOrder::class, $company)->count())->toBe(2)
        ->and($merch(Inquiry::class)->pluck('status')->sort()->values()->all())->toBe(['lost', 'quoted', 'won', 'won'])
        ->and($merch(Quotation::class)->where('status', 'sent')->count())->toBe(1)
        ->and($merch(TnaTask::class)->whereNotNull('actual_on')->count())->toBeGreaterThan(3)
        ->and($merch(TnaTask::class)->whereNull('actual_on')->where('planned_on', '<', now()->toDateString())->exists())->toBeTrue()
        ->and(app(Workshop::class)->query(Sample::class, $company)->where('status', 'approved')->count())->toBe(2)
        ->and(app(Workshop::class)->query(Sample::class, $company)->where('status', 'sent')->count())->toBe(1)
        ->and(app(Workshop::class)->query(CostSheet::class, $company)->where('status', 'approved')->count())->toBe(2)
        ->and($buy(PurchaseOrder::class)->count())->toBe(2)
        ->and($buy(Receipt::class)->count())->toBe(2)
        ->and($buy(Receipt::class)->whereNotNull('bill_id')->count())->toBe(1)
        ->and(app(Planner::class)->query(Plan::class, $company)->where('status', 'firm')->count())->toBe(4)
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
