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
 * SHOW-5a: the demo school, college, university, madrasa and coaching centre, made through the modules' own services on
 * any day of the year; run twice it adds nothing; nothing leaves the platform.
 */

it('fills the demo institutions with a term of data, once, on any day of the year', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class, DemoAccessSeeder::class]);
    $this->seed(DemoEducationSeeder::class);

    // Of every ten students eight paid last month in full, five of them this month too.
    foreach ([
        'school' => [60, 3, 90, 120, 78], 'college' => [24, 2, 60, 48, 26], 'university' => [24, 2, 40, 48, 26], 'madrasa' => [24, 2, 60, 48, 26], 'coaching' => [24, 2, 40, 48, 26],
    ] as $sector => [$students, $classes, $lessons, $bills, $paid]) {
        $company = Organization::query()->where('sector_key', $sector)->sole();
        $rows = fn (string $model) => app(Education::class)->query($model, $company);
        expect([
            $sector, $rows(Student::class)->count(), $rows(Timetable::class)->where('status', 'published')->count(), $rows(Slot::class)->count(),
            $rows(Bill::class)->count(), $rows(Bill::class)->where('status', 'paid')->count(),
        ])->toBe([$sector, $students, $classes, $lessons, $bills, $paid])
            ->and($rows(Sheet::class)->count())->toBeGreaterThanOrEqual($classes * 10)
            // A university takes attendance by lesson.
            ->and($rows(Sheet::class)->whereNotNull('period_id')->exists())->toBe($sector === 'university')
            // Every bill and receipt is in the books.
            ->and($rows(Posting::class)->distinct()->pluck('status')->all())->toBe(['posted'])
            ->and($rows(Exam::class)->sole()->status)->toBe('published')
            ->and($rows(Result::class)->where('status', 'published')->count())->toBe($students)
            ->and($rows(Loan::class)->where('status', 'open')->count())->toBe(8)
            ->and($rows(Notice::class)->where('status', Notice::SENT)->count())->toBe(3);
    }
    expect(NotificationDelivery::query()->count())->toBe(0);

    $before = [Organization::query()->count(), Student::withoutGlobalScopes()->count(), Receipt::withoutGlobalScopes()->count()];
    $this->seed(DemoEducationSeeder::class);
    expect([Organization::query()->count(), Student::withoutGlobalScopes()->count(), Receipt::withoutGlobalScopes()->count()])->toBe($before);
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
