<?php

use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccessSeeder;
use Database\Seeders\DemoEducationSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Modules\Education\Models\Student;
use Modules\Education\Services\Education;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\Result;
use Modules\EducationFees\Models\Bill;
use Modules\EducationFees\Models\Posting;
use Modules\EducationFees\Models\Receipt;
use Modules\Library\Models\Loan;
use Modules\Notices\Models\Notice;
use Modules\StudentAttendance\Models\Sheet;
use Modules\Timetable\Models\Slot;
use Modules\Timetable\Models\Timetable;

/*
 * SHOW-5a-2: the demo school's data, made through the modules' own services on
 * any day of the year; run twice it adds nothing; nothing leaves the platform.
 */

it('fills the demo school with a term of data, once, on any day of the year', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class, DemoAccessSeeder::class]);
    $this->seed(DemoEducationSeeder::class);

    $school = Organization::query()->where('sector_key', 'school')->sole();
    $rows = fn (string $model) => app(Education::class)->query($model, $school);
    expect($rows(Student::class)->count())->toBe(60)
        ->and($rows(Timetable::class)->where('status', 'published')->count())->toBe(3)
        ->and($rows(Slot::class)->count())->toBe(90)
        ->and($rows(Sheet::class)->count())->toBeGreaterThanOrEqual(30)
        ->and($rows(Bill::class)->count())->toBe(120)
        // Of every ten students: eight paid last month in full, five of them this month too.
        ->and($rows(Bill::class)->where('status', 'paid')->count())->toBe(78)
        ->and($rows(Bill::class)->where('status', 'open')->count())->toBe(42)
        // Every bill and receipt is in the books.
        ->and($rows(Posting::class)->distinct()->pluck('status')->all())->toBe(['posted'])
        ->and($rows(Exam::class)->sole()->status)->toBe('published')
        ->and($rows(Result::class)->where('status', 'published')->count())->toBe(60)
        ->and($rows(Loan::class)->where('status', 'open')->count())->toBe(8)
        ->and($rows(Notice::class)->where('status', Notice::SENT)->count())->toBe(3)
        ->and(NotificationDelivery::query()->count())->toBe(0);

    $receipts = $rows(Receipt::class)->count();
    $this->seed(DemoEducationSeeder::class);
    expect($rows(Student::class)->count())->toBe(60)->and($rows(Receipt::class)->count())->toBe($receipts);
})->with(['the first day of a year' => '2027-01-01 06:00:00', 'the first fees before the fiscal year' => '2026-07-31 06:00:00']);

it('never sends a message for a demo company', function () {
    $w = tenancyWorld();
    $owner = createMember($w->c1);
    $values = ['organization' => 'C1', 'title' => 'T', 'body' => 'B'];
    $send = fn () => app(Notifier::class)->notifyContacts('notices.notice', [['name' => 'A', 'email' => 'a@example.com']], $values, $w->partnerA, $w->c1->fresh(), ['mail']);
    expect($send())->toHaveCount(1);

    $w->g1->forceFill(['is_demo' => true])->save();

    expect($send())->toBe([])
        ->and(app(Notifier::class)->notify('notices.notice', [$owner], $values, $w->partnerA, $w->c1->fresh()))->toBe([]);
});
