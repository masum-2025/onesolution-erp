<?php

use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoGeneralSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Modules\Accounting\Enums\DocumentStatus;
use Modules\Accounting\Enums\DocumentType;
use Modules\Accounting\Models\Document;
use Modules\Accounting\Services\Books;
use Modules\Attendance\Models\Punch;
use Modules\Attendance\Services\Workplace;
use Modules\Crm\Models\Deal;
use Modules\Crm\Services\Crm;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\DepreciationRun;
use Modules\FixedAssets\Services\Place as AssetPlace;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Services\Place as LeavePlace;
use Modules\Payroll\Models\Run;
use Modules\Payroll\Services\Payrolls;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Services\Workplace as ProjectPlace;

/*
 * SHOW-5e-1: the general package's demo ("Any business"), an IT and consulting firm with three months
 * of work, made through the modules' own services, only up to the moment it runs, sending nothing.
 */

it('fills the demo consultancy with months of office work, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class]);
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed(DemoGeneralSeeder::class);

    $company = Organization::query()->where('sector_key', 'general')->sole();
    $projects = fn (string $model) => app(ProjectPlace::class)->query($model, $company, [$company->id]);
    $books = fn () => app(Books::class)->query(Document::class, $company);

    expect($projects(Project::class)->pluck('status')->sort()->values()->all())->toBe([Project::ACTIVE, Project::ACTIVE, Project::DONE, Project::PLANNED])
        ->and($projects(Task::class)->where('status', Task::BLOCKED)->count())->toBe(1)
        ->and(app(Crm::class)->query(Deal::class, $company)->count())->toBe(7)
        ->and($books()->where('type', DocumentType::Invoice->value)->count())->toBe(4)
        ->and($books()->where('type', DocumentType::Invoice->value)->where('status', DocumentStatus::Paid->value)->count())->toBe(3)
        ->and($books()->where('type', DocumentType::Bill->value)->count())->toBeGreaterThanOrEqual(6)
        ->and($books()->where('status', DocumentStatus::Draft->value)->exists())->toBeFalse()
        ->and($books()->where('issue_date', '>', now()->addDay()->toDateString())->exists())->toBeFalse()
        ->and(app(AssetPlace::class)->query(Asset::class, $company)->count())->toBe(12)
        ->and(app(AssetPlace::class)->query(Asset::class, $company)->whereNotNull('holder_type')->count())->toBe(6)
        ->and(app(AssetPlace::class)->query(DepreciationRun::class, $company)->count())->toBeGreaterThanOrEqual(2)
        ->and(count(app(EmployeeDirectory::class)->inUnits($company, [$company->id])))->toBe(11)
        ->and(app(LeavePlace::class)->query(LeaveRequest::class, $company)->where('status', 'approved')->count())->toBeGreaterThanOrEqual(3)
        ->and(app(LeavePlace::class)->query(LeaveRequest::class, $company)->where('status', 'pending')->count())->toBe(1)
        ->and(app(Workplace::class)->query(Punch::class, $company)->where('punched_at', '>', now())->exists())->toBeFalse()
        ->and(app(Payrolls::class)->query(Run::class, $company)->orderBy('period')->pluck('status')->all())->toBe([Run::PAID, Run::PENDING])
        ->and(NotificationDelivery::query()->count())->toBe(0);

    $before = $projects(Project::class)->count();
    $this->seed(DemoGeneralSeeder::class);
    expect(app(ProjectPlace::class)->query(Project::class, $company, [$company->id])->count())->toBe($before);
})->with(['a weekday evening' => '2026-12-09 12:00:00', 'just into a new fiscal year' => '2027-07-03 06:00:00']);
