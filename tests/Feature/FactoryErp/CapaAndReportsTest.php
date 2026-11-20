<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\FactoryErp\Events\CapaClosed;
use Modules\FactoryErp\Events\CapaOpened;

/*
 * MF-7 part 3: corrective and preventive actions (open → done → closed by a
 * manager who is not the owner; reopen, cancel; due by rule, overdue in
 * the bell), opened after a failure by rule (off, suggest, auto), and the
 * quality reports (defect Pareto, supplier pass rate, DHU trend);
 * permission, module off, company and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 04:00:00', 'UTC'));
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
    $c1 = $this->w->c1;
    $this->owner = createMember($c1);
    $this->token = orgToken($this->owner, $c1);
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->fac = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/factory/{$path}";
    setUpBooks($this, $this->token, $c1, ['template' => 'factory'])->assertCreated();
    $this->qcUser = staffWithRoles($c1, makeRole($c1, ['factory_erp.view', 'factory_erp.qc'], 'QC inspector'));
    $this->qc = orgToken($this->qcUser, $c1);
    $this->managerUser = staffWithRoles($c1, makeRole($c1, ['factory_erp.view', 'factory_erp.qc', 'factory_erp.manage'], 'QC manager'));
    $this->manager = orgToken($this->managerUser, $c1);
    $this->viewerUser = staffWithRoles($c1, makeRole($c1, ['factory_erp.view'], 'Viewer'));
    $this->viewer = orgToken($this->viewerUser, $c1);

    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->token, $c1);
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-2611', 'name' => 'Polo', 'attribute_set_id' => $garment, 'variant_values' => ['size' => ['M'], 'color' => ['Navy']]])
        ->assertCreated()->json('data');
    $this->order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 1000]]])
        ->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/confirm"), ['base_version' => 1])->assertOk();
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/cuttings"), ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 1000]]])->assertCreated();
    $this->line = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'L-01', 'name' => 'Line 1'])->assertCreated()->json('data');
    $this->line2 = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'L-02', 'name' => 'Line 2'])->assertCreated()->json('data');
    $this->types = collect(($this->as)()->getJson(($this->fac)('defect-types'))->assertOk()->json('data'))->keyBy('code');
    $this->defects = fn (array $counts) => collect($counts)->map(fn (int $count, string $code) => ['defect_type_id' => $this->types[$code]['id'], 'count' => $count])->values()->all();
    $this->inspect = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->qc)->postJson(($this->fac)('inspections'), ['order_id' => $this->order['id'], ...$data]);
    $this->failFinal = fn () => ($this->inspect)(['kind' => 'final', 'lot_size' => 1000, 'defects' => ($this->defects)(['SKIP' => 9])])->assertCreated();
    $this->capa = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->qc)->postJson(($this->fac)('capas'), [
        'title' => 'Broken stitches on line 1', 'problem' => 'Many broken stitches at end-line.', 'owner_id' => $this->managerUser->id, ...$data,
    ]);
    $this->act = fn (array $capa, string $action, array $data = [], ?string $token = null) => ($this->as)($token ?? $this->manager)
        ->postJson(($this->fac)("capas/{$capa['id']}/{$action}"), ['base_version' => $capa['version'], ...$data]);
});

it('opens a CAPA with a numbered record and a due day by rule, and closes it only by a manager who is not the owner', function () {
    Event::fake([CapaOpened::class, CapaClosed::class]);
    $capa = ($this->capa)(['op_id' => 'capa-1'])->assertCreated()->json('data');
    expect($capa)->toMatchArray(['number' => 'CAPA-2026-00001', 'status' => 'open', 'source_kind' => 'manual', 'source_id' => null, 'due_on' => '2026-11-09',
        'owner_id' => $this->managerUser->id, 'owner_name' => $this->managerUser->name, 'overdue' => false, 'source' => null]);
    ($this->capa)(['op_id' => 'capa-1'])->assertOk()->assertJsonPath('data.id', $capa['id']);
    Event::assertDispatchedTimes(CapaOpened::class, 1);

    // Owner from another company, due day in the past, unknown fields.
    ($this->capa)(['owner_id' => createMember($this->w->c2)->id])->assertUnprocessable()->assertJsonValidationErrors('owner_id');
    ($this->capa)(['due_on' => '2026-11-01'])->assertUnprocessable()->assertJsonValidationErrors('due_on');
    ($this->capa)(['status' => 'closed'])->assertUnprocessable();
    ($this->capa)([], $this->viewer)->assertForbidden();

    $capa = ($this->as)($this->qc)->patchJson(($this->fac)("capas/{$capa['id']}"), ['base_version' => 1, 'due_on' => '2026-11-12', 'root_cause' => 'Needle worn out'])
        ->assertOk()->json('data');
    expect($capa)->toMatchArray(['due_on' => '2026-11-12', 'root_cause' => 'Needle worn out', 'version' => 2]);
    // Done needs the root cause and the fix.
    ($this->act)($capa, 'done', [], $this->qc)->assertUnprocessable()->assertJsonValidationErrors('corrective');
    $capa = ($this->act)($capa, 'done', ['corrective' => 'Needles changed on all machines', 'preventive' => 'Change needles every week'], $this->qc)->assertOk()->json('data');
    expect($capa)->toMatchArray(['status' => 'done', 'done_by' => $this->qcUser->id, 'preventive' => 'Change needles every week']);

    // Maker-checker: QC may not close; the owner (a manager) may not close it either.
    ($this->act)($capa, 'close', [], $this->qc)->assertForbidden();
    ($this->act)($capa, 'close')->assertForbidden()->assertJsonPath('code', 'capa_owner_cannot_close');
    $closed = ($this->act)($capa, 'close', ['note' => 'Checked on the floor'], $this->token)->assertOk()->json('data');
    expect($closed)->toMatchArray(['status' => 'closed', 'closed_by' => $this->owner->id, 'close_note' => 'Checked on the floor']);
    Event::assertDispatchedTimes(CapaClosed::class, 1);
    ($this->act)($closed, 'cancel', ['reason' => 'Too late'])->assertStatus(409);
    expect(AuditLog::query()->where('action', 'like', 'factory_erp.capa_%')->pluck('action')->all())
        ->toContain('factory_erp.capa_opened', 'factory_erp.capa_changed', 'factory_erp.capa_done', 'factory_erp.capa_closed');
});

it('reopens a fix that did not hold, cancels with a reason, and shows overdue ones in the list, the QC page and the bell', function () {
    $capa = ($this->capa)(['root_cause' => 'Worn needle', 'corrective' => 'New needle'])->assertCreated()->json('data');
    $capa = ($this->act)($capa, 'done', [], $this->qc)->assertOk()->json('data');
    ($this->act)($capa, 'reopen', [], $this->token)->assertUnprocessable()->assertJsonValidationErrors('note');
    $capa = ($this->act)($capa, 'reopen', ['note' => 'Still breaking on line 1'], $this->token)->assertOk()->json('data');
    expect($capa)->toMatchArray(['status' => 'open', 'done_by' => null, 'close_note' => 'Still breaking on line 1']);
    ($this->act)($capa, 'cancel', ['reason' => 'Duplicate'], $this->qc)->assertForbidden();
    $other = ($this->capa)(['title' => 'Oil spots'])->assertCreated()->json('data');
    ($this->act)($other, 'cancel', ['reason' => 'Written twice'])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $bell = fn (?string $token = null) => collect(($this->as)($token ?? $this->qc)->getJson('/api/attention')->assertOk()->json('data'))->pluck('key')->all();
    expect($bell())->not->toContain('factory_erp.capa_overdue');
    $this->travelTo(CarbonImmutable::parse('2026-11-12 04:00:00', 'UTC'));
    // Tokens are short-lived: sign in again on the later day.
    $this->qc = orgToken($this->qcUser, $this->w->c1);
    $this->viewer = orgToken($this->viewerUser, $this->w->c1);
    expect($bell())->toContain('factory_erp.capa_overdue')->and($bell($this->viewer))->not->toContain('factory_erp.capa_overdue');
    $list = ($this->as)($this->viewer)->getJson(($this->fac)('capas?status=overdue'))->assertOk();
    expect($list->json('data.*.id'))->toBe([$capa['id']])->and($list->json('data.0.overdue'))->toBeTrue()->and($list->json('meta.overdue'))->toBe(1)
        ->and($list->json('meta.people'))->toBe([])
        ->and(($this->as)($this->viewer)->getJson(($this->fac)('capas?status=cancelled'))->json('data.*.id'))->toBe([$other['id']])
        ->and(($this->as)($this->qc)->getJson(($this->fac)('inspections'))->json('meta.capa_overdue'))->toBe(1)
        ->and(collect(($this->as)($this->qc)->getJson(($this->fac)('capas'))->json('meta.people'))->pluck('id')->all())->toContain($this->managerUser->id, $this->qcUser->id);
});

it('suggests a CAPA after a failure by default, opens one at once on auto, and keeps one per problem', function () {
    $failed = ($this->failFinal)();
    expect($failed->json('meta.capa'))->toBe(['mode' => 'suggest', 'capa_id' => null, 'number' => null]);
    expect(($this->inspect)(['kind' => 'final', 'lot_size' => 1000])->json('meta.capa'))->toBeNull();

    $capa = ($this->capa)(['source_kind' => 'inspection', 'source_id' => $failed->json('data.id')])->assertCreated()->json('data');
    expect($capa['source'])->toMatchArray(['kind' => 'final', 'order' => $this->order['number'], 'result' => 'fail']);
    ($this->capa)(['source_kind' => 'inspection', 'source_id' => $failed->json('data.id')])->assertStatus(409)->assertJsonPath('code', 'capa_exists')->assertJsonPath('capa_id', $capa['id']);
    ($this->capa)(['source_kind' => 'inspection'])->assertUnprocessable()->assertJsonValidationErrors('source_id');

    orgRule($this->w->c1, 'factory_erp.capa_on_fail', 'auto');
    $auto = ($this->failFinal)()->json('meta.capa');
    expect($auto['mode'])->toBe('auto')->and($auto['capa_id'])->not->toBeNull();
    expect(($this->as)($this->qc)->getJson(($this->fac)("capas/{$auto['capa_id']}"))->assertOk()->json('data'))
        ->toMatchArray(['source_kind' => 'inspection', 'owner_id' => $this->qcUser->id, 'due_on' => '2026-11-09', 'title' => "Final inspection of {$this->order['number']} failed"]);

    // Inline: the second red in a row on one operator opens one.
    $red = fn () => ($this->as)($this->qc)->postJson(($this->fac)('inline'), ['line_id' => $this->line['id'], 'order_id' => $this->order['id'], 'defects' => ($this->defects)(['SKIP' => 2])])->assertCreated();
    expect($red()->json('meta.capa'))->toBeNull();
    $second = $red();
    expect($second->json('meta.capa.mode'))->toBe('auto')->and($second->json('meta.capa.capa_id'))->not->toBeNull();

    orgRule($this->w->c1, 'factory_erp.capa_on_fail', 'off');
    expect(($this->failFinal)()->json('meta.capa'))->toBeNull();
    expect(($this->as)($this->qc)->getJson(($this->fac)('capas'))->json('data'))->toHaveCount(3);
});

it('reports the defect Pareto, the DHU trend per line and the supplier pass rate', function () {
    ($this->inspect)(['kind' => 'endline', 'line_id' => $this->line['id'], 'checked' => 100, 'defects' => ($this->defects)(['SKIP' => 6, 'SPOT' => 2])])->assertCreated();
    ($this->inspect)(['kind' => 'endline', 'line_id' => $this->line2['id'], 'checked' => 50, 'defects' => ($this->defects)(['OPEN' => 1])])->assertCreated();
    ($this->as)($this->qc)->postJson(($this->fac)('inline'), ['line_id' => $this->line['id'], 'order_id' => $this->order['id'], 'defects' => ($this->defects)(['SKIP' => 1])])->assertCreated();
    $voided = ($this->inspect)(['kind' => 'endline', 'line_id' => $this->line['id'], 'checked' => 10, 'defects' => ($this->defects)(['OPEN' => 9])])->assertCreated()->json('data');
    ($this->as)($this->qc)->postJson(($this->fac)("inspections/{$voided['id']}/void"), ['base_version' => 1, 'reason' => 'Wrong order'])->assertOk();
    ($this->inspect)(['kind' => 'endline', 'line_id' => $this->line['id'], 'inspected_on' => '2026-11-01', 'checked' => 100, 'defects' => ($this->defects)(['SKIP' => 1])])->assertCreated();

    $pareto = ($this->as)($this->viewer)->getJson(($this->fac)('qc/reports/pareto'))->assertOk()->json();
    expect($pareto['data']['total'])->toBe(11)
        ->and(collect($pareto['data']['rows'])->map(fn ($row) => [$row['code'], $row['count'], $row['cumulative_bp']])->all())->toBe([['SKIP', 8, 7272], ['SPOT', 2, 9090], ['OPEN', 1, 10000]])
        ->and($pareto['meta'])->toMatchArray(['from' => '2026-10-04', 'to' => '2026-11-02']);
    expect(($this->as)($this->viewer)->getJson(($this->fac)("qc/reports/pareto?line_id={$this->line2['id']}"))->json('data.rows.*.code'))->toBe(['OPEN']);

    $dhu = collect(($this->as)($this->viewer)->getJson(($this->fac)('qc/reports/dhu'))->assertOk()->json('data'))->keyBy('code');
    expect($dhu['L-01'])->toMatchArray(['checked' => 200, 'defects' => 9, 'dhu_bp' => 450])
        ->and($dhu['L-01']['days'])->toBe([['date' => '2026-11-01', 'checked' => 100, 'defects' => 1, 'dhu_bp' => 100], ['date' => '2026-11-02', 'checked' => 100, 'defects' => 8, 'dhu_bp' => 800]])
        ->and($dhu['L-02']['dhu_bp'])->toBe(200);

    // Incoming lots by supplier.
    $c1 = $this->w->c1;
    $keeper = orgToken(staffWithRoles($c1, makeRole($c1, ['inventory.view', 'inventory.manage'], 'Store keeper')), $c1);
    $books = orgToken(staffWithRoles($c1, makeRole($c1, ['accounting.view', 'accounting.buy', 'accounting.sell'], 'Books')), $c1);
    $pcs = ($this->as)($keeper)->postJson("/api/organizations/{$c1->id}/inventory/units", ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0])->assertCreated()->json('data');
    $button = ($this->as)($keeper)->postJson("/api/organizations/{$c1->id}/inventory/items", ['sku' => 'BTN-18L', 'name' => ['en' => 'Button'], 'unit_id' => $pcs['id'], 'kind' => 'stock'])->assertCreated()->json('data');
    $vendor = fn (string $name) => ($this->as)($books)->postJson("/api/organizations/{$c1->id}/accounting/parties", ['name' => $name, 'is_vendor' => true])->assertCreated()->json('data.id');
    [$good, $bad] = [$vendor('Good Trims'), $vendor('Bad Trims')];
    $lot = fn (string $supplier, string $result) => ($this->as)($this->qc)->postJson(($this->fac)('incoming'), ['method' => 'visual', 'item_id' => $button['id'], 'supplier_party_id' => $supplier,
        'lot_size' => 100, 'sample' => 10, 'result' => $result])->assertCreated();
    $lot($good, 'pass');
    $lot($good, 'pass');
    $lot($bad, 'pass');
    $lot($bad, 'fail');
    expect(($this->as)($this->viewer)->getJson(($this->fac)('qc/reports/suppliers'))->assertOk()->json('data'))->toBe([
        ['supplier_party_id' => $bad, 'name' => 'Bad Trims', 'lots' => 2, 'passed' => 1, 'failed' => 1, 'rejected' => 0, 'pass_rate_bp' => 5000],
        ['supplier_party_id' => $good, 'name' => 'Good Trims', 'lots' => 2, 'passed' => 2, 'failed' => 0, 'rejected' => 0, 'pass_rate_bp' => 10000],
    ]);

    ($this->as)($this->viewer)->getJson(($this->fac)('qc/reports/pareto?from=2026-11-03&to=2026-11-01'))->assertUnprocessable()->assertJsonValidationErrors('from');
    ($this->as)($this->viewer)->getJson(($this->fac)('qc/reports/pareto?from=2025-01-01&to=2026-11-01'))->assertUnprocessable();
    ($this->as)($this->viewer)->getJson(($this->fac)('qc/reports/costs'))->assertNotFound()->assertJsonPath('code', 'report_not_found');
});

it('keeps CAPAs and reports to their permission, the module being on, and their company and partner', function () {
    $capa = ($this->capa)([])->assertCreated()->json('data');
    ($this->inspect)(['kind' => 'endline', 'line_id' => $this->line['id'], 'checked' => 100, 'defects' => ($this->defects)(['SKIP' => 6])])->assertCreated();

    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.qc', 'factory_erp.manage'], 'Elsewhere')), $this->w->c2);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.qc', 'factory_erp.manage'], 'Other partner')), $this->w->c4);
    foreach ([[$c2, $this->w->c2], [$c4, $this->w->c4]] as [$token, $unit]) {
        ($this->as)($token)->getJson(($this->fac)("capas/{$capa['id']}", $unit))->assertNotFound();
        ($this->as)($token)->patchJson(($this->fac)("capas/{$capa['id']}", $unit), ['base_version' => 1, 'title' => 'Mine now'])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("capas/{$capa['id']}/cancel", $unit), ['base_version' => 1, 'reason' => 'Not mine'])->assertNotFound();
        expect(($this->as)($token)->getJson(($this->fac)('capas', $unit))->assertOk()->json('data'))->toBe([])
            ->and(($this->as)($token)->getJson(($this->fac)('qc/reports/pareto', $unit))->assertOk()->json('data.total'))->toBe(0)
            ->and(($this->as)($token)->getJson(($this->fac)('qc/reports/dhu', $unit))->json('data'))->toBe([]);
    }
    // A problem's record from another company cannot be pointed at.
    $theirs = ($this->failFinal)()->json('data.id');
    ($this->as)($c2)->postJson(($this->fac)('capas', $this->w->c2), ['title' => 'Theirs', 'problem' => 'Their check', 'owner_id' => $this->managerUser->id,
        'source_kind' => 'inspection', 'source_id' => $theirs])->assertNotFound()->assertJsonPath('code', 'capa_source_not_found');

    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)($this->qc)->getJson(($this->fac)('capas'))->assertForbidden();
    ($this->as)($this->qc)->getJson(($this->fac)('qc/reports/pareto'))->assertForbidden();
    ($this->capa)([])->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Test');
    expect(($this->as)($this->qc)->getJson(($this->fac)('capas'))->json('data'))->toHaveCount(1);
});
