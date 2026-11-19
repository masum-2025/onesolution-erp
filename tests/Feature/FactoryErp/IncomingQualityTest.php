<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\FactoryErp\Events\IncomingDecided;
use Modules\FactoryErp\Events\IncomingInspected;
use Modules\FactoryErp\Services\IncomingQuality;

/*
 * MF-7 part 1: incoming inspection. 4-point rolls (points per 100 sq yd or
 * m², roll and lot results by rule), AQL sample and by-eye checks, the
 * decision (a failed lot taken only by a manager), voids, goods receipts
 * from Procurement, failed rolls in the cutting room (warn or block),
 * offline entries; permission, module off, company and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 06:00:00', 'UTC'));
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

    $c1 = $this->w->c1;
    $this->keeper = orgToken(staffWithRoles($c1, makeRole($c1, ['inventory.view', 'inventory.manage'], 'Store keeper')), $c1);
    $this->qc = orgToken(staffWithRoles($c1, makeRole($c1, ['factory_erp.view', 'factory_erp.qc'], 'QC inspector')), $c1);
    $this->manager = orgToken(staffWithRoles($c1, makeRole($c1, ['factory_erp.view', 'factory_erp.qc', 'factory_erp.manage'], 'Factory manager')), $c1);
    $this->viewer = orgToken(staffWithRoles($c1, makeRole($c1, ['factory_erp.view'], 'Viewer')), $c1);
    $this->books = orgToken(staffWithRoles($c1, makeRole($c1, ['accounting.view', 'accounting.buy', 'accounting.sell'], 'Books')), $c1);
    $inv = fn (string $path, array $data) => ($this->as)($this->keeper)->postJson("/api/organizations/{$c1->id}/inventory/{$path}", $data)->assertCreated()->json('data');
    $yard = $inv('units', ['code' => 'YRD', 'name' => ['en' => 'Yard'], 'decimals' => 3]);
    $pcs = $inv('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->fabric = $inv('items', ['sku' => 'FAB-JERSEY', 'name' => ['en' => 'Single jersey'], 'unit_id' => $yard['id'], 'kind' => 'stock']);
    $this->button = $inv('items', ['sku' => 'BTN-18L', 'name' => ['en' => 'Button 18L'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $this->main = $inv('warehouses', ['code' => 'MAIN', 'name' => ['en' => 'Main store'], 'unit_id' => $c1->id]);
    $party = fn (array $data) => ($this->as)($this->books)->postJson("/api/organizations/{$c1->id}/accounting/parties", $data)->assertCreated()->json('data.id');
    $this->mill = $party(['name' => 'Padma Knit Mill', 'is_vendor' => true]);
    $this->customer = $party(['name' => 'Walk-in buyer', 'is_customer' => true, 'is_vendor' => false]);

    $types = collect(($this->as)($this->qc)->getJson(($this->fac)('incoming'))->assertOk()->json('meta.defect_types'))->keyBy('code');
    $this->types = $types;
    // A 60" wide, 100 yd roll: 166.67 sq yd, so points × 0.6 per 100 sq yd.
    $this->roll = fn (string $no, array $defects, array $extra = []) => ['roll_no' => $no, 'width_milli' => 60000, 'length_milli' => 100000, 'defects' => $defects, ...$extra];
    $this->fourPoint = fn (array $rolls, array $extra = [], ?string $token = null) => ($this->as)($token ?? $this->qc)->postJson(($this->fac)('incoming'), [
        'method' => 'four_point', 'item_id' => $this->fabric['id'], 'supplier_party_id' => $this->mill, 'lot_no' => 'LOT-7', 'lot_size' => 20, 'rolls' => $rolls, ...$extra,
    ]);
    $this->decide = fn (array $inspection, array $data, ?string $token = null) => ($this->as)($token ?? $this->qc)
        ->postJson(($this->fac)("incoming/{$inspection['id']}/decide"), ['base_version' => $inspection['version'], ...$data]);
    // Roll A: 5 holes of 4 points + 10 slubs of 1 = 30 points (18.00); roll B: 10 × 4 + 10 × 3 = 70 points (42.00).
    $this->rollA = ($this->roll)('A-01', [['defect_type_id' => $types['HOLE']['id'], 'p4' => 5], ['defect_type_id' => $types['SLUB']['id'], 'p1' => 10]], ['shade' => 'A']);
    $this->rollB = ($this->roll)('A-02', [['defect_type_id' => $types['HOLE']['id'], 'p4' => 10], ['defect_type_id' => $types['SHADE']['id'], 'p3' => 10]]);
});

it('checks fabric by the 4-point system: points per 100 sq yd per roll, the lot fails on a failed roll, a manager takes it anyway', function () {
    Event::fake([IncomingInspected::class, IncomingDecided::class]);
    expect($this->types->keys()->all())->toContain('HOLE', 'SLUB', 'SHADE', 'SPOT')->not->toContain('SKIP');

    $inspection = ($this->fourPoint)([$this->rollA, $this->rollB], ['op_id' => 'iqc-1'])->assertCreated()->json('data');
    expect($inspection)->toMatchArray(['number' => 'IQC-2026-00001', 'method' => 'four_point', 'basis' => 'sq_yd', 'lot_size' => 20, 'sample' => 2, 'points_max' => 40,
        'points' => 100, 'defects' => 35, 'points_per_100_bp' => 3000, 'result' => 'fail', 'decision' => null, 'lot_no' => 'LOT-7', 'inspected_on' => '2026-11-02',
        'item' => ['id' => $this->fabric['id'], 'sku' => 'FAB-JERSEY', 'name' => 'Single jersey'], 'supplier' => ['id' => $this->mill, 'name' => 'Padma Knit Mill']])
        ->and(collect($inspection['rolls'])->map(fn ($roll) => [$roll['roll_no'], $roll['points'], $roll['points_per_100_bp'], $roll['result']])->all())
        ->toBe([['A-01', 30, 1800, 'pass'], ['A-02', 70, 4200, 'fail']])
        ->and(collect($inspection['by_type'])->firstWhere('defect_type_id', $this->types['HOLE']['id']))->toMatchArray(['count' => 15, 'points' => 60]);
    // Once per tap.
    expect(($this->fourPoint)([$this->rollA, $this->rollB], ['op_id' => 'iqc-1'])->assertOk()->json('data.id'))->toBe($inspection['id']);
    Event::assertDispatchedTimes(IncomingInspected::class, 1);
    $list = ($this->as)($this->viewer)->getJson(($this->fac)('incoming?decision=pending'))->assertOk()->json();
    expect(collect($list['data'])->pluck('id')->all())->toBe([$inspection['id']])
        ->and($list['meta']['pending'])->toBe(1)
        ->and($list['meta']['settings'])->toMatchArray(['basis' => 'sq_yd', 'points_max' => 40, 'lot_fail' => 'any_roll', 'sample_percent' => 10, 'failed_roll_in_lay' => 'warn']);

    // QC holds or rejects with a reason; only a manager accepts a failed lot.
    ($this->decide)($inspection, ['decision' => 'hold'])->assertUnprocessable();
    ($this->decide)($inspection, ['decision' => 'deviation', 'note' => 'Buyer agreed'])->assertForbidden()->assertJsonPath('code', 'failed_lot_needs_manager');
    $held = ($this->decide)($inspection, ['decision' => 'hold', 'note' => 'Waiting for the mill'])->assertOk()->json('data');
    ($this->decide)($inspection, ['decision' => 'reject', 'note' => 'Old version'])->assertStatus(409);
    $taken = ($this->decide)($held, ['decision' => 'deviation', 'note' => 'Buyer agreed by e-mail'], $this->manager)->assertOk()->json('data');
    expect($taken)->toMatchArray(['decision' => 'deviation', 'decision_note' => 'Buyer agreed by e-mail', 'version' => 3]);
    Event::assertDispatchedTimes(IncomingDecided::class, 2);

    // By the average of all rolls (30.00) the same lot passes and is taken at once.
    orgRule($this->w->c1, 'factory_erp.fabric_lot_fail', 'average');
    expect(($this->fourPoint)([$this->rollA, $this->rollB])->assertCreated()->json('data'))->toMatchArray(['number' => 'IQC-2026-00002', 'result' => 'pass', 'decision' => 'accept']);
    // A tighter buyer: 28 points; per 100 m² (150 cm × 100 m): 30 points = 20.00.
    orgRule($this->w->c1, 'factory_erp.fabric_points_basis', 'sq_m');
    orgRule($this->w->c1, 'factory_erp.fabric_points_max', 28);
    $metric = ($this->fourPoint)([($this->roll)('M-1', $this->rollA['defects'], ['width_milli' => 150000])])->assertCreated()->json('data');
    expect($metric)->toMatchArray(['basis' => 'sq_m', 'points_max' => 28, 'points_per_100_bp' => 2000, 'result' => 'pass']);
    expect(IncomingQuality::rollsDue(20, 10))->toBe(2)->and(IncomingQuality::rollsDue(3, 10))->toBe(1);
});

it('refuses wrong 4-point entries: lot smaller than the rolls, a sewing defect, the same roll twice, a sample field', function () {
    ($this->fourPoint)([$this->rollA, $this->rollB], ['lot_size' => 1])->assertUnprocessable()->assertJsonPath('code', 'lot_smaller_than_sample');
    $sewing = ($this->as)()->getJson(($this->fac)('defect-types'))->json('data');
    $skip = collect($sewing)->firstWhere('code', 'SKIP');
    expect($skip['applies_to'])->toBe('sewing');
    ($this->fourPoint)([($this->roll)('X', [['defect_type_id' => $skip['id'], 'p1' => 1]])])->assertNotFound()->assertJsonPath('code', 'defect_type_not_found');
    ($this->fourPoint)([$this->rollA, ($this->roll)('a-01', [])])->assertUnprocessable();
    ($this->fourPoint)([$this->rollA], ['sample' => 2])->assertUnprocessable();
    ($this->fourPoint)([$this->rollA], ['defects' => [['defect_type_id' => $this->types['HOLE']['id'], 'count' => 1]]])->assertUnprocessable();
    ($this->fourPoint)([$this->rollA], ['inspected_on' => '2026-11-05'])->assertUnprocessable();
    ($this->fourPoint)([$this->rollA], ['supplier_party_id' => $this->customer])->assertUnprocessable()->assertJsonPath('code', 'not_a_supplier');
    ($this->fourPoint)([$this->rollA], ['item_id' => (string) Str::ulid()])->assertNotFound()->assertJsonPath('code', 'item_not_found');
    ($this->fourPoint)([$this->rollA], ['organization_id' => $this->w->c2->id])->assertUnprocessable();
    // A defect kind for incoming only, made by the manager.
    $mine = ($this->as)($this->manager)->postJson(($this->fac)('defect-types'), ['code' => 'NEP', 'name' => ['en' => 'Neps'], 'applies_to' => 'incoming'])->assertCreated()->json('data');
    ($this->fourPoint)([($this->roll)('N-1', [['defect_type_id' => $mine['id'], 'p2' => 3]])])->assertCreated()->assertJsonPath('data.points', 6);
});

it('checks trims by an AQL sample and anything by eye', function () {
    $aql = fn (array $data) => ($this->as)($this->qc)->postJson(($this->fac)('incoming'), ['method' => 'aql', 'item_id' => $this->button['id'], 'lot_size' => 500, ...$data]);
    // 500 at AQL 2.5: 50 checked, 3 allowed.
    expect($aql(['defects' => [['defect_type_id' => $this->types['SPOT']['id'], 'count' => 3]]])->assertCreated()->json('data'))
        ->toMatchArray(['sample' => 50, 'accept' => 3, 'aql' => '2.5', 'defects' => 3, 'result' => 'pass', 'decision' => 'accept', 'supplier' => null]);
    expect($aql(['defects' => [['defect_type_id' => $this->types['SPOT']['id'], 'count' => 4]]])->assertCreated()->json('data.result'))->toBe('fail');
    $aql(['rolls' => [$this->rollA]])->assertUnprocessable();
    $aql(['result' => 'pass'])->assertUnprocessable();

    $eye = ($this->as)($this->qc)->postJson(($this->fac)('incoming'), ['method' => 'visual', 'item_id' => $this->button['id'], 'lot_size' => 10, 'sample' => 30, 'result' => 'fail',
        'note' => 'Wrong colour'])->assertCreated()->json('data');
    expect($eye)->toMatchArray(['sample' => 10, 'result' => 'fail', 'decision' => null, 'note' => 'Wrong colour']);
    ($this->as)($this->qc)->postJson(($this->fac)('incoming'), ['method' => 'visual', 'item_id' => $this->button['id'], 'lot_size' => 10])->assertUnprocessable();
});

it('flags failed rolls for the cutting room, and blocks the lay where the company says so; a void clears them', function () {
    $inspection = ($this->fourPoint)([$this->rollA, $this->rollB])->assertCreated()->json('data');
    $check = fn () => ($this->as)($this->viewer)->getJson(($this->fac)('incoming/roll-check?'.http_build_query(['item_id' => $this->fabric['id'], 'rolls' => 'A-01,A-02,Z-9'])))->assertOk()->json('data');
    expect($check())->toBe(['bad' => ['A-02'], 'mode' => 'warn']);
    // A rejected lot: every roll of it.
    $rejected = ($this->decide)($inspection, ['decision' => 'reject', 'note' => 'Too many holes'])->assertOk()->json('data');
    expect($check()['bad'])->toBe(['A-01', 'A-02']);

    // The lay: a style with the fabric, an order, a marker on the fabric.
    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    orgRule($this->w->c1, 'factory_erp.consumption_basis', 'piece');
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-1', 'name' => 'Tee', 'attribute_set_id' => garmentSet($this, $this->token, $this->w->c1),
        'variant_values' => ['size' => ['M'], 'color' => ['Navy']]])->assertCreated()->json('data');
    ($this->as)()->putJson(($this->fac)("styles/{$style['id']}/bom"), ['base_version' => 1, 'lines' => [['item_id' => $this->fabric['id'], 'consumption_milli' => 1000, 'wastage_bp' => 0]]])->assertOk();
    $order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'unit_price_minor' => 300,
        'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100]]])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/confirm"), ['base_version' => 1])->assertOk();
    $marker = ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/markers"), ['item_id' => $this->fabric['id'], 'length_milli' => 2000,
        'ratios' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'ratio' => 1]]])->assertCreated()->json('data');
    $lay = fn () => ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/cuttings"), ['marker_id' => $marker['id'], 'plies' => 10,
        'rolls' => [['roll_no' => 'A-02', 'used_milli' => 20000, 'plies' => 10]]]);

    orgRule($this->w->c1, 'factory_erp.failed_roll_in_lay', 'block');
    $lay()->assertUnprocessable()->assertJsonPath('code', 'failed_rolls')->assertJsonPath('rolls', ['A-02']);
    // A wrong inspection voided: its rolls no longer count.
    ($this->as)($this->qc)->postJson(($this->fac)("incoming/{$inspection['id']}/void"), ['base_version' => $rejected['version'], 'reason' => 'Wrong item'])->assertOk()
        ->assertJsonPath('data.void_reason', 'Wrong item');
    ($this->as)($this->qc)->postJson(($this->fac)("incoming/{$inspection['id']}/void"), ['base_version' => $rejected['version'] + 1, 'reason' => 'Again'])->assertStatus(409);
    ($this->decide)(['id' => $inspection['id'], 'version' => $rejected['version'] + 1], ['decision' => 'hold', 'note' => 'Late'])->assertStatus(409);
    expect($check()['bad'])->toBe([]);
    $lay()->assertCreated();
});

it('picks the lot from a Procurement goods receipt: the supplier comes from it, the item must be on it', function () {
    $c1 = $this->w->c1;
    expect(($this->as)($this->qc)->getJson(($this->fac)('incoming/receipts'))->assertOk()->json())->toBe(['data' => [], 'meta' => ['available' => false]]);
    toggles()->enable($this->w->g1, 'procurement', 'Test setup');
    $buyer = orgToken(staffWithRoles($c1, makeRole($c1, ['procurement.view', 'procurement.manage', 'accounting.view', 'accounting.buy'], 'Buyer')), $c1);
    $store = orgToken(staffWithRoles($c1, makeRole($c1, ['procurement.view', 'procurement.receive'], 'Store')), $c1);
    $api = fn (string $path) => "/api/organizations/{$c1->id}/procurement/{$path}";
    $po = ($this->as)($buyer)->postJson($api('orders'), ['party_id' => $this->mill, 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-01',
        'lines' => [['item_id' => $this->fabric['id'], 'quantity_milli' => 2000000, 'unit_price_minor' => 150]]])->assertCreated()->json('data');
    $po = ($this->as)($buyer)->postJson($api("orders/{$po['id']}/submit"), ['base_version' => $po['version']])->assertOk()->json('data');
    $po = ($this->as)($buyer)->postJson($api("orders/{$po['id']}/send"), ['base_version' => $po['version']])->assertOk()->json('data');
    $grn = ($this->as)($store)->postJson($api("orders/{$po['id']}/receive"), ['base_version' => $po['version'], 'op_id' => 'grn-1', 'received_on' => '2026-11-02',
        'lines' => [['order_line_id' => $po['lines'][0]['id'], 'quantity_milli' => 2000000]]])->assertCreated()->json('data.receipts.0');

    $receipts = ($this->as)($this->qc)->getJson(($this->fac)('incoming/receipts?q=GRN'))->assertOk()->json();
    expect($receipts['meta']['available'])->toBeTrue()
        ->and($receipts['data'][0])->toMatchArray(['id' => $grn['id'], 'grn_number' => $grn['grn_number'], 'supplier' => ['id' => $this->mill, 'name' => 'Padma Knit Mill']])
        ->and($receipts['data'][0]['lines'][0])->toMatchArray(['item_id' => $this->fabric['id'], 'sku' => 'FAB-JERSEY', 'quantity_milli' => 2000000]);
    expect(($this->as)($this->qc)->getJson(($this->fac)("incoming/receipts?item_id={$this->button['id']}"))->json('data'))->toBe([]);

    $post = fn (array $data) => ($this->as)($this->qc)->postJson(($this->fac)('incoming'), ['method' => 'four_point', 'lot_size' => 20, 'rolls' => [$this->rollA], 'receipt_id' => $grn['id'], ...$data]);
    $post(['item_id' => $this->button['id']])->assertUnprocessable()->assertJsonPath('code', 'item_not_on_receipt');
    $post(['item_id' => $this->fabric['id'], 'supplier_party_id' => $this->mill])->assertUnprocessable();
    $post(['item_id' => $this->fabric['id'], 'receipt_id' => (string) Str::ulid()])->assertNotFound()->assertJsonPath('code', 'receipt_not_found');
    expect($post(['item_id' => $this->fabric['id']])->assertCreated()->json('data'))
        ->toMatchArray(['receipt_id' => $grn['id'], 'receipt_number' => $grn['grn_number'], 'supplier' => ['id' => $this->mill, 'name' => 'Padma Knit Mill']]);
});

it('takes incoming inspections written offline, once, checked again when they arrive', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    $tablet = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.qc', 'offline_mode.use'], 'Store tablet')), $this->w->c1);
    $device = ($this->as)($tablet)->postJson('/api/offline/devices', ['name' => 'Store tablet', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($tablet)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (array $data) => ['op_id' => (string) Str::ulid(), 'kind' => 'factory_erp.incoming', 'action' => 'create', 'made_at' => '2026-11-02T05:30:00+00:00', 'lease_id' => $device['lease_id'], 'data' => $data];

    $good = $op(['method' => 'four_point', 'item_id' => $this->fabric['id'], 'lot_size' => 5, 'rolls' => [$this->rollA]]);
    $bad = $op(['method' => 'four_point', 'item_id' => $this->fabric['id'], 'lot_size' => 5, 'rolls' => [$this->rollA], 'unit_id' => $this->w->c2->id]);
    $results = $sync([$good, $bad])->assertOk()->json('results');
    expect($results[$good['op_id']]['status'])->toBe('applied')->and($results[$bad['op_id']])->toMatchArray(['status' => 'rejected', 'code' => 'invalid']);
    expect($sync([$good])->assertOk()->json('results.'.$good['op_id'].'.record_id'))->toBe($results[$good['op_id']]['record_id']);
    expect(($this->as)($this->qc)->getJson(($this->fac)('incoming'))->json('data'))->toHaveCount(1);
});

it('keeps incoming inspection to its permission, the module being on, and its company and partner', function () {
    $inspection = ($this->fourPoint)([$this->rollB])->assertCreated()->json('data');
    // Viewers read, never write.
    ($this->as)($this->viewer)->getJson(($this->fac)("incoming/{$inspection['id']}"))->assertOk()->assertJsonPath('data.rolls.0.roll_no', 'A-02');
    ($this->fourPoint)([$this->rollA], [], $this->viewer)->assertForbidden();
    ($this->decide)($inspection, ['decision' => 'reject', 'note' => 'Holes'], $this->viewer)->assertForbidden();
    ($this->as)($this->viewer)->postJson(($this->fac)("incoming/{$inspection['id']}/void"), ['base_version' => 1, 'reason' => 'Nope'])->assertForbidden();
    ($this->as)($this->viewer)->getJson(($this->fac)('incoming/items'))->assertForbidden();
    expect(collect(($this->as)($this->qc)->getJson(($this->fac)('incoming/items?q=jersey'))->assertOk()->json('data'))->pluck('sku')->all())->toBe(['FAB-JERSEY'])
        ->and(collect(($this->as)($this->qc)->getJson(($this->fac)('incoming/suppliers?q=padma'))->assertOk()->json('data'))->pluck('id')->all())->toBe([$this->mill]);

    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.qc', 'factory_erp.manage'], 'Elsewhere')), $this->w->c2);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.qc', 'factory_erp.manage'], 'Other partner')), $this->w->c4);
    foreach ([[$c2, $this->w->c2], [$c4, $this->w->c4]] as [$token, $unit]) {
        ($this->as)($token)->getJson(($this->fac)("incoming/{$inspection['id']}", $unit))->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("incoming/{$inspection['id']}/decide", $unit), ['base_version' => 1, 'decision' => 'accept'])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("incoming/{$inspection['id']}/void", $unit), ['base_version' => 1, 'reason' => 'Not mine'])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('incoming', $unit), ['method' => 'aql', 'item_id' => $this->button['id'], 'lot_size' => 10])->assertNotFound()->assertJsonPath('code', 'item_not_found');
        expect(($this->as)($token)->getJson(($this->fac)('incoming', $unit))->assertOk()->json('data'))->toBe([])
            ->and(($this->as)($token)->getJson(($this->fac)('incoming/roll-check?'.http_build_query(['item_id' => $this->fabric['id'], 'rolls' => 'A-02']), $unit))->json('data.bad'))->toBe([]);
    }
    ($this->as)($c2)->getJson(($this->fac)("incoming/{$inspection['id']}"))->assertNotFound();

    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)($this->qc)->getJson(($this->fac)('incoming'))->assertForbidden();
    ($this->fourPoint)([$this->rollA])->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Test');
    expect(($this->as)($this->qc)->getJson(($this->fac)('incoming'))->json('data'))->toHaveCount(1);
});
