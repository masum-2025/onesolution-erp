<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\FactoryErp\Events\CartonPacked;
use Modules\FactoryErp\Events\PackingConfirmed;
use Modules\FactoryErp\Models\PackingList;

/*
 * MF-8 part 1: carton types and packing lists (solid, ratio, assorted),
 * cartons and weights worked out by the server, carton numbers running on
 * across an order's lists, over-pack and part-carton rules, confirm and
 * cancel; the pack permission and its on/off rule, module off, company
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
    $this->packer = orgToken(staffWithRoles($c1, makeRole($c1, ['factory_erp.view', 'factory_erp.pack'], 'Packer')), $c1);
    $this->producer = orgToken(staffWithRoles($c1, makeRole($c1, ['factory_erp.view', 'factory_erp.produce'], 'Line supervisor')), $c1);
    $this->viewer = orgToken(staffWithRoles($c1, makeRole($c1, ['factory_erp.view'], 'Viewer')), $c1);

    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->token, $c1);
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-2611', 'name' => 'Polo', 'attribute_set_id' => $garment, 'variant_values' => ['size' => ['M', 'L'], 'color' => ['Navy']]])
        ->assertCreated()->json('data');
    $this->order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100],
        ['variant' => ['size' => 'L', 'color' => 'Navy'], 'quantity' => 50],
    ]])->assertCreated()->json('data');
    $this->draftStart = ($this->as)($this->packer)->getJson(($this->fac)('packing-lists/start?order_id='.$this->order['id']));
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/confirm"), ['base_version' => 1])->assertOk();
    $start = ($this->as)($this->packer)->getJson(($this->fac)('packing-lists/start?order_id='.$this->order['id']))->assertOk()->json('data');
    [$this->m, $this->l] = array_column($start['variants'], 'variant_key');
    $this->box = ($this->as)()->postJson(($this->fac)('carton-types'), ['code' => 'ctn-a', 'name' => 'Export carton A', 'length_mm' => 600, 'width_mm' => 400, 'height_mm' => 300, 'tare_grams' => 800, 'max_pieces' => 40])
        ->assertCreated()->json('data');
    $this->pack = fn (array $data, ?string $token = null, string $path = 'packing-lists') => ($this->as)($token ?? $this->packer)->postJson(($this->fac)($path), [
        'order_id' => $this->order['id'], 'carton_type_id' => $this->box['id'], 'net_grams_each' => 250, ...$data,
    ]);
    $this->solid = fn (array $extra = [], ?string $token = null, string $path = 'packing-lists') => ($this->pack)(['method' => 'solid', 'lines' => [
        ['variant_key' => $this->m, 'quantity' => 100, 'per_carton' => 30], ['variant_key' => $this->l, 'quantity' => 50, 'per_carton' => 25],
    ], ...$extra], $token, $path);
    $this->act = fn (array $list, string $action, array $data = [], ?string $token = null) => ($this->as)($token ?? $this->packer)
        ->postJson(($this->fac)("packing-lists/{$list['id']}/{$action}"), ['base_version' => $list['version'], ...$data]);
});

it('sets up carton types for the company with its manager', function () {
    expect($this->box)->toMatchArray(['code' => 'CTN-A', 'volume_cm3' => 72000, 'max_pieces' => 40, 'is_active' => true]);
    ($this->as)()->postJson(($this->fac)('carton-types'), ['code' => 'CTN-A', 'name' => 'Again', 'length_mm' => 1, 'width_mm' => 1, 'height_mm' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    ($this->as)($this->packer)->postJson(($this->fac)('carton-types'), ['code' => 'B', 'name' => 'Box B', 'length_mm' => 1, 'width_mm' => 1, 'height_mm' => 1])->assertForbidden();
    ($this->as)()->postJson(($this->fac)('carton-types'), ['code' => 'B', 'name' => 'Box B', 'length_mm' => 1, 'width_mm' => 1, 'height_mm' => 1, 'colour' => 'brown'])->assertUnprocessable();
    $off = ($this->as)()->patchJson(($this->fac)("carton-types/{$this->box['id']}"), ['base_version' => 1, 'is_active' => false])->assertOk()->json('data');
    expect($off)->toMatchArray(['is_active' => false, 'version' => 2]);
    ($this->solid)()->assertNotFound()->assertJsonPath('code', 'carton_type_not_found');
    expect(AuditLog::query()->where('action', 'factory_erp.carton_type_saved')->count())->toBe(2);
});

it('packs solid cartons with weights, a part carton by rule, and numbers running on across lists', function () {
    // Not before the order is confirmed.
    $this->draftStart->assertStatus(409)->assertJsonPath('code', 'packing_order_status');

    $preview = ($this->solid)([], null, 'packing-lists/preview');
    $preview->assertOk();
    // M: 30+30+30+10, L: 25+25.
    expect($preview->json('data.summary'))->toBe(['cartons' => 6, 'pieces' => 150, 'net_grams' => 37500, 'gross_grams' => 37500 + 6 * 800, 'volume_cm3' => 6 * 72000])
        ->and(array_column($preview->json('data.cartons'), 'carton_no'))->toBe([1, 2, 3, 4, 5, 6])
        ->and($preview->json('data.cartons.3.lines'))->toBe([$this->m => 10]);
    expect(PackingList::query()->count())->toBe(0);

    // Rule: leave the rest for another list.
    orgRule($this->w->c1, 'factory_erp.pack_part_carton', 'leave');
    $list = ($this->solid)(['op_id' => 'pl-1'])->assertCreated()->json('data');
    expect($list)->toMatchArray(['number' => 'PL-2026-00001', 'status' => 'draft', 'cartons' => 5, 'pieces' => 140, 'gross_grams' => 140 * 250 + 5 * 800])
        ->and($list['cartons_list'][0])->toMatchArray(['carton_no' => 1, 'code' => 'PL-2026-00001-0001', 'pieces' => 30, 'net_grams' => 7500, 'gross_grams' => 8300, 'status' => 'planned'])
        ->and($list['totals'])->toBe([['variant_key' => $this->m, 'pieces' => 90], ['variant_key' => $this->l, 'pieces' => 50]])
        ->and($list['buyer_name'])->toBe('Nordic Wear AB');
    ($this->solid)(['op_id' => 'pl-1'])->assertOk()->assertJsonPath('data.id', $list['id']);

    // Only 10 M are left; a second list starts at carton 6.
    ($this->pack)(['method' => 'solid', 'lines' => [['variant_key' => $this->m, 'quantity' => 11, 'per_carton' => 11]]])
        ->assertUnprocessable()->assertJsonPath('code', 'over_packed')->assertJsonPath('left', 10);
    orgRule($this->w->c1, 'factory_erp.pack_over_percent', 10);
    $second = ($this->pack)(['method' => 'solid', 'lines' => [['variant_key' => $this->m, 'quantity' => 20, 'per_carton' => 20]]])->assertCreated()->json('data');
    expect($second['cartons_list'][0])->toMatchArray(['carton_no' => 6, 'code' => 'PL-2026-00002-0006']);
    orgRule($this->w->c1, 'factory_erp.pack_over_percent', 0);
    ($this->as)($this->packer)->postJson(($this->fac)("packing-lists/{$second['id']}/cancel"), ['base_version' => 1])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('packs ratio and assorted cartons and refuses a too full box or a variant not on the order', function () {
    // Ratio M2 L1 → as many as fit: 50 cartons of 3 (L runs out).
    $ratio = ($this->pack)(['method' => 'ratio', 'ratio' => [['variant_key' => $this->m, 'pieces' => 2], ['variant_key' => $this->l, 'pieces' => 1]]], null, 'packing-lists/preview')
        ->assertOk()->json('data');
    expect($ratio['summary']['cartons'])->toBe(50)->and($ratio['cartons'][0]['lines'])->toBe([$this->m => 2, $this->l => 1]);
    ($this->pack)(['method' => 'ratio', 'cartons' => 51, 'ratio' => [['variant_key' => $this->m, 'pieces' => 2], ['variant_key' => $this->l, 'pieces' => 1]]], null, 'packing-lists/preview')
        ->assertUnprocessable()->assertJsonPath('code', 'over_packed');
    ($this->pack)(['method' => 'ratio', 'cartons' => 2, 'ratio' => [['variant_key' => $this->m, 'pieces' => 41]]], null, 'packing-lists/preview')
        ->assertUnprocessable()->assertJsonPath('code', 'carton_too_full');

    $assorted = ($this->pack)(['method' => 'assorted', 'boxes' => [
        ['count' => 2, 'lines' => [['variant_key' => $this->m, 'pieces' => 20], ['variant_key' => $this->l, 'pieces' => 10]]],
        ['count' => 1, 'lines' => [['variant_key' => $this->l, 'pieces' => 5]]],
    ]])->assertCreated()->json('data');
    expect($assorted)->toMatchArray(['method' => 'assorted', 'cartons' => 3, 'pieces' => 65])
        ->and($assorted['cartons_list'][0]['lines'])->toBe([['variant_key' => $this->m, 'pieces' => 20], ['variant_key' => $this->l, 'pieces' => 10]]);

    ($this->pack)(['method' => 'assorted', 'boxes' => [['count' => 1, 'lines' => [['variant_key' => 'XXL|Red', 'pieces' => 1]]]]])->assertNotFound()->assertJsonPath('code', 'variant_not_found');
    // Plan fields of another method, unknown fields.
    ($this->pack)(['method' => 'assorted', 'lines' => [['variant_key' => $this->m, 'quantity' => 1, 'per_carton' => 1]], 'boxes' => [['count' => 1, 'lines' => [['variant_key' => $this->m, 'pieces' => 1]]]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines');
    ($this->solid)(['organization_id' => $this->w->c2->id])->assertUnprocessable();
});

it('changes a draft, confirms it (audited, event) and lets only a manager cancel a confirmed list with a reason', function () {
    Event::fake([PackingConfirmed::class]);
    $list = ($this->solid)()->assertCreated()->json('data');
    $list = ($this->as)($this->packer)->patchJson(($this->fac)("packing-lists/{$list['id']}"), ['base_version' => 1, 'method' => 'solid', 'carton_type_id' => $this->box['id'], 'net_grams_each' => 200,
        'lines' => [['variant_key' => $this->m, 'quantity' => 60, 'per_carton' => 30]], 'note' => 'Buyer asked for M first'])->assertOk()->json('data');
    expect($list)->toMatchArray(['cartons' => 2, 'pieces' => 60, 'net_grams' => 12000, 'note' => 'Buyer asked for M first', 'version' => 2])
        ->and(array_column($list['cartons_list'], 'carton_no'))->toBe([1, 2]);
    ($this->as)($this->packer)->patchJson(($this->fac)("packing-lists/{$list['id']}"), ['base_version' => 1, 'note' => 'Stale'])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    $list = ($this->act)($list, 'confirm')->assertOk()->json('data');
    expect($list)->toMatchArray(['status' => 'confirmed', 'left' => null]);
    Event::assertDispatched(PackingConfirmed::class, fn (PackingConfirmed $event) => $event->packingListId === $list['id']);
    ($this->as)($this->packer)->patchJson(($this->fac)("packing-lists/{$list['id']}"), ['base_version' => $list['version'], 'note' => 'Late'])->assertStatus(409)->assertJsonPath('code', 'wrong_status');

    ($this->act)($list, 'cancel', ['reason' => 'Wrong'])->assertForbidden();
    ($this->act)($list, 'cancel', [], $this->token)->assertUnprocessable()->assertJsonValidationErrors('reason');
    ($this->act)($list, 'cancel', ['reason' => 'Buyer changed the ratio'], $this->token)->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(AuditLog::query()->whereIn('action', ['factory_erp.packing_confirmed', 'factory_erp.packing_cancelled'])->count())->toBe(2);
    // Cancelled pieces are free again.
    ($this->solid)()->assertCreated();
});

it('packs cartons by scanning their code, once, on pallets, and takes one back by mistake', function () {
    Event::fake([CartonPacked::class]);
    $list = ($this->solid)()->assertCreated()->json('data');
    $code = $list['cartons_list'][0]['code'];
    $scan = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->packer)->postJson(($this->fac)('packing/scan'), $data);
    // Not while the list is a draft; unknown codes and other people refused.
    $scan(['code' => $code])->assertStatus(409)->assertJsonPath('code', 'carton_list_draft');
    $list = ($this->act)($list, 'confirm')->assertOk()->json('data');
    $scan(['code' => 'PL-2026-99999-0001'])->assertNotFound()->assertJsonPath('code', 'carton_not_found');
    $scan(['code' => $code], $this->viewer)->assertForbidden();

    $first = $scan(['code' => strtolower($code), 'pallet_no' => 'P1', 'op_id' => 'scan-1'])->assertOk();
    expect($first->json('data'))->toMatchArray(['carton_no' => 1, 'status' => 'packed', 'pallet_no' => 'P1'])
        ->and($first->json('meta'))->toMatchArray(['already' => false])->and($first->json('meta.list.packed'))->toBe(1);
    $scan(['code' => $code])->assertOk()->assertJsonPath('meta.already', true)->assertJsonPath('data.pallet_no', 'P1');
    Event::assertDispatchedTimes(CartonPacked::class, 1);

    // Cartons 2–4 on pallet P2, then carton 1 taken back.
    $detail = ($this->as)($this->packer)->postJson(($this->fac)("packing-lists/{$list['id']}/pallet"), ['from_no' => 2, 'to_no' => 4, 'pallet_no' => 'P2'])->assertOk();
    expect($detail->json('meta.changed'))->toBe(3)->and(array_column($detail->json('data.cartons_list'), 'pallet_no'))->toBe(['P1', 'P2', 'P2', 'P2', null, null])
        ->and($detail->json('data.packed'))->toBe(1);
    $carton = $detail->json('data.cartons_list.0.id');
    $back = ($this->as)($this->packer)->postJson(($this->fac)("packing-lists/{$list['id']}/cartons/{$carton}/unpack"))->assertOk()->json('data');
    expect($back['packed'])->toBe(0)->and($back['cartons_list'][0]['status'])->toBe('planned');
    ($this->as)($this->packer)->postJson(($this->fac)("packing-lists/{$list['id']}/cartons/{$carton}/unpack"))->assertStatus(409);
    expect(AuditLog::query()->where('action', 'factory_erp.carton_unpacked')->count())->toBe(1);

    // Another company's packer cannot scan it.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.pack'], 'Elsewhere')), $this->w->c2);
    ($this->as)($c2)->postJson(($this->fac)('packing/scan', $this->w->c2), ['code' => $code])->assertNotFound();
});

it('lets producers pack only when the company turns its own permission off', function () {
    ($this->solid)([], $this->viewer)->assertForbidden();
    ($this->solid)([], $this->producer)->assertForbidden();
    ($this->as)($this->producer)->getJson(($this->fac)('setup'))->assertOk()->assertJsonPath('data.can.pack', false);

    orgRule($this->w->c1, 'factory_erp.pack_needs_own_permission', false);
    ($this->solid)([], $this->producer)->assertCreated();
    ($this->as)($this->producer)->getJson(($this->fac)('setup'))->assertJsonPath('data.can.pack', true);
    ($this->solid)([], $this->viewer)->assertForbidden();
});

it('keeps packing lists to the module being on and their company and partner', function () {
    $list = ($this->solid)()->assertCreated()->json('data');
    ($this->as)($this->viewer)->getJson(($this->fac)("packing-lists/{$list['id']}"))->assertOk()->assertJsonPath('data.can.pack', false);

    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.pack', 'factory_erp.manage'], 'Elsewhere')), $this->w->c2);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.pack', 'factory_erp.manage'], 'Other partner')), $this->w->c4);
    foreach ([[$c2, $this->w->c2], [$c4, $this->w->c4]] as [$token, $unit]) {
        ($this->as)($token)->getJson(($this->fac)("packing-lists/{$list['id']}", $unit))->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("packing-lists/{$list['id']}/confirm", $unit), ['base_version' => 1])->assertNotFound();
        ($this->as)($token)->patchJson(($this->fac)("carton-types/{$this->box['id']}", $unit), ['base_version' => 1, 'name' => 'Mine'])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('packing-lists', $unit), ['order_id' => $this->order['id'], 'method' => 'solid',
            'lines' => [['variant_key' => $this->m, 'quantity' => 1, 'per_carton' => 1]]])->assertNotFound();
        expect(($this->as)($token)->getJson(($this->fac)('packing-lists', $unit))->assertOk()->json('data'))->toBe([])
            ->and(($this->as)($token)->getJson(($this->fac)('carton-types', $unit))->json('data'))->toBe([]);
    }

    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)($this->packer)->getJson(($this->fac)('packing-lists'))->assertForbidden();
    ($this->solid)()->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Test');
    expect(($this->as)($this->packer)->getJson(($this->fac)('packing-lists'))->json('data'))->toHaveCount(1);
});
