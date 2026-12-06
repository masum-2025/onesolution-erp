<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Notifications\Models\NotificationDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Attendance\Models\TimerMark;
use Modules\Attendance\Services\AttendanceSummary;
use Modules\Attendance\Services\Workplace;

/*
 * ATT-4: timer attendance. Company C1 is in Asia/Dhaka (UTC+6); the
 * employee works at branch B1, which uses the timer.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-12 08:00', 'Asia/Dhaka')->utc()); // Monday
    $this->w = hrmWorld($this);
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        toggles()->enable($group, 'attendance', 'Test setup');
    }
    $this->hrUser = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view', 'hrm.manage', 'attendance.view', 'attendance.manage', 'attendance.correct'], 'HR'));
    $this->user = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['attendance.punch', 'attendance.view', 'attendance.correct', 'offline_mode.use'], 'SR'));
    // Tokens run out as time moves on: new ones each time.
    $this->at = function (string $local) {
        $this->travelTo(CarbonImmutable::parse($local, 'Asia/Dhaka')->utc());
        $this->hr = orgToken($this->hrUser, $this->w->c1);
        $this->sr = orgToken($this->user, $this->w->c1);
    };
    ($this->at)('2026-10-12 08:00');
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/attendance/{$path}";
    $this->employee = hireVia($this, $this->w->token, $this->w->b1, ['full_name' => 'Rafiq', 'joined_on' => '2026-10-01'])->assertCreated()->json('data');
    $this->asToken($this->hr)->putJson("/api/organizations/{$this->w->c1->id}/hrm/employees/{$this->employee['id']}/login", ['base_version' => $this->employee['version'], 'user_id' => $this->user->id])->assertOk();

    $this->tap = fn (string $step, array $data = []) => $this->asToken($this->sr)->postJson(($this->api)("me/timer/{$step}"), ['op_id' => (string) Str::ulid(), ...$data]);
    $this->day = fn (string $date) => $this->asToken($this->hr)->getJson(($this->api)("days?from={$date}&to={$date}&employee_id={$this->employee['id']}"))->assertOk()->json('data.0');
    $this->timers = fn (string $query = '', ?string $token = null) => $this->asToken($token ?? $this->hr)->getJson(($this->api)("timers?from=2026-10-01&to=2026-10-31{$query}"))->assertOk()->json('data');
});

it('counts the hours between clocking in and out, without the breaks', function () {
    ($this->tap)('in')->assertConflict()->assertJsonPath('code', 'timer_off');
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    $this->asToken($this->sr)->postJson(($this->api)('me/punch'))->assertConflict()->assertJsonPath('code', 'use_timer');
    ($this->tap)('out')->assertConflict()->assertJsonPath('code', 'timer_not_running');

    ($this->at)('2026-10-12 11:00');
    $first = ($this->tap)('in', ['op_id' => 'a', 'latitude_micro' => 23810331, 'longitude_micro' => 90412521, 'accuracy_m' => 900])->assertCreated()->json('data');
    expect(($this->tap)('in', ['op_id' => 'a'])->assertCreated()->json('data.id'))->toBe($first['id']);
    ($this->tap)('in')->assertConflict()->assertJsonPath('code', 'timer_running');
    ($this->tap)('resume')->assertConflict()->assertJsonPath('code', 'not_on_break');
    ($this->at)('2026-10-12 13:00');
    ($this->tap)('break')->assertCreated()->assertJsonPath('data.status', 'on_break');
    ($this->at)('2026-10-12 13:30');
    ($this->tap)('resume')->assertCreated()->assertJsonPath('data.break_seconds', 1800);
    ($this->at)('2026-10-12 16:30');
    ($this->tap)('out')->assertCreated()->assertJsonPath('data.worked_minutes', 300)->assertJsonPath('data.flag', null);
    expect(($this->day)('2026-10-12'))->toMatchArray(['status' => 'present', 'worked_minutes' => 300]); // not over yet

    ($this->at)('2026-10-12 18:00');
    ($this->tap)('in')->assertCreated();
    $mine = $this->asToken($this->sr)->getJson(($this->api)('me/timer'))->assertOk()->json('data');
    expect($mine)->toMatchArray(['enabled' => true, 'full_day_minutes' => 480])->and($mine['today'])->toHaveCount(2);
    ($this->at)('2026-10-12 21:40');
    ($this->tap)('out')->assertCreated();

    // Later: hours decide, nobody is late; days before the timer was turned on keep their state.
    ($this->at)('2026-10-14 09:00');
    expect(($this->day)('2026-10-12'))->toMatchArray(['status' => 'present', 'worked_minutes' => 520, 'late_minutes' => 0, 'overtime_minutes' => 40])
        ->and(($this->day)('2026-10-13')['status'])->toBe('absent')
        ->and(($this->day)('2026-10-08')['status'])->toBe('no_shift');
    $summary = app(AttendanceSummary::class)->forPeriod($this->w->c1, [$this->employee['id']], CarbonImmutable::parse('2026-10-12'), CarbonImmutable::parse('2026-10-13'));
    expect($summary[$this->employee['id']])->toMatchArray(['attended_days' => 1, 'worked_minutes' => 520]);

    // A day with timers refuses a hand-written punch and a correction; a day without one takes them.
    $punch = fn (string $at) => $this->asToken($this->hr)->postJson(($this->api)('punches'), ['employee_id' => $this->employee['id'], 'at' => $at, 'note' => 'From the register']);
    $punch('2026-10-12T09:00')->assertConflict()->assertJsonPath('code', 'timer_day');
    $this->asToken($this->sr)->postJson(($this->api)('me/corrections'), ['work_date' => '2026-10-12', 'in_at' => '2026-10-12T08:00', 'reason' => 'Came earlier'])->assertConflict()->assertJsonPath('code', 'timer_day');
    $punch('2026-10-13T09:00')->assertCreated();
    expect(($this->day)('2026-10-13')['status'])->toBe('present');
});

it('judges a short day by the rules of the unit', function () {
    trustedOrgRule($this->w->c1, 'attendance.mode', 'timer');
    ($this->at)('2026-10-12 10:00');
    ($this->tap)('in')->assertCreated();
    ($this->at)('2026-10-12 14:10');
    ($this->tap)('out')->assertCreated();
    ($this->at)('2026-10-13 09:00');
    expect(($this->day)('2026-10-12')['status'])->toBe('half_day');
    trustedOrgRule($this->w->b1, 'attendance.timer_half_day_minutes', 300);
    expect(($this->day)('2026-10-12')['status'])->toBe('absent');
    trustedOrgRule($this->w->b1, 'attendance.timer_full_day_minutes', 240);
    expect(($this->day)('2026-10-12')['status'])->toBe('present');
});

it('holds a forgotten timer until someone else says when the work ended', function () {
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    ($this->at)('2026-10-12 09:00');
    ($this->tap)('in', ['latitude_micro' => 23810331, 'longitude_micro' => 90412521, 'accuracy_m' => 30])->assertCreated();
    ($this->at)('2026-10-12 20:00');
    $this->artisan('attendance:stop-timers')->expectsOutputToContain('Stopped 0 timer(s).')->assertSuccessful();
    ($this->at)('2026-10-12 21:30');
    $this->artisan('attendance:stop-timers')->expectsOutputToContain('Stopped 1 timer(s).')->assertSuccessful();
    ($this->tap)('out')->assertConflict()->assertJsonPath('code', 'timer_stopped');

    ($this->at)('2026-10-13 09:00');
    expect(($this->day)('2026-10-12'))->toMatchArray(['status' => 'incomplete', 'worked_minutes' => 0, 'last_out_at' => null]);
    $held = ($this->timers)('&waiting=1')[0];
    expect($held)->toMatchArray(['status' => 'held', 'flag' => 'auto_stopped', 'can_review' => true])
        ->and($held['marks'][0]['latitude_micro'])->toBe(23810331);
    $own = ($this->timers)('', $this->sr)[0];
    expect($own['can_review'])->toBeFalse()->and($own['marks'][0])->not->toHaveKey('latitude_micro');

    $review = fn (array $data, ?string $token = null) => $this->asToken($token ?? $this->hr)->postJson(($this->api)("timers/{$held['id']}/review"), ['base_version' => $held['version'], 'action' => 'approve', 'reason' => 'Left at six', ...$data]);
    $review(['ended_at' => '2026-10-12T18:00'], $this->sr)->assertForbidden()->assertJsonPath('code', 'own_timer');
    $review([])->assertUnprocessable()->assertJsonValidationErrors('ended_at');
    $review(['ended_at' => '2026-10-12T08:00'])->assertUnprocessable()->assertJsonValidationErrors('ended_at');
    $review(['ended_at' => '2026-10-12T18:00', 'worked_minutes' => 900])->assertUnprocessable();
    $review(['ended_at' => '2026-10-12T18:00', 'break_minutes' => 60])->assertOk()->assertJsonPath('data.worked_minutes', 480);
    $review(['ended_at' => '2026-10-12T19:00'])->assertConflict()->assertJsonPath('code', 'version_conflict');
    expect(($this->day)('2026-10-12'))->toMatchArray(['status' => 'present', 'worked_minutes' => 480])
        ->and(($this->timers)('&waiting=1'))->toBe([])
        ->and(AuditLog::query()->where('action', 'attendance.timer_reviewed')->count())->toBe(1);

    // Points are forgotten in time.
    $this->travelTo(CarbonImmutable::parse('2027-02-01 00:00:00', 'UTC'));
    $this->artisan('attendance:forget-locations')->expectsOutputToContain('Forgot 1 location(s).')->assertSuccessful();
    expect(app(Workplace::class)->query(TimerMark::class, $this->w->c1)->whereNotNull('latitude_micro')->count())->toBe(0);
});

it('tells reviewers once a day about timers that stopped by themselves', function () {
    Queue::fake();
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    ($this->at)('2026-10-12 09:00');
    ($this->tap)('in')->assertCreated();
    $this->artisan('attendance:timer-alerts')->expectsOutputToContain('Told reviewers of 0 unit(s).')->assertSuccessful();
    ($this->at)('2026-10-13 08:20');
    $mine = $this->asToken($this->sr)->getJson(($this->api)('me/timer'))->assertOk()->json('data');
    expect($mine)->toMatchArray(['current' => null, 'max_minutes' => 720])->and($mine['stopped'])->toHaveCount(1);

    // The review page's own list needs no days; every other list does.
    $this->asToken($this->hr)->getJson(($this->api)('timers?waiting=1'))->assertOk()->assertJsonCount(1, 'data');
    $this->asToken($this->hr)->getJson(($this->api)('timers'))->assertUnprocessable();
    $bell = fn (string $token) => collect($this->asToken($token)->getJson('/api/attention')->assertOk()->json('data'))->firstWhere('key', 'attendance.timers_waiting');
    expect($bell($this->hr)['count'])->toBe(1)->and($bell($this->sr))->toBeNull();

    $mails = fn () => NotificationDelivery::query()->where('notification_key', 'attendance.timers_waiting');
    $this->artisan('attendance:timer-alerts')->expectsOutputToContain('Told reviewers of 1 unit(s).')->assertSuccessful();
    $sent = $mails()->count();
    // Not the person whose own timer it is, nobody at another company.
    expect($mails()->where('user_id', $this->hrUser->id)->count())->toBe(1)->and($mails()->where('user_id', $this->user->id)->count())->toBe(0);
    $this->artisan('attendance:timer-alerts')->expectsOutputToContain('Told reviewers of 0 unit(s).')->assertSuccessful();
    expect($mails()->count())->toBe($sent);

    ($this->at)('2026-10-14 08:20');
    toggles()->disable($this->w->c1, 'attendance', 'Test');
    $this->artisan('attendance:timer-alerts')->expectsOutputToContain('Told reviewers of 0 unit(s).')->assertSuccessful();
});

it('flags a long break, and a rejected timer counts nothing', function () {
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    foreach (['09:00' => 'in', '12:00' => 'break', '14:00' => 'resume', '19:00' => 'out'] as $time => $step) {
        ($this->at)("2026-10-12 {$time}");
        ($this->tap)($step)->assertCreated();
    }
    $timer = ($this->timers)('&waiting=1')[0];
    expect($timer)->toMatchArray(['status' => 'done', 'flag' => 'long_break', 'worked_minutes' => 480]);
    $this->asToken($this->hr)->postJson(($this->api)("timers/{$timer['id']}/review"), ['base_version' => $timer['version'], 'action' => 'reject', 'reason' => 'Was not at work'])->assertOk();
    ($this->at)('2026-10-13 09:00');
    expect(($this->day)('2026-10-12'))->toMatchArray(['status' => 'absent', 'worked_minutes' => 0]);
});

it('takes taps made offline, even after the timer stopped by itself', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    ($this->at)('2026-10-12 09:00');
    ($this->tap)('in')->assertCreated();
    ($this->at)('2026-10-13 09:00');
    $this->artisan('attendance:stop-timers')->assertSuccessful();

    $device = $this->asToken($this->sr)->postJson('/api/offline/devices', ['name' => 'Phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $op = fn (string $step, string $local) => [
        'op_id' => (string) Str::ulid(), 'kind' => 'attendance.timer', 'action' => 'create', 'data' => ['step' => $step],
        'made_at' => CarbonImmutable::parse($local, 'Asia/Dhaka')->utc()->toIso8601String(), 'lease_id' => $device['lease_id'],
    ];
    $operations = [$op('break', '2026-10-12 13:00'), $op('resume', '2026-10-12 14:00'), $op('out', '2026-10-12 18:00'), $op('in', '2026-10-12 17:00'), $op('in', '2026-10-13 08:30')];
    $results = $this->asToken($this->sr)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations])->assertOk()->json('results');
    expect(array_map(fn ($operation) => $results[$operation['op_id']]['code'] ?? $results[$operation['op_id']]['status'], $operations))
        ->toBe(['applied', 'applied', 'applied', 'timer_overlap', 'applied'])
        ->and(($this->day)('2026-10-12'))->toMatchArray(['status' => 'present', 'worked_minutes' => 480])
        ->and($this->asToken($this->sr)->getJson(($this->api)('me/timer'))->json('data.current.status'))->toBe('running');
});

it('checks the workplace where the unit asks for it, and lets people out when the timer is turned off', function () {
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    trustedOrgRule($this->w->b1, 'attendance.geo_fence_required', true);
    ($this->tap)('in')->assertConflict()->assertJsonPath('code', 'location_needed');
    trustedOrgRule($this->w->b1, 'attendance.geo_fence_required', false);
    ($this->tap)('in')->assertCreated();
    trustedOrgRule($this->w->b1, 'attendance.mode', 'shift');
    ($this->at)('2026-10-12 09:00');
    ($this->tap)('out')->assertCreated()->assertJsonPath('data.worked_minutes', 60);
});

it('keeps timers to the company, to people allowed, and to units with the module on', function () {
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    $timer = ($this->tap)('in')->assertCreated()->json('data');
    $list = 'timers?from=2026-10-01&to=2026-10-31';
    $body = ['base_version' => 1, 'action' => 'reject', 'reason' => 'Not ours'];
    $plain = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view'], 'Plain')), $this->w->c1);
    $this->asToken($plain)->getJson(($this->api)($list))->assertForbidden();
    $this->asToken($plain)->postJson(($this->api)('me/timer/in'), ['op_id' => 'x'])->assertForbidden();
    $this->asToken($plain)->postJson(($this->api)("timers/{$timer['id']}/review"), $body)->assertForbidden();

    $other = fn ($company) => orgToken(staffWithRoles($company, makeRole($company, ['attendance.view', 'attendance.correct'], 'Other HR')), $company);
    foreach ([$this->w->c2, $this->w->c3] as $company) {
        $token = $other($company);
        $this->asToken($token)->getJson(($this->api)($list, $company))->assertOk()->assertJsonPath('data', []);
        $this->asToken($token)->postJson(($this->api)("timers/{$timer['id']}/review", $company), $body)->assertNotFound();
        $this->asToken($token)->getJson(($this->api)($list))->assertNotFound();
    }
    // Another partner's client.
    expect($this->asToken($other($this->w->c4))->getJson(($this->api)($list))->status())->toBeIn([403, 404]);

    toggles()->disable($this->w->c1, 'attendance', 'Test');
    ($this->tap)('out')->assertForbidden();
});
