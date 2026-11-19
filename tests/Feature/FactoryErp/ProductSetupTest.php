<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * MF-0a: the factory core for any industry: ready-made presets (garments,
 * furniture, any factory) that make attribute sets, stage templates, a
 * defect library and the screens' words; a company's own sets and
 * templates; products with no attributes or three; permission, module off,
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
    setUpBooks($this, $this->token, $this->w->c1)->assertCreated();
    $this->buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Home AB'])->assertCreated()->json('data');
    $this->set = fn (array $data = []) => ($this->as)()->postJson(($this->fac)('attribute-sets'), [
        'code' => 'food', 'name' => ['en' => 'Flavour and pack', 'bn' => 'স্বাদ ও প্যাক'],
        'attributes' => [
            ['code' => 'flavour', 'name' => ['en' => 'Flavour', 'bn' => 'স্বাদ'], 'suggestions' => ['Mango', ' Mango ', 'Lychee']],
            ['code' => 'pack', 'name' => ['en' => 'Pack size']],
        ], ...$data,
    ]);
});

it('lists the presets and applies one: only what is missing, safe to apply again, words of the company kept', function () {
    expect(collect(($this->as)()->getJson(($this->fac)('presets'))->assertOk()->json('data'))->pluck('key')->all())->toBe(['furniture', 'garments', 'generic']);

    ($this->as)()->putJson(($this->fac)('terms'), ['buyer' => ['en' => 'Brand', 'bn' => 'ব্র্যান্ড']])->assertOk();
    ($this->as)()->postJson(($this->fac)('presets/garments/apply'))->assertOk()
        ->assertJsonPath('data.made', ['attribute_sets' => 1, 'stage_templates' => 1, 'defect_types' => 11, 'downtime_reasons' => 8, 'terms' => 2]);
    ($this->as)()->postJson(($this->fac)('presets/garments/apply'))->assertOk()
        ->assertJsonPath('data.made', ['attribute_sets' => 0, 'stage_templates' => 0, 'defect_types' => 0, 'downtime_reasons' => 0, 'terms' => 0]);
    // A second preset adds its own; shared defect codes are not made twice.
    ($this->as)()->postJson(($this->fac)('presets/furniture/apply'))->assertOk()->assertJsonPath('data.made.defect_types', 4);

    $sets = collect(($this->as)()->getJson(($this->fac)('attribute-sets'))->assertOk()->json('data'))->keyBy('code');
    expect($sets->keys()->all())->toBe(['FURNITURE', 'GARMENT'])
        ->and(array_column($sets['GARMENT']['attributes'], 'code'))->toBe(['size', 'color'])
        ->and(array_column($sets['FURNITURE']['attributes'], 'code'))->toBe(['wood', 'finish', 'size']);
    $template = collect(($this->as)()->getJson(($this->fac)('stage-templates'))->assertOk()->json('data'))->firstWhere('code', 'GARMENT');
    expect(array_column($template['stages'], 'code'))->toBe(['cut', 'sew', 'wash', 'finish', 'pack'])
        ->and(array_column($template['stages'], 'counts_as'))->toBe(['cut', 'sew', null, 'receive', 'pack']);

    // The company's "Brand" stays; the preset's other words come in, in the reader's language.
    expect(($this->as)()->getJson(($this->fac)('terms'))->assertOk()->json('data.buyer'))->toEqual(['en' => 'Brand', 'bn' => 'ব্র্যান্ড']);
    expect(($this->as)()->withHeader('X-Locale', 'bn')->getJson(($this->fac)('setup'))->assertOk()->json('data.terms'))
        ->toMatchArray(['style' => 'স্টাইল', 'buyer' => 'ব্র্যান্ড']);
    // The screens get the sets and templates in use once, with the rest of the setup.
    $setup = ($this->as)()->getJson(($this->fac)('setup'))->assertOk()->json('data');
    expect(array_column($setup['attribute_sets'], 'code'))->toBe(['FURNITURE', 'GARMENT'])
        ->and(array_column($setup['stage_templates'], 'code'))->toBe(['FURNITURE', 'GARMENT']);
    // null takes a word back to the standard one.
    ($this->as)()->putJson(($this->fac)('terms'), ['buyer' => null])->assertOk()->assertJsonMissingPath('data.buyer');

    ($this->as)()->postJson(($this->fac)('presets/nope/apply'))->assertNotFound()->assertJsonPath('code', 'preset_not_found');
    ($this->as)()->postJson(($this->fac)('presets/..%2Fgarments/apply'))->assertNotFound();
    expect(DB::table('audit_logs')->where('action', 'factory_erp.preset_applied')->count())->toBe(3);
});

it('keeps a company\'s own attribute sets: three attributes at most, codes once, switched off rather than removed', function () {
    $set = ($this->set)()->assertCreated()->json('data');
    expect($set)->toMatchArray(['code' => 'FOOD', 'name' => 'Flavour and pack', 'is_active' => true, 'version' => 1])
        ->and($set['attributes'][0])->toMatchArray(['code' => 'flavour', 'suggestions' => ['Mango', 'Lychee']]);

    ($this->set)(['code' => 'FOOD'])->assertUnprocessable()->assertJsonValidationErrors('code');
    $four = array_map(fn (string $code) => ['code' => $code, 'name' => ['en' => ucfirst($code)]], ['a', 'b', 'c', 'd']);
    ($this->set)(['code' => 'X4', 'attributes' => $four])->assertUnprocessable()->assertJsonValidationErrors('attributes');
    ($this->set)(['code' => 'X2', 'attributes' => [['code' => 'size', 'name' => ['en' => 'Size']], ['code' => 'SIZE', 'name' => ['en' => 'Size']]]])
        ->assertUnprocessable()->assertJsonValidationErrors('attributes.1.code');
    ($this->set)(['code' => 'X3', 'attributes' => [['code' => 'size', 'name' => ['en' => 'S'], 'suggestions' => ['A|B']]]])
        ->assertUnprocessable()->assertJsonValidationErrors('attributes.0.suggestions.0');
    ($this->set)(['code' => 'X5', 'colour' => 'red'])->assertUnprocessable()->assertJsonValidationErrors('colour');

    ($this->as)()->patchJson(($this->fac)("attribute-sets/{$set['id']}"), ['is_active' => false, 'base_version' => 2])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    ($this->as)()->patchJson(($this->fac)("attribute-sets/{$set['id']}"), ['is_active' => false, 'base_version' => 1])->assertOk()->assertJsonPath('data.is_active', false);
    // Off: no new product takes it.
    ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $this->buyer['id'], 'code' => 'JC-1', 'name' => 'Juice', 'attribute_set_id' => $set['id'], 'variant_values' => ['flavour' => ['Mango'], 'pack' => ['1L']]])
        ->assertNotFound()->assertJsonPath('code', 'attribute_set_not_found');
    expect(DB::table('audit_logs')->where('action', 'like', 'factory_erp.attribute_set_%')->count())->toBe(2);
});

it('keeps stage templates: stages in order, each existing step reporting into one stage at most', function () {
    $stages = [['code' => 'mix', 'name' => ['en' => 'Mixing'], 'counts_as' => 'sew', 'is_qc_point' => true], ['code' => 'fill', 'name' => ['en' => 'Filling'], 'counts_as' => 'receive']];
    $template = ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'juice', 'name' => ['en' => 'Juice line'], 'stages' => $stages])->assertCreated()->json('data');
    expect($template['code'])->toBe('JUICE')->and($template['stages'][0])->toMatchArray(['code' => 'mix', 'counts_as' => 'sew', 'is_qc_point' => true]);

    ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'twice', 'name' => ['en' => 'Twice'], 'stages' => [$stages[0], [...$stages[1], 'counts_as' => 'sew']]])
        ->assertUnprocessable()->assertJsonValidationErrors('stages');
    ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'bad', 'name' => ['en' => 'Bad'], 'stages' => [[...$stages[0], 'counts_as' => 'bake']]])
        ->assertUnprocessable()->assertJsonValidationErrors('stages.0.counts_as');
    ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'none', 'name' => ['en' => 'None'], 'stages' => []])->assertUnprocessable()->assertJsonValidationErrors('stages');

    ($this->as)()->patchJson(($this->fac)("stage-templates/{$template['id']}"), ['stages' => array_reverse($stages), 'base_version' => 1])->assertOk()
        ->assertJsonPath('data.stages.0.code', 'fill')->assertJsonPath('data.version', 2);

    // A product takes an active template; a switched-off one is not found.
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $this->buyer['id'], 'code' => 'JC-1', 'name' => 'Juice', 'stage_template_id' => $template['id']])
        ->assertCreated()->json('data');
    expect($style['stage_template_id'])->toBe($template['id']);
    ($this->as)()->patchJson(($this->fac)("stage-templates/{$template['id']}"), ['is_active' => false, 'base_version' => 2])->assertOk();
    ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $this->buyer['id'], 'code' => 'JC-2', 'name' => 'Juice', 'stage_template_id' => $template['id']])
        ->assertNotFound()->assertJsonPath('code', 'stage_template_not_found');
});

it('takes a product without attributes through order, cutting and sewing on one variant ""', function () {
    orgRule($this->w->c1, 'factory_erp.output_by', 'day');
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $this->buyer['id'], 'code' => 'CH-1', 'name' => 'Stool'])->assertCreated()->json('data');
    expect($style['variant_values'])->toBe([])->and($style['attribute_set_id'])->toBeNull();
    // A value for an attribute it does not have is refused.
    ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $this->buyer['id'], 'code' => 'CH-2', 'name' => 'Stool', 'variant_values' => ['size' => ['M']]])
        ->assertUnprocessable()->assertJsonValidationErrors('variant_values.size');

    $order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'lines' => [['quantity' => 50]]])->assertCreated()->json('data');
    expect($order['lines'])->toBe([['variant_key' => '', 'quantity' => 50]]);
    ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'lines' => [['variant' => ['size' => 'M'], 'quantity' => 5]]])
        ->assertUnprocessable()->assertJsonPath('code', 'not_in_style');
    ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/confirm"), ['base_version' => 1])->assertOk();
    ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/cuttings"), ['lines' => [['quantity' => 50]]])->assertCreated();
    ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/cuttings"), ['lines' => [['quantity' => 3]]])->assertUnprocessable()
        ->assertJsonPath('code', 'over_cut')->assertJsonPath('message', fn (string $message) => str_contains($message, 'this product'));
    // 5% over is allowed by default (rule factory_erp.over_cut_bp): 52 at most.
    $line = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'W1', 'name' => 'Bench 1'])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)('outputs'), ['line_id' => $line['id'], 'order_id' => $order['id'], 'lines' => [['good' => 48, 'rejects' => 2]]])->assertCreated();
    $progress = ($this->as)()->getJson(($this->fac)("orders/{$order['id']}/progress"))->assertOk()->json('data');
    expect(array_keys($progress['cells']))->toBe([''])
        ->and($progress['totals'])->toMatchArray(['ordered' => 50, 'cut' => 50, 'good' => 48, 'rejects' => 2]);
});

it('keeps three attributes in the set\'s order in one key, and BOM lines for a part of the variants', function () {
    ($this->as)()->postJson(($this->fac)('presets/furniture/apply'))->assertOk();
    $set = collect(($this->as)()->getJson(($this->fac)('attribute-sets'))->json('data'))->firstWhere('code', 'FURNITURE')['id'];
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $this->buyer['id'], 'code' => 'TB-180', 'name' => 'Dining table', 'attribute_set_id' => $set,
        'variant_values' => ['size' => ['180', '220'], 'wood' => ['Teak', 'Oak'], 'finish' => ['Matt']]])->assertCreated()->json('data');
    expect(array_column($style['variant_values'], 'code'))->toBe(['wood', 'finish', 'size']);

    $order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'lines' => [
        ['variant' => ['size' => '180', 'finish' => 'Matt', 'wood' => 'Oak'], 'quantity' => 4],
        ['variant' => ['wood' => 'Teak', 'finish' => 'Matt', 'size' => '220'], 'quantity' => 2],
    ]])->assertCreated()->json('data');
    expect(array_column($order['lines'], 'variant_key'))->toEqualCanonicalizing(['Oak|Matt|180', 'Teak|Matt|220']);
    // Every attribute needs a value.
    ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'lines' => [['variant' => ['wood' => 'Oak', 'finish' => 'Matt'], 'quantity' => 1]]])
        ->assertUnprocessable()->assertJsonPath('code', 'not_in_style');
});

it('keeps setup to factory_erp.manage, the module being on, and the company and partner it belongs to', function () {
    $set = ($this->set)()->assertCreated()->json('data');

    $viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view'], 'Viewer')), $this->w->c1);
    ($this->as)($viewer)->getJson(($this->fac)('attribute-sets'))->assertOk()->assertJsonCount(1, 'data');
    ($this->as)($viewer)->getJson(($this->fac)('stage-templates'))->assertOk();
    ($this->as)($viewer)->getJson(($this->fac)('terms'))->assertOk();
    ($this->as)($viewer)->getJson(($this->fac)('presets'))->assertForbidden();
    ($this->as)($viewer)->postJson(($this->fac)('presets/garments/apply'))->assertForbidden();
    ($this->set)(['code' => 'V1'])->assertCreated();
    ($this->as)($viewer)->postJson(($this->fac)('attribute-sets'), ['code' => 'V2', 'name' => ['en' => 'Viewer set'], 'attributes' => []])->assertForbidden();
    ($this->as)($viewer)->patchJson(($this->fac)("attribute-sets/{$set['id']}"), ['is_active' => false, 'base_version' => 1])->assertForbidden();
    ($this->as)($viewer)->putJson(($this->fac)('terms'), ['style' => ['en' => 'Item']])->assertForbidden();

    // Another company of the same group: its own sets only; this one's is not found.
    $other = orgToken(createMember($this->w->c2), $this->w->c2);
    ($this->as)($other)->getJson(($this->fac)('attribute-sets', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');
    ($this->as)($other)->patchJson(($this->fac)("attribute-sets/{$set['id']}", $this->w->c2), ['is_active' => false, 'base_version' => 1])->assertNotFound();
    ($this->as)($other)->getJson(($this->fac)('attribute-sets'))->assertNotFound();

    // Another partner's client: same.
    $foreign = orgToken(createMember($this->w->c4), $this->w->c4);
    ($this->as)($foreign)->postJson(($this->fac)('presets/generic/apply', $this->w->c4))->assertOk();
    ($this->as)($foreign)->getJson(($this->fac)('attribute-sets', $this->w->c4))->assertOk()->assertJsonCount(0, 'data');
    ($this->as)($foreign)->patchJson(($this->fac)("attribute-sets/{$set['id']}", $this->w->c4), ['is_active' => false, 'base_version' => 1])->assertNotFound();
    ($this->as)($foreign)->getJson(($this->fac)('terms'))->assertNotFound();
    expect(($this->as)()->getJson(($this->fac)('terms'))->json('data'))->toBe([]);

    // Module off: 403; on again, the data is all there.
    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)()->getJson(($this->fac)('attribute-sets'))->assertForbidden();
    ($this->as)()->postJson(($this->fac)('presets/garments/apply'))->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Back');
    ($this->as)()->getJson(($this->fac)('attribute-sets'))->assertOk()->assertJsonCount(2, 'data');
});
