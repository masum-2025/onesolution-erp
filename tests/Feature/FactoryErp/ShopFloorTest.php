<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\FactoryErp\Events\BundleMoved;
use Modules\FactoryErp\Events\DowntimeRecorded;
use Modules\FactoryErp\Events\StageMoved;

/*
 * MF-6a: the shop floor. Pieces through the stages of the order's style
 * (each stage limited by the one before, stages that count elsewhere
 * refused), bundles scanned stage by stage (sewing output written at the
 * sew stage), the work-in-progress board with idle bundles, line stops
 * and their effect on efficiency, offline entries; rules from the
 * hierarchy; permission, module off, company and partner isolation.
 */

beforeEach(function () {
    // 18:00 in Dhaka (the group's timezone).
    $this->travelTo(CarbonImmutable::parse('2026-11-02 12:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['inventory', 'accounting', 'crm', 'factory_erp'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->fac = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/factory/{$path}";

    setUpBooks($this, $this->token, $this->w->c1, ['template' => 'factory'])->assertCreated();
    $this->viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view'], 'Viewer')), $this->w->c1);
    $this->floor = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.produce'], 'Floor supervisor')), $this->w->c1);

    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->token, $this->w->c1);
    // Own stages: cut → sew → wash → iron → pack (nothing goes to the store here).
    $this->template = ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'KNIT', 'name' => ['en' => 'Knit'], 'stages' => [
        ['code' => 'cut', 'name' => ['en' => 'Cutting'], 'counts_as' => 'cut'],
        ['code' => 'sew', 'name' => ['en' => 'Sewing'], 'counts_as' => 'sew'],
        ['code' => 'wash', 'name' => ['en' => 'Washing']],
        ['code' => 'iron', 'name' => ['en' => 'Ironing']],
        ['code' => 'pack', 'name' => ['en' => 'Packing'], 'counts_as' => 'pack'],
    ]])->assertCreated()->json('data');
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-2611', 'name' => 'Polo', 'attribute_set_id' => $garment,
        'stage_template_id' => $this->template['id'], 'variant_values' => ['size' => ['M', 'XL'], 'color' => ['Navy', 'Red']]])->assertCreated()->json('data');
    $this->order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'unit_price_minor' => 425, 'lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100], ['variant' => ['size' => 'XL', 'color' => 'Red'], 'quantity' => 40],
    ]])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/confirm"), ['base_version' => 1])->assertOk();
    // Bundles of 50: M Navy 50 + 50, XL Red 40.
    orgRule($this->w->c1, 'factory_erp.bundle_size', 50);
    $this->lay = ($this->as)($this->floor)->postJson(($this->fac)("orders/{$this->order['id']}/cuttings"), ['lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100], ['variant' => ['size' => 'XL', 'color' => 'Red'], 'quantity' => 40],
    ]])->assertCreated()->json('data');
    $this->bundles = ($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/bundles"))->assertOk()->json('data');
    $this->line = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'l-01', 'name' => 'Line 1', 'machines' => 32])->assertCreated()->json('data');
    $this->stages = collect(($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->assertOk()->json('data.stages'))->keyBy('code');
    $this->move = fn (string $stage, array $cells, array $extra = [], ?string $token = null) => ($this->as)($token ?? $this->floor)->postJson(($this->fac)('stage-moves'), [
        'order_id' => $this->order['id'], 'stage_id' => $this->stages[$stage]['id'], 'lines' => $cells, ...$extra,
    ]);
    $this->scan = fn (string $code, string $stage, array $extra = [], ?string $token = null) => ($this->as)($token ?? $this->floor)->postJson(($this->fac)('bundles/move'), [
        'code' => $code, 'stage_id' => $this->stages[$stage]['id'], ...$extra,
    ]);
    $this->m = fn (int $good, int $rejects = 0) => ['variant' => ['size' => 'M', 'color' => 'Navy'], 'good' => $good, 'rejects' => $rejects];
});

it('moves pieces through the stages: each limited by the one before, own steps refused there, once per tap, voided while the next stage allows', function () {
    Event::fake([StageMoved::class]);
    // 60 M Navy sewn: 58 good, 2 rejects.
    ($this->as)($this->floor)->postJson(($this->fac)('outputs'), ['line_id' => $this->line['id'], 'order_id' => $this->order['id'], 'hour' => 9, 'lines' => [($this->m)(58, 2)]])->assertCreated();

    ($this->move)('sew', [($this->m)(1)])->assertUnprocessable()->assertJsonPath('code', 'stage_counts_elsewhere');
    ($this->move)('wash', [($this->m)(59)])->assertUnprocessable()->assertJsonPath('code', 'over_stage_move')->assertJsonPath('left', 58);
    ($this->move)('wash', [($this->m)(0)])->assertUnprocessable()->assertJsonPath('code', 'no_pieces');
    ($this->move)('wash', [['variant' => ['size' => 'M', 'color' => 'Navy'], 'good' => 1, 'variant_key' => 'M|Navy']])->assertUnprocessable();
    ($this->move)('wash', [($this->m)(1)], ['worked_on' => '2026-11-05'])->assertUnprocessable()->assertJsonPath('code', 'future_date');

    $wash = ($this->move)('wash', [($this->m)(50, 1)], ['line_id' => $this->line['id'], 'op_id' => 'wash-1'])->assertCreated()->json('data');
    expect($wash)->toHaveCount(1)->and($wash[0])->toMatchArray(['variant_key' => 'M|Navy', 'good' => 50, 'rejects' => 1, 'line_id' => $this->line['id'], 'worked_on' => '2026-11-02']);
    ($this->move)('wash', [($this->m)(50, 1)], ['op_id' => 'wash-1'])->assertOk()->assertJsonPath('data.0.id', $wash[0]['id']);
    Event::assertDispatchedTimes(StageMoved::class, 1);
    ($this->move)('wash', [($this->m)(8)])->assertUnprocessable()->assertJsonPath('left', 7);
    ($this->move)('iron', [($this->m)(30)])->assertCreated();

    // In = good of the stage before; WIP = in − good − rejects; the first stage starts from the order (+ over-cut allowance).
    $stages = collect(($this->as)($this->viewer)->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->assertOk()->json('data.stages'))->keyBy('code');
    expect($stages->pluck('takes_moves', 'code')->all())->toBe(['cut' => false, 'sew' => false, 'wash' => true, 'iron' => true, 'pack' => true])
        ->and($stages['cut']['cells']['M|Navy'])->toMatchArray(['good' => 100, 'rejects' => 0])
        ->and($stages['sew']['cells']['M|Navy'])->toBe(['in' => 100, 'good' => 58, 'rejects' => 2, 'wip' => 40])
        ->and($stages['wash']['cells']['M|Navy'])->toBe(['in' => 58, 'good' => 50, 'rejects' => 1, 'wip' => 7])
        ->and($stages['iron']['totals'])->toBe(['in' => 50, 'good' => 30, 'rejects' => 0, 'wip' => 20])
        ->and($stages['pack']['totals'])->toMatchArray(['in' => 30, 'wip' => 30]);

    // Ironing took 30 of washing's 50: a wash entry of 50 cannot go; a smaller one can.
    ($this->as)($this->floor)->postJson(($this->fac)("stage-moves/{$wash[0]['id']}/void"), ['base_version' => 1, 'reason' => 'Wrong lot'])
        ->assertUnprocessable()->assertJsonPath('code', 'over_stage_move');
    $small = ($this->move)('wash', [($this->m)(5)])->assertCreated()->json('data.0');
    ($this->as)($this->floor)->postJson(($this->fac)("stage-moves/{$small['id']}/void"), ['base_version' => 2, 'reason' => 'Wrong lot'])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    ($this->as)($this->floor)->postJson(($this->fac)("stage-moves/{$small['id']}/void"), ['base_version' => 1, 'reason' => 'Wrong lot'])->assertOk()->assertJsonPath('data.void_reason', 'Wrong lot');
    ($this->as)($this->floor)->postJson(($this->fac)("stage-moves/{$small['id']}/void"), ['base_version' => 2, 'reason' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    expect(($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->json('data.stages.2.totals.good'))->toBe(50);

    // The template can change: names and order stay on the same stages; a stage with pieces through it stays.
    $patch = fn (array $stages, int $version) => ($this->as)()->patchJson(($this->fac)("stage-templates/{$this->template['id']}"), ['base_version' => $version, 'stages' => $stages]);
    $keep = [['code' => 'cut', 'name' => ['en' => 'Cutting'], 'counts_as' => 'cut'], ['code' => 'sew', 'name' => ['en' => 'Sewing'], 'counts_as' => 'sew'],
        ['code' => 'wash', 'name' => ['en' => 'Wet wash']], ['code' => 'pack', 'name' => ['en' => 'Packing'], 'counts_as' => 'pack']];
    $patch($keep, 1)->assertStatus(409)->assertJsonPath('code', 'stage_in_use');
    $patch([...array_slice($keep, 0, 3), ['code' => 'iron', 'name' => ['en' => 'Ironing']], $keep[3]], 1)->assertOk();
    $after = collect(($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->json('data.stages'))->keyBy('code');
    expect($after['wash'])->toMatchArray(['id' => $this->stages['wash']['id'], 'name' => 'Wet wash'])->and($after['iron']['totals']['good'])->toBe(30);
});

it('scans bundles stage by stage: sewing output at the sew stage, each stage once, skipping only where the rule lets it, once per scan', function () {
    Event::fake([BundleMoved::class]);
    [$b1, $b2] = [$this->bundles[0], $this->bundles[1]];
    $position = fn (string $code) => ($this->as)($this->viewer)->getJson(($this->fac)('bundles/position?code='.urlencode($code)))->assertOk()->json('data');

    expect($position($b1['code']))->toMatchArray(['at' => ['id' => $this->stages['cut']['id'], 'code' => 'cut', 'name' => 'Cutting', 'counts_as' => 'cut'], 'trail' => []])
        ->and(array_column($position($b1['code'])['next'], 'code'))->toBe(['sew']);
    ($this->scan)($b1['code'], 'wash')->assertStatus(409)->assertJsonPath('code', 'bundle_skips');
    ($this->scan)($b1['code'], 'cut')->assertUnprocessable()->assertJsonPath('code', 'stage_not_scannable');
    ($this->scan)($b1['code'], 'sew')->assertUnprocessable()->assertJsonPath('code', 'line_needed');
    ($this->scan)($b1['code'], 'sew', ['line_id' => $this->line['id'], 'rejects' => 51])->assertUnprocessable()->assertJsonPath('code', 'bundle_rejects');
    ($this->scan)('B-NOPE', 'sew', ['line_id' => $this->line['id']])->assertNotFound()->assertJsonPath('code', 'bundle_not_found');

    // At sewing: an hourly output of the line (this hour in Dhaka: 18).
    $sewn = ($this->scan)($b1['code'], 'sew', ['line_id' => $this->line['id'], 'rejects' => 2, 'op_id' => 'scan-1'])->assertCreated()->json('data');
    expect($sewn)->toMatchArray(['good' => 48, 'rejects' => 2, 'stage_id' => $this->stages['sew']['id'], 'from_stage_id' => null, 'stage_move_id' => null]);
    ($this->scan)($b1['code'], 'sew', ['line_id' => $this->line['id'], 'rejects' => 2, 'op_id' => 'scan-1'])->assertOk()->assertJsonPath('data.id', $sewn['id']);
    $output = ($this->as)()->getJson(($this->fac)('outputs'))->json('data.0');
    expect($output)->toMatchArray(['id' => $sewn['output_id'], 'hour' => 18, 'good' => 48, 'rejects' => 2, 'line_id' => $this->line['id']]);
    ($this->scan)($b1['code'], 'sew', ['line_id' => $this->line['id']])->assertStatus(409)->assertJsonPath('code', 'bundle_passed');

    // At washing: a stage move of the bundle's good pieces.
    $washed = ($this->scan)($b1['code'], 'wash')->assertCreated()->json('data');
    expect($washed)->toMatchArray(['good' => 48, 'rejects' => 0])->and($washed['stage_move_id'])->not->toBeNull()->and($washed['from_stage_id'])->toBe($this->stages['sew']['id']);
    $at = $position($b1['code']);
    expect($at['at']['code'])->toBe('wash')->and(array_column($at['trail'], 'stage_id'))->toBe([$this->stages['sew']['id'], $this->stages['wash']['id']]);
    Event::assertDispatchedTimes(BundleMoved::class, 2);

    // Free order: a bundle may skip washing.
    ($this->scan)($b2['code'], 'sew', ['line_id' => $this->line['id']])->assertCreated();
    expect(array_column($position($b2['code'])['next'], 'code'))->toBe(['wash']);
    orgRule($this->w->c1, 'factory_erp.bundle_stage_order', 'free');
    expect(array_column($position($b2['code'])['next'], 'code'))->toBe(['wash', 'iron', 'pack']);
    // Skipped washing passes its 50 pieces through untouched (marked skipped); sewing itself is never skipped.
    ($this->scan)($b2['code'], 'iron', ['rejects' => 51])->assertUnprocessable()->assertJsonPath('code', 'bundle_rejects');
    expect(($this->scan)($b2['code'], 'iron', ['rejects' => 2])->assertCreated()->json('data.good'))->toBe(48);
    $wash = collect(($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->json('data'));
    expect($wash['stages'][2]['totals'])->toMatchArray(['good' => 98, 'wip' => 0])
        ->and(collect($wash['moves'])->where('skipped', true)->pluck('good')->all())->toBe([50]);
    expect(array_column($position($this->bundles[2]['code'])['next'], 'code'))->toBe(['sew']);

    // Scanned bundles keep their lay.
    ($this->as)($this->floor)->postJson(($this->fac)("orders/{$this->order['id']}/cuttings/{$this->lay['id']}/void"), ['base_version' => $this->lay['version'], 'reason' => 'Wrong'])
        ->assertStatus(409)->assertJsonPath('code', 'bundles_moved_in_use');
    ($this->as)($this->floor)->postJson(($this->fac)("orders/{$this->order['id']}/cuttings/{$this->lay['id']}/bundles"), ['base_version' => $this->lay['version'], 'bundle_size' => 10])
        ->assertStatus(409)->assertJsonPath('code', 'bundles_moved_in_use');

    // Bundles lying at a stage past the rule's days show as idle (the last stage never does).
    $this->travel(4)->days();
    $this->token = orgToken($this->owner, $this->w->c1);
    $board = ($this->as)()->getJson(($this->fac)('wip'))->assertOk()->json('data.0');
    expect(collect($board['stages'])->pluck('idle_bundles', 'code')->all())->toBe(['cut' => 0, 'sew' => 0, 'wash' => 1, 'iron' => 1, 'pack' => 0])
        ->and(collect($board['stages'])->firstWhere('code', 'sew'))->toMatchArray(['in' => 140, 'good' => 98, 'rejects' => 2, 'wip' => 40]);
    orgRule($this->w->c1, 'factory_erp.wip_idle_warn_days', 5);
    expect(collect(($this->as)()->getJson(($this->fac)('wip'))->json('data.0.stages'))->sum('idle_bundles'))->toBe(0);
});

it('writes line stops: whole or open then ended, one open stop a line, past midnight, never in the future; left out of efficiency', function () {
    Event::fake([DowntimeRecorded::class]);
    $reasons = collect(($this->as)($this->viewer)->getJson(($this->fac)('downtime-reasons'))->assertOk()->json('data'))->keyBy('code');
    expect($reasons)->toHaveCount(8)->and($reasons['POWER'])->toMatchArray(['category' => 'power', 'name' => 'Power cut', 'is_active' => true]);
    $stop = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->floor)->postJson(($this->fac)('downtimes'), ['line_id' => $this->line['id'], 'reason_id' => $reasons['POWER']['id'], ...$data]);

    // 10:00–10:45 Dhaka = 04:00–04:45 UTC.
    $whole = $stop(['started_at' => '10:00', 'ended_at' => '10:45', 'machine_ref' => 'M-12', 'op_id' => 'stop-1'])->assertCreated()->json('data');
    expect($whole)->toMatchArray(['minutes' => 45, 'open' => false, 'started_at' => '2026-11-02T04:00:00+00:00', 'ended_at' => '2026-11-02T04:45:00+00:00', 'machine_ref' => 'M-12']);
    $stop(['started_at' => '10:00', 'ended_at' => '10:45', 'op_id' => 'stop-1'])->assertOk()->assertJsonPath('data.id', $whole['id']);
    Event::assertDispatched(DowntimeRecorded::class, fn (DowntimeRecorded $event) => $event->minutes === 45 && $event->machineRef === 'M-12');

    $stop(['started_at' => '23:30'])->assertUnprocessable()->assertJsonPath('code', 'downtime_times');
    $stop(['started_at' => '17:00', 'ended_at' => '01:00'])->assertUnprocessable()->assertJsonPath('code', 'downtime_times');
    $stop(['started_at' => '10:00', 'ended_at' => '10:00'])->assertUnprocessable()->assertJsonPath('code', 'downtime_times');
    $stop(['started_at' => '9:00'])->assertUnprocessable();

    // Down now, then running again.
    $open = $stop(['started_at' => '16:00', 'note' => 'Generator'])->assertCreated()->json('data');
    expect($open)->toMatchArray(['open' => true, 'minutes' => null]);
    $stop(['started_at' => '16:30'])->assertStatus(409)->assertJsonPath('code', 'line_already_down');
    ($this->as)($this->floor)->postJson(($this->fac)("downtimes/{$open['id']}/end"), ['base_version' => 1, 'ended_at' => '18:30'])->assertUnprocessable()->assertJsonPath('code', 'downtime_times');
    $ended = ($this->as)($this->floor)->postJson(($this->fac)("downtimes/{$open['id']}/end"), ['base_version' => 1, 'ended_at' => '16:30'])->assertOk()->json('data');
    expect($ended)->toMatchArray(['open' => false, 'minutes' => 30, 'version' => 2]);
    ($this->as)($this->floor)->postJson(($this->fac)("downtimes/{$open['id']}/end"), ['base_version' => 2])->assertStatus(409)->assertJsonPath('code', 'wrong_status');

    // A night stop 23:30 the day before runs past midnight.
    $night = $stop(['worked_on' => '2026-11-01', 'started_at' => '23:30', 'ended_at' => '00:15'])->assertCreated()->json('data');
    expect($night['minutes'])->toBe(45);

    // Efficiency: 20 operators × (480 − 75) minutes; lost time 75 ÷ 480.
    ($this->as)($this->floor)->postJson(($this->fac)('line-days'), ['line_id' => $this->line['id'], 'operators' => 20, 'minutes' => 480])->assertCreated();
    $day = fn () => ($this->as)()->getJson(($this->fac)('outputs'))->json('meta.efficiency')[$this->line['id']];
    expect($day())->toMatchArray(['available' => 8100, 'downtime' => 75, 'npt_bp' => 1562]);
    ($this->as)($this->floor)->postJson(($this->fac)("downtimes/{$ended['id']}/void"), ['base_version' => 2, 'reason' => 'Was a test'])->assertOk()->assertJsonPath('data.void_reason', 'Was a test');
    expect($day())->toMatchArray(['available' => 8700, 'downtime' => 45, 'npt_bp' => 937]);
    expect(collect(($this->as)($this->viewer)->getJson(($this->fac)('downtimes'))->assertOk()->json('data'))->pluck('minutes')->all())->toBe([30, 45]);

    // Reasons: the manager adds and switches off; a switched-off one is not picked.
    $mine = ($this->as)()->postJson(($this->fac)('downtime-reasons'), ['code' => 'flood', 'name' => ['en' => 'Flooding', 'bn' => 'পানি'], 'category' => 'other'])->assertCreated()->json('data');
    expect($mine)->toMatchArray(['code' => 'FLOOD', 'sort_order' => 9]);
    ($this->as)()->postJson(($this->fac)('downtime-reasons'), ['code' => 'FLOOD', 'name' => ['en' => 'Again'], 'category' => 'other'])->assertUnprocessable()->assertJsonPath('code', 'reason_code_taken');
    ($this->as)()->postJson(($this->fac)('downtime-reasons'), ['code' => 'X', 'name' => ['en' => 'Xx'], 'category' => 'weather'])->assertUnprocessable();
    ($this->as)()->patchJson(($this->fac)("downtime-reasons/{$mine['id']}"), ['base_version' => 1, 'is_active' => false])->assertOk();
    $stop(['reason_id' => $mine['id'], 'started_at' => '12:00', 'ended_at' => '12:10'])->assertUnprocessable()->assertJsonPath('code', 'reason_off');
    ($this->as)($this->floor)->postJson(($this->fac)('downtime-reasons'), ['code' => 'Y', 'name' => ['en' => 'Yy'], 'category' => 'other'])->assertForbidden();
});

it('takes stage entries, bundle scans and line stops written offline, once, checked again when they arrive', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    $phone = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.produce', 'offline_mode.use'], 'Floor phone')), $this->w->c1);
    $device = ($this->as)($phone)->postJson('/api/offline/devices', ['name' => 'Floor phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($phone)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (string $kind, array $data) => ['op_id' => (string) Str::ulid(), 'kind' => $kind, 'action' => 'create', 'made_at' => '2026-11-02T11:30:00+00:00', 'lease_id' => $device['lease_id'], 'data' => $data];
    $reason = ($this->as)()->getJson(($this->fac)('downtime-reasons'))->json('data.0.id');

    $scan = $op('factory_erp.bundle_move', ['code' => $this->bundles[0]['code'], 'stage_id' => $this->stages['sew']['id'], 'line_id' => $this->line['id'], 'hour' => 17]);
    $wash = $op('factory_erp.stage_move', ['order_id' => $this->order['id'], 'stage_id' => $this->stages['wash']['id'], 'lines' => [($this->m)(50)]]);
    $tooMany = $op('factory_erp.stage_move', ['order_id' => $this->order['id'], 'stage_id' => $this->stages['wash']['id'], 'lines' => [($this->m)(1)]]);
    $stop = $op('factory_erp.downtime', ['line_id' => $this->line['id'], 'reason_id' => $reason, 'started_at' => '15:00', 'ended_at' => '15:20']);
    $results = $sync([$scan, $wash, $tooMany, $stop])->assertOk()->json('results');
    expect($results[$scan['op_id']]['status'])->toBe('applied')
        ->and($results[$wash['op_id']]['status'])->toBe('applied')
        ->and($results[$tooMany['op_id']])->toMatchArray(['status' => 'rejected', 'code' => 'over_stage_move'])
        ->and($results[$stop['op_id']]['status'])->toBe('applied');
    $again = $sync([$scan, $wash])->assertOk()->json('results');
    expect($again[$scan['op_id']]['record_id'])->toBe($results[$scan['op_id']]['record_id'])
        ->and($again[$wash['op_id']]['record_id'])->toBe($results[$wash['op_id']]['record_id']);
    $stages = collect(($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->json('data.stages'))->keyBy('code');
    expect($stages['sew']['totals']['good'])->toBe(50)->and($stages['wash']['totals']['good'])->toBe(50);
});

it('keeps the shop floor to its permission, the module being on, and its company and partner', function () {
    $code = $this->bundles[0]['code'];
    $reason = ($this->as)()->getJson(($this->fac)('downtime-reasons'))->json('data.0.id');
    $stop = ($this->as)($this->floor)->postJson(($this->fac)('downtimes'), ['line_id' => $this->line['id'], 'reason_id' => $reason, 'started_at' => '16:00'])->assertCreated()->json('data');

    // Read only: no entries, scans or stops.
    ($this->move)('wash', [($this->m)(1)], token: $this->viewer)->assertForbidden();
    ($this->scan)($code, 'sew', ['line_id' => $this->line['id']], $this->viewer)->assertForbidden();
    ($this->as)($this->viewer)->postJson(($this->fac)('downtimes'), ['line_id' => $this->line['id'], 'reason_id' => $reason, 'started_at' => '16:00'])->assertForbidden();
    ($this->as)($this->viewer)->postJson(($this->fac)("downtimes/{$stop['id']}/end"), ['base_version' => 1])->assertForbidden();
    ($this->as)($this->viewer)->getJson(($this->fac)('wip'))->assertOk();

    // Another company of the partner, and another partner's client: the same 404.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.produce'], 'Elsewhere')), $this->w->c2);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.produce'], 'Other partner')), $this->w->c4);
    foreach ([[$c2, $this->w->c2], [$c4, $this->w->c4]] as [$token, $unit]) {
        ($this->as)($token)->getJson(($this->fac)("orders/{$this->order['id']}/stages", $unit))->assertNotFound();
        ($this->as)($token)->getJson(($this->fac)('bundles/position?code='.urlencode($code), $unit))->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('bundles/move', $unit), ['code' => $code, 'stage_id' => $this->stages['sew']['id'], 'line_id' => $this->line['id']])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('stage-moves', $unit), ['order_id' => $this->order['id'], 'stage_id' => $this->stages['wash']['id'], 'lines' => [($this->m)(1)]])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("downtimes/{$stop['id']}/end", $unit), ['base_version' => 1])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('downtimes', $unit), ['line_id' => $this->line['id'], 'reason_id' => $reason, 'started_at' => '16:00'])->assertUnprocessable()->assertJsonPath('code', 'line_off');
        expect(($this->as)($token)->getJson(($this->fac)('wip', $unit))->assertOk()->json('data'))->toBe([])
            ->and(($this->as)($token)->getJson(($this->fac)('downtimes', $unit))->assertOk()->json('data'))->toBe([]);
    }
    ($this->as)($c4)->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->assertNotFound();

    // Module off: refused; data kept.
    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)()->getJson(($this->fac)('wip'))->assertForbidden();
    ($this->scan)($code, 'sew', ['line_id' => $this->line['id']])->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Test');
    expect(($this->as)()->getJson(($this->fac)('downtimes'))->json('data'))->toHaveCount(1);
});
