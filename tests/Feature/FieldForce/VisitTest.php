<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\DealerNetwork\Models\Assignment;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\Territory;
use Modules\FieldForce\Models\Visit;
use Modules\FieldForce\Services\Visits;

/*
 * FF-1a: field visits. Company C1 is in Asia/Dhaka (UTC+6); the sales
 * representative works at branch B1 on the timer and looks after territory
 * T1. Shop "Rahim Store" (T1) has a saved point, "Karim Store" (T1) has
 * none, "Far Store" is in T2.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-12 08:00', 'Asia/Dhaka')->utc());
    $this->w = hrmWorld($this);
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'distribution'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['crm', 'accounting', 'dealer_network', 'attendance', 'field_force', 'offline_mode'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $c1 = $this->w->c1;
    trustedOrgRule($this->w->b1, 'attendance.mode', 'timer');
    $this->users = [
        'sr' => staffWithRoles($c1, makeRole($c1, ['attendance.punch', 'field_force.visit', 'offline_mode.use'], 'SR')),
        'boss' => staffWithRoles($c1, makeRole($c1, ['attendance.view', 'field_force.supervise', 'dealer_network.view_all'], 'Boss')),
        'lead' => staffWithRoles($c1, makeRole($c1, ['field_force.supervise'], 'Lead of T2')),
    ];
    $this->hire = function (string $name, string $phone, $user) use ($c1) {
        $employee = hireVia($this, $this->w->token, $this->w->b1, ['full_name' => $name, 'phone' => $phone])->assertCreated()->json('data');
        $this->asToken($this->w->token)->putJson("/api/organizations/{$c1->id}/hrm/employees/{$employee['id']}/login", ['base_version' => $employee['version'], 'user_id' => $user->id])->assertOk();
    };
    ($this->hire)('Masum', '+8801711000001', $this->users['sr']);

    $make = function (string $model, array $data) use ($c1) {
        $record = $model::inTenantOf($c1)->newModelInstance();
        $record->forceFill(['organization_id' => $c1->id, ...$data])->save();

        return $record;
    };
    $by = $this->w->owner->id;
    $territory = fn (string $code) => $make(Territory::class, ['level_id' => (string) Str::ulid(), 'code' => $code, 'name' => ['en' => $code], 'is_active' => true, 'updated_by' => $by]);
    $this->t1 = $territory('T1');
    $this->t2 = $territory('T2');
    $make(Assignment::class, ['user_id' => $this->users['sr']->id, 'territory_id' => $this->t1->id, 'assigned_by' => $by]);
    $make(Assignment::class, ['user_id' => $this->users['lead']->id, 'territory_id' => $this->t2->id, 'assigned_by' => $by]);
    $shop = fn (string $name, $place, array $data = []) => $make(Dealer::class, [
        'unit_id' => $c1->id, 'territory_id' => $place->id, 'tier_id' => (string) Str::ulid(), 'number' => "DL-{$name}", 'name' => $name, 'status' => 'active', 'created_by' => $by, ...$data,
    ]);
    $point = ['latitude_micro' => 23810331, 'longitude_micro' => 90412521];
    $this->near = [...$point, 'accuracy_m' => 20];
    $this->rahim = $shop('Rahim Store', $this->t1, $point);
    $this->karim = $shop('Karim Store', $this->t1);
    $this->far = $shop('Far Store', $this->t2, [...$point, 'latitude_micro' => 23900000]);
    $shop('Shut Store', $this->t1, ['status' => 'closed']);

    // Tokens run out as time moves on: new ones each time.
    $this->at = function (string $local) {
        $this->travelTo(CarbonImmutable::parse($local, 'Asia/Dhaka')->utc());
        $this->token = array_map(fn ($user) => orgToken($user, $this->w->c1), $this->users);
    };
    ($this->at)('2026-10-12 09:00');
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/{$path}";
    $this->tap = fn (string $step, array $data = []) => $this->asToken($this->token['sr'])->postJson(($this->api)("attendance/me/timer/{$step}"), ['op_id' => (string) Str::ulid(), ...$data]);
    $this->visit = fn ($dealer, array $data = []) => $this->asToken($this->token['sr'])->postJson(($this->api)('field-force/me/visits'), ['op_id' => (string) Str::ulid(), 'dealer_id' => $dealer->id, ...$data]);
    $this->finish = fn (string $id, array $data = []) => $this->asToken($this->token['sr'])->postJson(($this->api)("field-force/me/visits/{$id}/finish"), ['op_id' => (string) Str::ulid(), 'outcome' => 'order', ...$data]);
    $this->list = fn (string $who, string $query = '') => $this->asToken($this->token[$who])->getJson(($this->api)("field-force/visits?from=2026-10-01&to=2026-10-31{$query}"));
    $this->timers = fn () => $this->asToken($this->token['boss'])->getJson(($this->api)('attendance/timers?from=2026-10-12&to=2026-10-12'))->assertOk()->json('data');
});

it('keeps visits made while the timer runs, one at a time, each tap once', function () {
    ($this->visit)($this->rahim)->assertConflict()->assertJsonPath('code', 'not_working');
    ($this->tap)('in')->assertCreated();
    $first = ($this->visit)($this->rahim, ['op_id' => 'v1', ...$this->near])->assertCreated()
        ->assertJsonPath('data.place_check', 'matched')->assertJsonPath('data.distance_m', 0)->json('data');
    expect($first)->not->toHaveKey('latitude_micro')
        ->and(($this->visit)($this->rahim, ['op_id' => 'v1'])->assertCreated()->json('data.id'))->toBe($first['id']);
    ($this->visit)($this->karim)->assertConflict()->assertJsonPath('code', 'visit_open');
    ($this->finish)($first['id'], ['outcome' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('outcome');
    ($this->finish)($first['id'], ['employee_id' => 'x'])->assertUnprocessable();

    ($this->at)('2026-10-12 09:20');
    ($this->finish)($first['id'], ['op_id' => 'f1', 'note' => 'Two cartons'])->assertOk()->assertJsonPath('data.minutes', 20)->assertJsonPath('data.is_short', false);
    ($this->finish)($first['id'], ['op_id' => 'f1'])->assertOk()->assertJsonPath('data.note', 'Two cartons');
    ($this->finish)($first['id'])->assertConflict()->assertJsonPath('code', 'visit_finished');

    // No saved point: kept, marked. A minute is short, unless the shop was shut.
    ($this->at)('2026-10-12 09:30');
    $second = ($this->visit)($this->karim, $this->near)->assertCreated()->assertJsonPath('data.place_check', 'unmatched')->json('data.id');
    ($this->at)('2026-10-12 09:31');
    ($this->finish)($second, ['outcome' => 'no_order'])->assertOk()->assertJsonPath('data.is_short', true);
    $third = ($this->visit)($this->rahim, $this->near)->assertCreated()->json('data.id');
    ($this->finish)($third, ['outcome' => 'closed'])->assertOk()->assertJsonPath('data.is_short', false);

    ($this->at)('2026-10-12 12:00');
    ($this->tap)('break')->assertCreated();
    ($this->visit)($this->rahim)->assertConflict()->assertJsonPath('code', 'not_working');
    ($this->at)('2026-10-12 12:30');
    ($this->tap)('resume')->assertCreated();

    // Forgotten until after clocking out: the visit ended with the timer.
    ($this->at)('2026-10-12 17:00');
    $last = ($this->visit)($this->rahim)->assertCreated()->assertJsonPath('data.place_check', 'no_location')->json('data.id');
    ($this->at)('2026-10-12 17:30');
    ($this->tap)('out')->assertCreated();
    ($this->at)('2026-10-13 09:00');
    ($this->finish)($last)->assertOk()->assertJsonPath('data.minutes', 30)->assertJsonPath('data.work_date', '2026-10-12');

    expect(($this->timers)()[0]['visits'])->toBe(['visits' => 4, 'orders' => 2]);
    ($this->list)('boss')->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('meta.orders', 2)->assertJsonPath('meta.flagged', 2)->assertJsonPath('data.0.employee_name', 'Masum');
    expect(($this->list)('boss', '&flagged=1')->assertOk()->json('data'))->toHaveCount(2);
});

it('flags a visit from far away, or refuses it where the rule says so', function () {
    ($this->tap)('in')->assertCreated();
    $away = [...$this->near, 'latitude_micro' => 23815331]; // about 556 m north
    $id = ($this->visit)($this->rahim, $away)->assertCreated()->assertJsonPath('data.place_check', 'far')->json('data.id');
    ($this->finish)($id)->assertOk();

    orgRule($this->w->c1, 'field_force.far_visit_action', 'block');
    ($this->visit)($this->rahim, $away)->assertForbidden()->assertJsonPath('code', 'too_far');
    ($this->visit)($this->rahim)->assertConflict()->assertJsonPath('code', 'location_needed');
    ($this->visit)($this->rahim, [...$this->near, 'accuracy_m' => 90000])->assertUnprocessable()->assertJsonPath('code', 'location_vague');
    // The branch's own value wins over the company's.
    orgRule($this->w->b1, 'field_force.visit_radius_m', 600);
    ($this->visit)($this->rahim, $away)->assertCreated()->assertJsonPath('data.place_check', 'matched');

    $this->travelTo(CarbonImmutable::parse('2027-02-01', 'UTC'));
    $this->artisan('field-force:forget-locations')->expectsOutputToContain('Forgot 2 location(s).')->assertSuccessful();
    $visits = app(Visits::class)->query($this->w->c1)->get();
    expect($visits->whereNotNull('latitude_micro'))->toBeEmpty()->and($visits->max('distance_m'))->toBeGreaterThan(500);
});

it('lets the day start at an outlet of one\'s own territories only where the rule is on', function () {
    trustedOrgRule($this->w->b1, 'attendance.geo_fence_required', true);
    ($this->tap)('in', $this->near)->assertConflict()->assertJsonPath('code', 'no_workplaces');
    orgRule($this->w->b1, 'field_force.start_day_at_outlet', true);
    ($this->tap)('in')->assertConflict()->assertJsonPath('code', 'location_needed');
    ($this->tap)('in', [...$this->near, 'accuracy_m' => 90000])->assertUnprocessable()->assertJsonPath('code', 'location_vague');
    // Another territory's shop does not count.
    ($this->tap)('in', [...$this->near, 'latitude_micro' => 23900000])->assertConflict()->assertJsonPath('code', 'no_workplaces');
    ($this->tap)('in', $this->near)->assertCreated();
    $mine = $this->asToken($this->token['sr'])->getJson(($this->api)('attendance/me/timer'))->assertOk()->json('data');
    expect($mine['current']['place'])->toBe(['name' => 'Rahim Store', 'distance_m' => 0])->and($mine['today'][0]['place'])->toBe($mine['current']['place']);

    // Field force off: attendance goes on as before.
    toggles()->disable($this->w->c1, 'field_force', 'Test');
    ($this->at)('2026-10-12 10:00');
    ($this->tap)('out', $this->near)->assertConflict()->assertJsonPath('code', 'no_workplaces');
    trustedOrgRule($this->w->b1, 'attendance.geo_fence_required', false);
    ($this->tap)('out', $this->near)->assertCreated();
    expect(($this->timers)()[0])->toMatchArray(['visits' => null, 'worked_minutes' => 60]);
});

it('takes a day made offline, in order and once', function () {
    $device = $this->asToken($this->token['sr'])->postJson('/api/offline/devices', ['name' => 'Phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $op = fn (string $id, string $kind, string $local, array $data) => [
        'op_id' => $id, 'kind' => $kind, 'action' => 'create', 'data' => $data,
        'made_at' => CarbonImmutable::parse("2026-10-12 {$local}", 'Asia/Dhaka')->utc()->toIso8601String(), 'lease_id' => $device['lease_id'],
    ];
    [$in, $start, $finish, $inside, $out, $late] = array_map(fn () => (string) Str::ulid(), range(1, 6));
    $operations = [
        $op($in, 'attendance.timer', '09:05', ['step' => 'in']),
        $op($start, 'field_force.visit', '10:00', ['step' => 'start', 'dealer_id' => $this->rahim->id, ...$this->near]),
        $op($finish, 'field_force.visit', '10:15', ['step' => 'finish', 'visit_op_id' => $start, 'outcome' => 'order']),
        $op($inside, 'field_force.visit', '10:10', ['step' => 'start', 'dealer_id' => $this->karim->id]),
        $op($out, 'attendance.timer', '11:00', ['step' => 'out']),
        $op($late, 'field_force.visit', '11:30', ['step' => 'start', 'dealer_id' => $this->karim->id]),
    ];
    ($this->at)('2026-10-12 12:00');
    $send = fn () => $this->asToken($this->token['sr'])->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations])->assertOk()->json('results');
    $results = $send();
    expect(array_map(fn ($operation) => $results[$operation['op_id']]['code'] ?? $results[$operation['op_id']]['status'], $operations))
        ->toBe(['applied', 'applied', 'applied', 'visit_overlap', 'applied', 'not_working']);
    $send();
    $visits = app(Visits::class)->query($this->w->c1)->get();
    expect($visits)->toHaveCount(1)->and($visits[0]->source)->toBe('offline')->and($visits[0]->outcome)->toBe(Visit::ORDER);
});

it('keeps visits and outlets to the person, their territories, the company and the partner', function () {
    ($this->tap)('in')->assertCreated();
    ($this->visit)($this->far, $this->near)->assertNotFound()->assertJsonPath('code', 'outlet_not_found');
    $outlets = fn (string $query = '') => $this->asToken($this->token['sr'])->getJson(($this->api)("field-force/me/outlets{$query}"))->assertOk()->json('data.*.name');
    expect($outlets())->toBe(['Karim Store', 'Rahim Store'])->and($outlets('?search=rahim'))->toBe(['Rahim Store'])->and($outlets('?search=%25'))->toBe([]);
    $visit = ($this->visit)($this->rahim, $this->near)->assertCreated()->json('data');
    $mine = $this->asToken($this->token['sr'])->getJson(($this->api)('field-force/me/visits'))->assertOk()->json('data');
    expect($mine)->toMatchArray(['working' => true, 'location_required' => false, 'radius_m' => 100])->and($mine['current']['id'])->toBe($visit['id']);

    // The representative has no team list; a supervisor sees only their own territories.
    ($this->list)('sr')->assertForbidden();
    ($this->list)('lead')->assertOk()->assertJsonPath('meta.total', 0);
    $lookups = fn (string $who) => $this->asToken($this->token[$who])->getJson(($this->api)('field-force/visits/lookups'));
    $lookups('sr')->assertForbidden();
    expect($lookups('lead')->assertOk()->json('data'))->toBe(['territories' => [['id' => (string) $this->t2->id, 'name' => 'T2']], 'employees' => []])
        ->and($lookups('boss')->assertOk()->json('data.employees.*.name'))->toBe(['Masum']);
    ($this->list)('lead', "&territory_id={$this->t1->id}")->assertOk()->assertJsonPath('meta.total', 0);
    ($this->list)('boss', "&territory_id={$this->t1->id}")->assertOk()->assertJsonPath('meta.total', 1);
    ($this->list)('boss', "&territory_id={$this->t2->id}")->assertOk()->assertJsonPath('meta.total', 0);
    $this->asToken($this->token['lead'])->postJson(($this->api)('field-force/me/visits'), ['op_id' => 'x', 'dealer_id' => $this->far->id])->assertForbidden();

    // A colleague cannot end it.
    $mate = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['field_force.visit'], 'Mate'));
    ($this->hire)('Jamal', '+8801711000009', $mate);
    $this->asToken(orgToken($mate, $this->w->c1))->postJson(($this->api)("field-force/me/visits/{$visit['id']}/finish"), ['op_id' => 'x', 'outcome' => 'order'])->assertNotFound();

    // Another company of the group, and another partner's client.
    foreach ([$this->w->c2, $this->w->c4] as $company) {
        $other = orgToken(staffWithRoles($company, makeRole($company, ['field_force.supervise', 'field_force.visit', 'dealer_network.view_all'], 'Other')), $company);
        $this->asToken($other)->getJson(($this->api)('field-force/visits?from=2026-10-01&to=2026-10-31', $company))->assertOk()->assertJsonPath('data', []);
        $this->asToken($other)->getJson(($this->api)('field-force/me/outlets', $company))->assertOk()->assertJsonPath('data', []);
        expect($this->asToken($other)->getJson(($this->api)('field-force/visits?from=2026-10-01&to=2026-10-31'))->status())->toBeIn([403, 404]);
    }

    // Off at the branch: no new visit, but the running one can be ended. Off at the company: nothing.
    toggles()->disable($this->w->b1, 'field_force', 'Test');
    ($this->finish)($visit['id'])->assertOk();
    ($this->visit)($this->rahim)->assertForbidden()->assertJsonPath('code', 'visits_off');
    toggles()->disable($this->w->c1, 'field_force', 'Test');
    ($this->visit)($this->rahim)->assertForbidden();
    ($this->list)('boss')->assertForbidden();
});
