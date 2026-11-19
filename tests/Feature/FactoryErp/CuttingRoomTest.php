<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\FactoryErp\Events\BundlesCreated;
use Modules\FactoryErp\Events\LayCut;

/*
 * MF-5a: the cutting room. Markers (pieces of each variant per ply), lays
 * from a marker with the rolls spread, bundles (one variant and one shade,
 * at most the bundle size, a code to scan), pieces cut again, the cut and
 * material summary; rules from the hierarchy; permission, module off,
 * company and partner isolation.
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
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->fac = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/factory/{$path}";
    $inv = fn (string $path) => "/api/organizations/{$this->w->c1->id}/inventory/{$path}";

    setUpBooks($this, $this->token, $this->w->c1, ['template' => 'factory'])->assertCreated();
    $this->keeper = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['inventory.view', 'inventory.manage', 'factory_erp.view', 'factory_erp.issue'], 'Store keeper')), $this->w->c1);
    $this->cutter = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.produce'], 'Cutting master')), $this->w->c1);
    $post = fn (string $path, array $data) => ($this->as)($this->keeper)->postJson($inv($path), $data)->assertCreated()->json('data');
    $metre = $post('units', ['code' => 'MTR', 'name' => ['en' => 'Metre'], 'decimals' => 3]);
    $pcs = $post('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->fabric = $post('items', ['sku' => 'FAB-TWILL', 'name' => ['en' => 'Twill fabric'], 'unit_id' => $metre['id'], 'kind' => 'stock']);
    $this->thread = $post('items', ['sku' => 'THR-40', 'name' => ['en' => 'Thread 40/2'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);

    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    // Material written per piece here (garments default to per dozen).
    orgRule($this->w->c1, 'factory_erp.consumption_basis', 'piece');
    $garment = garmentSet($this, $this->token, $this->w->c1);
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-2611', 'name' => 'Chino', 'attribute_set_id' => $garment, 'variant_values' => ['size' => ['M', 'L', 'XL'], 'color' => ['Navy', 'Red']]])
        ->assertCreated()->json('data');
    // 1.200 m of fabric a piece +5%.
    ($this->as)()->putJson(($this->fac)("styles/{$style['id']}/bom"), ['base_version' => 1, 'lines' => [['item_id' => $this->fabric['id'], 'consumption_milli' => 1200, 'wastage_bp' => 500]]])->assertOk();
    // 600 M Navy + 240 XL Red.
    $this->order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'unit_price_minor' => 425, 'lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 600], ['variant' => ['size' => 'XL', 'color' => 'Red'], 'quantity' => 240],
    ]])->assertCreated()->json('data');
    $this->confirm = fn () => ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/confirm"), ['base_version' => $this->order['version']])->assertOk()->json('data');
    $this->o = fn (string $path) => ($this->fac)("orders/{$this->order['id']}/{$path}");
    $this->marker = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->cutter)->postJson(($this->o)('markers'), $data);
    $this->lay = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->cutter)->postJson(($this->o)('cuttings'), $data);
    $this->ratios = [['variant' => ['size' => 'M', 'color' => 'Navy'], 'ratio' => 2], ['variant' => ['size' => 'XL', 'color' => 'Red'], 'ratio' => 1]];
});

it('keeps markers of an order: ordered variants only, material from the bill, codes, efficiency warning; only the note once used', function () {
    ($this->marker)(['length_milli' => 4000, 'ratios' => $this->ratios])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    ($this->confirm)();

    $m1 = ($this->marker)(['item_id' => $this->fabric['id'], 'length_milli' => 4000, 'width_milli' => 1500, 'efficiency_bp' => 7500, 'ratios' => $this->ratios])
        ->assertCreated()->json('data');
    expect($m1)->toMatchArray(['code' => 'M1', 'pieces_per_ply' => 3, 'status' => 'active', 'low_efficiency' => true, 'used' => false])
        ->and(collect($m1['ratios'])->pluck('ratio', 'variant_key')->all())->toBe(['M|Navy' => 2, 'XL|Red' => 1]);
    // Raise the warning line: 7500 is fine at 7000.
    orgRule($this->w->c1, 'factory_erp.marker_efficiency_warn_bp', 7000);
    expect(($this->as)()->getJson(($this->o)('markers'))->assertOk()->json('data.0.low_efficiency'))->toBeFalse();

    ($this->marker)(['length_milli' => 4000, 'ratios' => [['variant' => ['size' => 'L', 'color' => 'Navy'], 'ratio' => 1]]])->assertUnprocessable()->assertJsonPath('code', 'not_in_order');
    ($this->marker)(['item_id' => $this->thread['id'], 'length_milli' => 4000, 'ratios' => $this->ratios])->assertUnprocessable()->assertJsonPath('code', 'not_in_bom');
    ($this->marker)(['code' => 'M1', 'length_milli' => 4000, 'ratios' => $this->ratios])->assertUnprocessable()->assertJsonPath('code', 'marker_code_taken');
    ($this->marker)(['length_milli' => 4000, 'ratios' => $this->ratios, 'pieces_per_ply' => 9])->assertUnprocessable();
    expect(($this->marker)(['length_milli' => 3900, 'ratios' => $this->ratios])->assertCreated()->json('data.code'))->toBe('M2');

    // Before a lay: anything changes; after: only the note.
    $m1 = ($this->as)($this->cutter)->patchJson(($this->o)("markers/{$m1['id']}"), ['base_version' => 1, 'length_milli' => 4100])->assertOk()->json('data');
    ($this->lay)(['marker_id' => $m1['id'], 'plies' => 10])->assertCreated();
    ($this->as)($this->cutter)->patchJson(($this->o)("markers/{$m1['id']}"), ['base_version' => 2, 'length_milli' => 4000])->assertStatus(409)->assertJsonPath('code', 'marker_in_use');
    $m1 = ($this->as)($this->cutter)->patchJson(($this->o)("markers/{$m1['id']}"), ['base_version' => 2, 'note' => 'Shrinkage checked'])->assertOk()->json('data');
    expect($m1)->toMatchArray(['note' => 'Shrinkage checked', 'used' => true, 'version' => 3]);
    ($this->as)($this->cutter)->patchJson(($this->o)("markers/{$m1['id']}"), ['base_version' => 2, 'note' => 'Old'])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // Retired: no more lays on it.
    ($this->as)($this->cutter)->postJson(($this->o)("markers/{$m1['id']}/retire"), ['base_version' => 3])->assertOk()->assertJsonPath('data.status', 'retired');
    ($this->lay)(['marker_id' => $m1['id'], 'plies' => 10])->assertStatus(409)->assertJsonPath('code', 'marker_retired');
});

it('cuts a marker lay: ratios × plies, rolls add up to the plies, bundles per shade with ply ranges and codes, once per tap', function () {
    Event::fake([LayCut::class, BundlesCreated::class]);
    ($this->confirm)();
    $marker = ($this->marker)(['item_id' => $this->fabric['id'], 'length_milli' => 4000, 'ratios' => $this->ratios])->json('data');
    $rolls = [
        ['roll_no' => 'R-101', 'shade' => 'A', 'width_milli' => 1500, 'used_milli' => 120000, 'plies' => 18, 'end_bit_milli' => 800],
        ['roll_no' => 'R-102', 'shade' => 'A', 'used_milli' => 50000, 'plies' => 12],
        ['roll_no' => 'R-205', 'shade' => 'B', 'used_milli' => 85000, 'plies' => 20],
    ];

    ($this->lay)(['marker_id' => $marker['id'], 'plies' => 49, 'rolls' => $rolls])->assertUnprocessable()->assertJsonPath('code', 'roll_plies');
    ($this->lay)(['marker_id' => $marker['id'], 'plies' => 50, 'lines' => [['quantity' => 1]]])->assertUnprocessable();
    ($this->lay)(['marker_id' => $marker['id'], 'plies' => 50, 'rolls' => $rolls, 'used_milli' => 1])->assertUnprocessable();
    ($this->lay)(['plies' => 50])->assertUnprocessable();

    $lay = ($this->lay)(['marker_id' => $marker['id'], 'plies' => 50, 'rolls' => $rolls, 'table_no' => 'T-2', 'op_id' => 'lay-1'])->assertCreated()->json('data');
    // 50 plies × (2 M Navy + 1 XL Red); material = the rolls.
    expect($lay)->toMatchArray(['lay_number' => 1, 'plies' => 50, 'pieces' => 150, 'used_milli' => 255000, 'table_no' => 'T-2', 'bundles' => 9])
        ->and(collect($lay['lines'])->pluck('quantity', 'variant_key')->all())->toBe(['M|Navy' => 100, 'XL|Red' => 50])
        ->and(collect($lay['rolls'])->pluck('plies', 'roll_no')->all())->toBe(['R-101' => 18, 'R-102' => 12, 'R-205' => 20]);
    ($this->lay)(['marker_id' => $marker['id'], 'plies' => 50, 'rolls' => $rolls, 'op_id' => 'lay-1'])->assertOk()->assertJsonPath('data.id', $lay['id']);
    Event::assertDispatchedTimes(LayCut::class, 1);
    Event::assertDispatched(BundlesCreated::class, fn (BundlesCreated $event) => $event->bundles === 9 && $event->cuttingId === $lay['id']);

    // Each copy of a variant: shade A plies 1–30 (20 + 10), shade B 31–50 (20); never mixed.
    $bundles = collect(($this->as)()->getJson(($this->o)('bundles'))->assertOk()->json('data'));
    expect($bundles)->toHaveCount(9)
        ->and($bundles->map(fn ($b) => "{$b['variant_key']} {$b['shade']} {$b['ply_from']}-{$b['ply_to']} {$b['quantity']}")->all())->toBe([
            'M|Navy A 1-20 20', 'M|Navy A 21-30 10', 'M|Navy B 31-50 20',
            'M|Navy A 1-20 20', 'M|Navy A 21-30 10', 'M|Navy B 31-50 20',
            'XL|Red A 1-20 20', 'XL|Red A 21-30 10', 'XL|Red B 31-50 20',
        ])
        ->and($bundles->sum('quantity'))->toBe(150)
        ->and($bundles->first()['code'])->toBe('B-'.$this->order['number'].'-0001')
        ->and($bundles->last()['number'])->toBe(9);

    // The summary: cut per variant; material planned (50 × 4.000 m + 1%) vs used vs the bill.
    $summary = ($this->as)()->getJson(($this->o)('cutting-summary'))->assertOk()->json('data');
    expect(collect($summary['variants'])->keyBy('variant_key')['M|Navy'])->toMatchArray(['ordered' => 600, 'allowed' => 618, 'cut' => 100, 'left' => 500, 'recut' => 0])
        ->and($summary['materials'][0])->toMatchArray([
            'item_id' => $this->fabric['id'], 'lays' => 1, 'plies' => 50, 'pieces' => 150, 'planned_milli' => 202000, 'used_milli' => 255000,
            'bom_milli' => 189000, 'issued_milli' => 0, 'variance_bp' => 2623, 'over' => true, 'per_piece_milli' => 1700,
        ]);
    orgRule($this->w->c1, 'factory_erp.fabric_variance_warn_bp', 3000);
    expect(($this->as)()->getJson(($this->o)('cutting-summary'))->json('data.materials.0.over'))->toBeFalse();
});

it('bundles a lay without a marker by the rule, again with another size, cuts damaged pieces again, and voids bundles with the lay', function () {
    ($this->confirm)();
    // The company ties 25 a bundle.
    orgRule($this->w->c1, 'factory_erp.bundle_size', 25);
    $lay = ($this->lay)(['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 45], ['variant' => ['size' => 'XL', 'color' => 'Red'], 'quantity' => 10]]])
        ->assertCreated()->json('data');
    $bundles = collect(($this->as)()->getJson(($this->o)("bundles?cutting_id={$lay['id']}"))->json('data'));
    expect($bundles->map(fn ($b) => "{$b['variant_key']} {$b['quantity']}")->all())->toBe(['M|Navy 25', 'M|Navy 20', 'XL|Red 10'])
        ->and($bundles->first()['ply_from'])->toBeNull();

    // Again with 50 a bundle: the old ones go, numbering goes on.
    ($this->as)($this->cutter)->postJson(($this->o)("cuttings/{$lay['id']}/bundles"), ['base_version' => 2, 'bundle_size' => 50])->assertStatus(409);
    $again = collect(($this->as)($this->cutter)->postJson(($this->o)("cuttings/{$lay['id']}/bundles"), ['base_version' => 1, 'bundle_size' => 50])->assertOk()->json('data'));
    expect($again->pluck('number')->all())->toBe([4, 5])->and($again->pluck('quantity')->all())->toBe([45, 10]);
    expect(($this->as)()->getJson(($this->o)('bundles'))->json('data'))->toHaveCount(2);

    // Damaged pieces cut again: at most the bundle, once per tap, the cut count unchanged.
    $bundle = $again->first();
    $recut = fn (array $data) => ($this->as)($this->cutter)->postJson(($this->o)("bundles/{$bundle['id']}/recut"), $data);
    $recut(['quantity' => 46, 'reason' => 'Shade band'])->assertUnprocessable()->assertJsonPath('code', 'recut_too_many');
    $recut(['quantity' => 2, 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $recut(['quantity' => 2, 'reason' => 'Hole', 'cut_on' => '2026-11-03'])->assertUnprocessable()->assertJsonPath('code', 'future_date');
    $first = $recut(['quantity' => 2, 'reason' => 'Hole in panel', 'op_id' => 'rc-1'])->assertCreated()->json('data');
    $recut(['quantity' => 2, 'reason' => 'Hole in panel', 'op_id' => 'rc-1'])->assertOk()->assertJsonPath('data.id', $first['id']);
    expect(($this->as)()->getJson(($this->o)('cuttings'))->json('meta.cut'))->toBe(['M|Navy' => 45, 'XL|Red' => 10])
        ->and(($this->as)()->getJson(($this->o)('recuts'))->json('data'))->toHaveCount(1)
        ->and(collect(($this->as)()->getJson(($this->o)('cutting-summary'))->json('data.variants'))->keyBy('variant_key')['M|Navy']['recut'])->toBe(2);

    // Scanned by code: found, with what was cut again.
    ($this->as)($this->cutter)->getJson(($this->fac)('bundles/lookup?code='.urlencode($bundle['code'])))->assertOk()
        ->assertJsonPath('data.id', $bundle['id'])->assertJsonPath('data.recut', 2)->assertJsonPath('data.order_number', $this->order['number']);
    ($this->as)($this->cutter)->getJson(($this->fac)('bundles/lookup?code=B-NOPE'))->assertNotFound()->assertJsonPath('code', 'bundle_not_found');

    // Pieces cut again: not bundled a third time. Voiding the lay voids its bundles.
    ($this->as)($this->cutter)->postJson(($this->o)("cuttings/{$lay['id']}/bundles"), ['base_version' => 2])->assertStatus(409)->assertJsonPath('code', 'bundles_in_use');
    ($this->as)($this->cutter)->postJson(($this->o)("cuttings/{$lay['id']}/void"), ['base_version' => 2, 'reason' => 'Wrong marker'])->assertOk();
    expect(($this->as)()->getJson(($this->o)('bundles'))->json('data'))->toBe([]);
    $recut(['quantity' => 1, 'reason' => 'Hole again'])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
});

it('keeps the cutting room to its permission, the module being on, and its company and partner', function () {
    ($this->confirm)();
    $marker = ($this->marker)(['length_milli' => 4000, 'ratios' => $this->ratios])->assertCreated()->json('data');
    ($this->lay)(['marker_id' => $marker['id'], 'plies' => 5])->assertCreated();
    $bundle = ($this->as)()->getJson(($this->o)('bundles'))->json('data.0');

    // The store keeper reads, never cuts.
    ($this->marker)(['length_milli' => 4000, 'ratios' => $this->ratios], $this->keeper)->assertForbidden();
    ($this->as)($this->keeper)->postJson(($this->o)("markers/{$marker['id']}/retire"), ['base_version' => 1])->assertForbidden();
    ($this->as)($this->keeper)->postJson(($this->o)("bundles/{$bundle['id']}/recut"), ['quantity' => 1, 'reason' => 'Hole'])->assertForbidden();
    ($this->as)($this->keeper)->getJson(($this->o)('markers'))->assertOk();

    // Another company of the partner, and another partner's client: the same 404.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.produce'], 'Elsewhere')), $this->w->c2);
    $c2Order = fn (string $path) => ($this->fac)("orders/{$this->order['id']}/{$path}", $this->w->c2);
    ($this->as)($c2)->getJson($c2Order('markers'))->assertNotFound();
    ($this->as)($c2)->postJson($c2Order('markers'), ['length_milli' => 4000, 'ratios' => $this->ratios])->assertNotFound();
    ($this->as)($c2)->postJson($c2Order("bundles/{$bundle['id']}/recut"), ['quantity' => 1, 'reason' => 'Hole'])->assertNotFound();
    ($this->as)($c2)->getJson(($this->fac)('bundles/lookup?code='.urlencode($bundle['code']), $this->w->c2))->assertNotFound();
    ($this->as)($c2)->getJson(($this->o)('markers'))->assertNotFound();
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.produce'], 'Other partner')), $this->w->c4);
    ($this->as)($c4)->getJson(($this->o)('cutting-summary'))->assertNotFound();
    ($this->as)($c4)->getJson(($this->fac)('bundles/lookup?code='.urlencode($bundle['code']), $this->w->c4))->assertNotFound();

    // Module off: refused; data kept.
    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)()->getJson(($this->o)('markers'))->assertForbidden();
    ($this->as)($this->cutter)->getJson(($this->fac)('bundles/lookup?code='.urlencode($bundle['code'])))->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Test');
    expect(($this->as)()->getJson(($this->o)('bundles'))->json('data'))->toHaveCount(3);
});
