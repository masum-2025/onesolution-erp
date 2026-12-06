<?php

use Carbon\CarbonImmutable;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Services\AttendanceSummary;
use Modules\Attendance\Services\SplitDayCalculator;

/*
 * ATT-5: split duty, 10:00-14:00 and 18:00-22:00 on one shift. Company C1 is
 * in Asia/Dhaka (UTC+6), weekends Friday and Saturday; today is Thursday
 * 2026-10-15, 16:00 there.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'UTC'));
    $this->w = hrmWorld($this);
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        toggles()->enable($group, 'attendance', 'Test setup');
    }
    trustedOrgRule($this->w->c1, 'attendance.weekend_days', ['fri', 'sat']);
    $this->hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view', 'hrm.manage', 'attendance.view', 'attendance.manage'], 'HR')), $this->w->c1);
    $this->api = fn (string $path) => '/api/organizations/'.$this->w->c1->id."/attendance/{$path}";
    $this->split = ['code' => 'SPLIT', 'name' => ['en' => 'Split'], 'start_minute' => 600, 'end_minute' => 840, 'second_start_minute' => 1080, 'second_end_minute' => 1320];
});

it('keeps a split shift, and refuses parts that overlap, half a part and a break', function () {
    $post = fn (array $change) => $this->asToken($this->hr)->postJson(($this->api)('shifts'), [...$this->split, ...$change]);

    $post(['second_start_minute' => 780])->assertUnprocessable()->assertJsonValidationErrors('second_start_minute');
    $post(['second_start_minute' => 840])->assertUnprocessable()->assertJsonValidationErrors('second_start_minute');
    $post(['second_end_minute' => 660])->assertUnprocessable()->assertJsonValidationErrors('second_start_minute');
    $post(['second_end_minute' => null])->assertUnprocessable()->assertJsonValidationErrors('second_end_minute');
    $post(['break_minutes' => 30])->assertUnprocessable()->assertJsonValidationErrors('break_minutes');

    $shift = $post([])->assertCreated()->json('data');
    expect($shift)->toMatchArray(['second_start_minute' => 1080, 'second_end_minute' => 1320, 'expected_minutes' => 480, 'overnight' => false]);
    // The second part may end after midnight.
    expect($post(['code' => 'LATE', 'second_end_minute' => 60])->assertCreated()->json('data'))->toMatchArray(['expected_minutes' => 660, 'overnight' => true]);

    $put = fn (array $data) => $this->asToken($this->hr)->patchJson(($this->api)("shifts/{$shift['id']}"), ['base_version' => 1, ...$data]);
    $put(['second_start_minute' => null])->assertUnprocessable();
    expect($put(['second_start_minute' => null, 'second_end_minute' => null])->assertOk()->json('data'))->toMatchArray(['second_start_minute' => null, 'expected_minutes' => 240]);
});

it('works out both parts of the day, and gives Payroll half days and absences', function () {
    $employee = hireVia($this, $this->w->token, $this->w->b1, ['full_name' => 'Rahima Akter', 'joined_on' => '2026-10-01'])->assertCreated()->json('data');
    $shift = $this->asToken($this->hr)->postJson(($this->api)('shifts'), $this->split)->assertCreated()->json('data');
    $this->asToken($this->hr)->postJson(($this->api)('rosters'), ['employee_ids' => [$employee['id']], 'shift_id' => $shift['id'], 'from' => '2026-10-01'])->assertCreated();
    $punches = [
        '2026-10-11' => ['10:00', '14:00', '18:00', '22:00'],
        '2026-10-12' => ['10:00', '14:00', '19:00', '21:30'], // an hour late, half an hour early in the evening
        '2026-10-13' => ['10:00', '14:00'],
        '2026-10-15' => ['10:00', '14:00'], // today, the evening is still to come
    ];
    foreach ($punches as $date => $times) {
        foreach ($times as $time) {
            $this->asToken($this->hr)->postJson(($this->api)('punches'), ['employee_id' => $employee['id'], 'at' => "{$date}T{$time}", 'note' => 'From the register'])->assertCreated();
        }
    }

    $days = collect($this->asToken($this->hr)->getJson(($this->api)("days?from=2026-10-11&to=2026-10-15&employee_id={$employee['id']}"))->assertOk()->json('data'))->keyBy('work_date');
    expect($days['2026-10-11'])->toMatchArray(['status' => 'present', 'worked_minutes' => 480, 'late_minutes' => 0, 'overtime_minutes' => 0])
        ->and($days['2026-10-12'])->toMatchArray(['status' => 'late', 'worked_minutes' => 390, 'late_minutes' => 60, 'early_minutes' => 30])
        ->and($days['2026-10-12']['parts'][1])->toMatchArray(['late' => 60, 'early' => 30, 'missed' => false])
        ->and($days['2026-10-13'])->toMatchArray(['status' => 'half_day', 'worked_minutes' => 240, 'early_minutes' => 0])
        ->and($days['2026-10-13']['parts'][1]['missed'])->toBeTrue()
        ->and($days['2026-10-14']['status'])->toBe('absent')
        ->and($days['2026-10-15']['status'])->toBe('present');

    $summary = app(AttendanceSummary::class)->forPeriod($this->w->c1, [$employee['id']], CarbonImmutable::parse('2026-10-11'), CarbonImmutable::parse('2026-10-14'))[$employee['id']];
    expect($summary['days'])->toMatchArray(['present' => 1, 'late' => 1, 'half_day' => 1, 'absent' => 1]);
});

it('handles missing punches, days off and leave on a split day', function () {
    $at = fn (string $time) => CarbonImmutable::parse("2026-10-12 {$time}", 'UTC');
    $shift = ['parts' => [['start' => $at('10:00'), 'end' => $at('14:00')], ['start' => $at('18:00'), 'end' => $at('22:00')]], 'expected' => 480];
    $day = fn (array $times, string $now = '23:00', ?DayStatus $off = null, ?array $leave = null) => SplitDayCalculator::day(
        $shift, $off, array_map($at, $times), $at($now), ['grace' => 10, 'half_day' => 240, 'overtime_min' => 30, 'early_grace' => 10], $leave,
    );

    // In at ten, out at ten, nothing between: the gap is not paid and someone has to look.
    expect($day(['10:00', '22:00']))->toMatchArray(['status' => DayStatus::Incomplete, 'worked_minutes' => 0, 'late_minutes' => 0, 'overtime_minutes' => 0]);
    expect($day(['18:00', '22:00'])['status'])->toBe(DayStatus::HalfDay);
    // Only a morning punch, evening missed: the missed part decides.
    expect($day(['10:00'])['status'])->toBe(DayStatus::HalfDay);
    expect($day(['10:00', '14:00', '18:00', '22:45']))->toMatchArray(['status' => DayStatus::Present, 'overtime_minutes' => 45]);

    // While the day runs: the last out is empty only while they are in.
    expect($day([], '15:00')['status'])->toBe(DayStatus::Pending)
        ->and($day(['10:00'], '11:00'))->toMatchArray(['status' => DayStatus::Present, 'last_out_at' => null])
        ->and($day(['10:00', '14:00', '18:00'], '19:00'))->toMatchArray(['status' => DayStatus::Present, 'last_out_at' => null]);

    // A day off: over time, and never the hours between.
    expect($day(['10:00', '14:00', '18:00', '22:00'], off: DayStatus::Holiday))->toMatchArray(['status' => DayStatus::Holiday, 'overtime_minutes' => 480])
        ->and($day(['10:00', '22:00'], off: DayStatus::Holiday)['overtime_minutes'])->toBe(480)
        ->and($day([], off: DayStatus::Weekend)['overtime_minutes'])->toBe(0);

    // Leave: the whole day, or one part of it.
    $half = ['paid' => true, 'half' => true];
    expect($day([], leave: ['paid' => false, 'half' => false]))->toMatchArray(['status' => DayStatus::UnpaidLeave, 'leave' => 'unpaid'])
        ->and($day(['18:00', '22:00'], leave: $half))->toMatchArray(['status' => DayStatus::Present, 'leave' => 'paid_half', 'overtime_minutes' => 0])
        ->and($day([], leave: $half)['status'])->toBe(DayStatus::HalfDay);
});
