<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\FactoryErp\Events\InlineChecked;
use Modules\FactoryErp\Services\InlineChecks;

/*
 * MF-7 part 2: inline checks (traffic light by rule, rounds per operator,
 * the line board, two reds suggest a CAPA, voids, offline), defect kinds by
 * severity (final inspection: no critical, majors and minors within their
 * own AQLs) and checks at QC-point stages; permission, module off, company
 * and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['inventory', 'accounting', 'crm', 'factory_erp', 'hrm'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->fac = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/factory/{$path}";
    $this->qc = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.qc'], 'QC inspector')), $this->w->c1);
    $this->viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view'], 'Viewer')), $this->w->c1);

    $this->rahima = hireVia($this, $this->token, $this->w->b1, ['full_name' => 'Rahima Akter', 'joined_on' => '2026-10-01'])->assertCreated()->json('data');
    $this->karim = hireVia($this, $this->token, $this->w->b1, ['full_name' => 'Karim Uddin', 'joined_on' => '2026-10-01'])->assertCreated()->json('data');

    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->token, $this->w->c1);
    $template = ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'DENIM', 'name' => ['en' => 'Denim'], 'stages' => [
        ['code' => 'cut', 'name' => ['en' => 'Cutting'], 'counts_as' => 'cut'],
        ['code' => 'sew', 'name' => ['en' => 'Sewing'], 'counts_as' => 'sew'],
        ['code' => 'wash', 'name' => ['en' => 'Washing'], 'is_qc_point' => true],
        ['code' => 'pack', 'name' => ['en' => 'Packing'], 'counts_as' => 'pack'],
    ]])->assertCreated()->json('data');
    $this->stages = collect($template['stages'])->keyBy('code');
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-2611', 'name' => 'Jeans', 'attribute_set_id' => $garment,
        'stage_template_id' => $template['id'], 'variant_values' => ['size' => ['M'], 'color' => ['Navy']]])->assertCreated()->json('data');
    $saved = ($this->as)()->putJson(($this->fac)("styles/{$style['id']}/operations"), ['base_version' => $style['version'], 'lines' => [
        ['name' => 'Collar join', 'smv_milli' => 1200], ['name' => 'Side seam', 'smv_milli' => 1800],
    ]])->assertOk()->json('data');
    $this->ops = collect($saved['operations'])->keyBy('name');
    $other = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-9', 'name' => 'Cap', 'attribute_set_id' => $garment, 'variant_values' => ['size' => ['M'], 'color' => ['Navy']]])
        ->assertCreated()->json('data');
    $this->otherOp = ($this->as)()->putJson(($this->fac)("styles/{$other['id']}/operations"), ['base_version' => $other['version'], 'lines' => [['name' => 'Peak', 'smv_milli' => 500]]])
        ->assertOk()->json('data.operations.0');
    $this->order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 1000]]])
        ->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/confirm"), ['base_version' => 1])->assertOk();
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/cuttings"), ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 1000]]])->assertCreated();
    $this->line = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'L-01', 'name' => 'Line 1'])->assertCreated()->json('data');
    $this->types = collect(($this->as)()->getJson(($this->fac)('defect-types'))->assertOk()->json('data'))->keyBy('code');
    $this->defects = fn (array $counts) => collect($counts)->map(fn (int $count, string $code) => ['defect_type_id' => $this->types[$code]['id'], 'count' => $count])->values()->all();
    $this->check = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->qc)->postJson(($this->fac)('inline'), [
        'line_id' => $this->line['id'], 'order_id' => $this->order['id'], ...$data,
    ]);
    $this->inspect = fn (array $data) => ($this->as)($this->qc)->postJson(($this->fac)('inspections'), ['order_id' => $this->order['id'], ...$data]);
});

it('colours an inline round green, yellow or red by the company limits, in rounds per operator, once per tap', function () {
    Event::fake([InlineChecked::class]);
    expect(InlineChecks::colour(0, 1, 2))->toBe('green')->and(InlineChecks::colour(1, 1, 2))->toBe('yellow')->and(InlineChecks::colour(3, 1, 2))->toBe('red');

    $green = ($this->check)(['employee_id' => $this->rahima['id'], 'operation_id' => $this->ops['Collar join']['id'], 'op_id' => 'in-1'])->assertCreated()->json('data');
    // The company's sample size when left out (7), round 1.
    expect($green)->toMatchArray(['round' => 1, 'checked' => 7, 'defects' => 0, 'colour' => 'green', 'checked_on' => '2026-11-02', 'employee_id' => $this->rahima['id']]);
    ($this->check)(['employee_id' => $this->rahima['id'], 'operation_id' => $this->ops['Collar join']['id'], 'op_id' => 'in-1'])->assertOk()->assertJsonPath('data.id', $green['id']);
    Event::assertDispatchedTimes(InlineChecked::class, 1);

    $yellow = ($this->check)(['employee_id' => $this->rahima['id'], 'operation_id' => $this->ops['Collar join']['id'], 'defects' => ($this->defects)(['SKIP' => 1])])->assertCreated()->json('data');
    expect($yellow)->toMatchArray(['round' => 2, 'defects' => 1, 'colour' => 'yellow']);
    // Another operator starts at round 1; the colour is never taken from the screen.
    ($this->check)(['employee_id' => $this->karim['id'], 'checked' => 5, 'defects' => ($this->defects)(['SKIP' => 1, 'OPEN' => 1]), 'colour' => 'green'])->assertUnprocessable();
    expect(($this->check)(['employee_id' => $this->karim['id'], 'checked' => 5, 'defects' => ($this->defects)(['SKIP' => 1, 'OPEN' => 1])])->assertCreated()->json('data'))
        ->toMatchArray(['round' => 1, 'checked' => 5, 'defects' => 2, 'colour' => 'red']);

    // Limits are rules: red from 3 makes 2 defects yellow.
    orgRule($this->w->c1, 'factory_erp.inline_red_at', 3);
    expect(($this->check)(['employee_id' => $this->karim['id'], 'defects' => ($this->defects)(['SKIP' => 2])])->assertCreated()->json('data'))->toMatchArray(['round' => 2, 'colour' => 'yellow']);

    ($this->check)(['operation_id' => $this->otherOp['id']])->assertNotFound()->assertJsonPath('code', 'operation_not_found');
    ($this->check)(['employee_id' => $this->rahima['id'], 'checked_on' => '2026-09-30'])->assertNotFound()->assertJsonPath('code', 'employee_not_found');
    ($this->check)(['checked_on' => '2026-11-03'])->assertUnprocessable()->assertJsonPath('code', 'future_date');
    ($this->check)(['line_id' => null])->assertUnprocessable()->assertJsonValidationErrors('line_id');
});

it('shows a line board of operator × round colours, suggests a CAPA after two reds in a row, and voids a wrong round', function () {
    $red = fn () => ($this->check)(['employee_id' => $this->rahima['id'], 'defects' => ($this->defects)(['SKIP' => 2])])->assertCreated()->json('data');
    ($this->check)(['employee_id' => $this->rahima['id']])->assertCreated();
    $red();
    $board = fn () => ($this->as)($this->viewer)->getJson(($this->fac)("inline?line_id={$this->line['id']}"))->assertOk();
    $row = fn () => collect($board()->json('meta.board'))->firstWhere('employee_id', $this->rahima['id']);
    expect(collect($row()['rounds'])->pluck('colour')->all())->toBe(['green', 'red'])->and($row()['suggest_capa'])->toBeFalse();

    $second = $red();
    expect($row())->toMatchArray(['reds' => 2, 'suggest_capa' => true])
        ->and($board()->json('meta.limits'))->toMatchArray(['sample' => 7, 'yellow_at' => 1, 'red_at' => 2])
        ->and($board()->json('meta.limits.sources.sample.level'))->toBe('default')
        ->and(collect($board()->json('meta.employees'))->pluck('name')->all())->toContain('Rahima Akter');

    ($this->as)($this->viewer)->postJson(($this->fac)("inline/{$second['id']}/void"), ['base_version' => 1, 'reason' => 'Wrong operator'])->assertForbidden();
    ($this->as)($this->qc)->postJson(($this->fac)("inline/{$second['id']}/void"), ['base_version' => 1, 'reason' => 'Wrong operator'])->assertOk()->assertJsonPath('data.void_reason', 'Wrong operator');
    ($this->as)($this->qc)->postJson(($this->fac)("inline/{$second['id']}/void"), ['base_version' => 1, 'reason' => 'Again'])->assertStatus(409);
    expect($row()['suggest_capa'])->toBeFalse()->and(collect($row()['rounds'])->pluck('round')->all())->toBe([1, 2])
        ->and(AuditLog::query()->where('action', 'factory_erp.inline_voided')->count())->toBe(1);
    // The voided round is free again.
    expect($red()['round'])->toBe(3);
    expect($board()->json('data'))->toHaveCount(4);
});

it('gives defect kinds a severity: a final passes with no critical, majors and minors within their own AQLs', function () {
    expect($this->types['SKIP']['severity'])->toBe('major')->and($this->types['SPOT']['severity'])->toBe('minor');
    ($this->as)()->patchJson(($this->fac)("defect-types/{$this->types['OPEN']['id']}"), ['severity' => 'critical', 'base_version' => 1])->assertOk()->assertJsonPath('data.severity', 'critical');
    ($this->as)()->patchJson(($this->fac)("defect-types/{$this->types['OPEN']['id']}"), ['severity' => 'fatal', 'base_version' => 2])->assertUnprocessable()->assertJsonValidationErrors('severity');

    // A lot of 1,000: 80 pieces, at most 5 majors (AQL 2.5) and 7 minors (AQL 4.0).
    $pass = ($this->inspect)(['kind' => 'final', 'lot_size' => 1000, 'defects' => ($this->defects)(['SKIP' => 5, 'SPOT' => 7])])->assertCreated()->json('data');
    expect($pass)->toMatchArray(['checked' => 80, 'majors' => 5, 'minors' => 7, 'criticals' => 0, 'accept' => 5, 'accept_minor' => 7, 'defects' => 12, 'result' => 'pass']);
    expect(($this->inspect)(['kind' => 'final', 'lot_size' => 1000, 'defects' => ($this->defects)(['SPOT' => 8])])->json('data.result'))->toBe('fail')
        ->and(($this->inspect)(['kind' => 'final', 'lot_size' => 1000, 'defects' => ($this->defects)(['OPEN' => 1])])->json('data'))->toMatchArray(['criticals' => 1, 'result' => 'fail']);
    orgRule($this->w->c1, 'factory_erp.final_aql_minor', '2.5');
    expect(($this->inspect)(['kind' => 'final', 'lot_size' => 1000, 'defects' => ($this->defects)(['SPOT' => 7])])->json('data'))->toMatchArray(['accept_minor' => 5, 'result' => 'fail']);
    expect(AuditLog::query()->where('action', 'factory_erp.final_inspected')->latest('id')->first()->new_values)->toMatchArray(['minors' => 7, 'accept_minor' => 5]);
});

it('checks pieces at a QC-point stage of the style, with or without a line', function () {
    $check = ($this->inspect)(['kind' => 'stage', 'stage_id' => $this->stages['wash']['id'], 'checked' => 50, 'defects' => ($this->defects)(['SPOT' => 2, 'SKIP' => 1])])
        ->assertCreated()->json('data');
    expect($check)->toMatchArray(['kind' => 'stage', 'stage_id' => $this->stages['wash']['id'], 'line_id' => null, 'checked' => 50, 'defects' => 3, 'majors' => 1, 'minors' => 2, 'dhu_bp' => 600, 'result' => null]);
    ($this->inspect)(['kind' => 'stage', 'stage_id' => $this->stages['wash']['id'], 'line_id' => $this->line['id'], 'checked' => 10])->assertCreated()->assertJsonPath('data.line_id', $this->line['id']);
    // Not a QC point, or missing.
    ($this->inspect)(['kind' => 'stage', 'stage_id' => $this->stages['sew']['id'], 'checked' => 10])->assertNotFound()->assertJsonPath('code', 'stage_not_found');
    ($this->inspect)(['kind' => 'stage', 'checked' => 10])->assertUnprocessable()->assertJsonValidationErrors('stage_id');
    ($this->inspect)(['kind' => 'endline', 'line_id' => $this->line['id'], 'stage_id' => $this->stages['wash']['id'], 'checked' => 10])->assertUnprocessable()->assertJsonValidationErrors('stage_id');
    expect(($this->as)($this->qc)->getJson(($this->fac)('inspections'))->assertOk()->json('meta.orders.0.qc_stages.0'))->toMatchArray(['id' => $this->stages['wash']['id'], 'code' => 'wash']);
});

it('takes inline checks written offline, once, checked again when they arrive', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    $tablet = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.qc', 'offline_mode.use'], 'QC tablet')), $this->w->c1);
    $device = ($this->as)($tablet)->postJson('/api/offline/devices', ['name' => 'QC tablet', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($tablet)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (array $data) => ['op_id' => (string) Str::ulid(), 'kind' => 'factory_erp.inline_check', 'action' => 'create', 'made_at' => '2026-11-02T05:30:00+00:00', 'lease_id' => $device['lease_id'], 'data' => $data];

    $good = $op(['line_id' => $this->line['id'], 'order_id' => $this->order['id'], 'defects' => ($this->defects)(['SKIP' => 2])]);
    $bad = $op(['line_id' => $this->line['id'], 'order_id' => $this->order['id'], 'colour' => 'green']);
    $results = $sync([$good, $bad])->assertOk()->json('results');
    expect($results[$good['op_id']]['status'])->toBe('applied')->and($results[$bad['op_id']])->toMatchArray(['status' => 'rejected', 'code' => 'invalid']);
    expect($sync([$good])->assertOk()->json('results.'.$good['op_id'].'.record_id'))->toBe($results[$good['op_id']]['record_id']);
    expect(($this->as)($this->qc)->getJson(($this->fac)('inline'))->json('data.0.colour'))->toBe('red');
});

it('keeps inline checks to their permission, the module being on, and their company and partner', function () {
    $check = ($this->check)(['employee_id' => $this->rahima['id']])->assertCreated()->json('data');
    ($this->check)([], $this->viewer)->assertForbidden();
    expect(($this->as)($this->viewer)->getJson(($this->fac)('inline'))->assertOk()->json('meta.employees.*.name'))->toBe(['Rahima Akter']);

    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.qc'], 'Elsewhere')), $this->w->c2);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.qc'], 'Other partner')), $this->w->c4);
    foreach ([[$c2, $this->w->c2], [$c4, $this->w->c4]] as [$token, $unit]) {
        ($this->as)($token)->postJson(($this->fac)("inline/{$check['id']}/void", $unit), ['base_version' => 1, 'reason' => 'Not mine'])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('inline', $unit), ['line_id' => $this->line['id'], 'order_id' => $this->order['id']])->assertNotFound()->assertJsonPath('code', 'order_not_found');
        expect(($this->as)($token)->getJson(($this->fac)("inline?line_id={$this->line['id']}", $unit))->assertOk()->json('data'))->toBe([])
            ->and(($this->as)($token)->getJson(($this->fac)("inline?line_id={$this->line['id']}", $unit))->json('meta.board'))->toBe([]);
    }

    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)($this->qc)->getJson(($this->fac)('inline'))->assertForbidden();
    ($this->check)([])->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Test');
    expect(($this->as)($this->qc)->getJson(($this->fac)('inline'))->json('data'))->toHaveCount(1);
});
