<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\ProductDev\Events\CostSheetApproved;
use Modules\ProductDev\Events\SampleApproved;
use Modules\ProductDev\Events\SampleRejected;
use Modules\ProductDev\Services\ApprovedCosts;
use Modules\ProductDev\Services\CostSheets;

/*
 * MF-3a: product development. Tech packs (versions, spec sheet, files on the
 * private disk behind signed links), samples round by round with the
 * buyer's decision, cost sheets from the style's BOM and minutes with the
 * last purchase price and the rules, approved by someone else, and costing
 * against what an order really used; rules overridden at a branch;
 * permissions, module off, and company and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['inventory', 'accounting', 'crm', 'factory_erp', 'procurement', 'product_dev'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $c1 = $this->w->c1;
    $this->owner = orgToken(createMember($c1), $c1);
    setUpBooks($this, $this->owner, $c1, ['template' => 'factory'])->assertCreated();
    $keeper = orgToken(staffWithRoles($c1, makeRole($c1, ['inventory.view', 'inventory.manage', 'factory_erp.view', 'factory_erp.issue'], 'Store keeper')), $c1);
    $this->keeper = $keeper;
    $inv = fn (string $path, array $data) => $this->asToken($keeper)->postJson("/api/organizations/{$c1->id}/inventory/{$path}", $data)->assertCreated()->json('data');
    $kg = $inv('units', ['code' => 'KG', 'name' => ['en' => 'Kilogram'], 'decimals' => 3]);
    $pcs = $inv('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->store = $inv('warehouses', ['code' => 'MAIN', 'name' => ['en' => 'Main store'], 'unit_id' => $c1->id]);
    $this->fabric = $inv('items', ['sku' => 'FAB-JERSEY', 'name' => ['en' => 'Single jersey'], 'unit_id' => $kg['id'], 'kind' => 'stock']);
    $this->button = $inv('items', ['sku' => 'BTN-12L', 'name' => ['en' => 'Button 12L'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    // 300 kg of fabric at 450.00 a kg, 5,000 buttons at 0.80 (BDT, the company's currency).
    $receipt = $this->asToken($keeper)->postJson("/api/organizations/{$c1->id}/inventory/documents", ['type' => 'receipt', 'warehouse_id' => $this->store['id'], 'document_date' => '2026-11-19', 'lines' => [
        ['item_id' => $this->fabric['id'], 'quantity_milli' => 300000, 'unit_cost_minor' => 45000],
        ['item_id' => $this->button['id'], 'quantity_milli' => 5000000, 'unit_cost_minor' => 80],
    ]])->assertCreated()->json('data');
    $this->asToken($keeper)->postJson("/api/organizations/{$c1->id}/inventory/documents/{$receipt['id']}/post", ['base_version' => $receipt['version']])->assertOk();

    $fac = fn (string $path) => "/api/organizations/{$c1->id}/factory/{$path}";
    $this->fac = $fac;
    $buyer = $this->asToken($this->owner)->postJson($fac('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->owner, $c1);
    $style = fn (string $code) => $this->asToken($this->owner)->postJson($fac('styles'), ['buyer_id' => $buyer['id'], 'code' => $code, 'name' => 'Basic polo',
        'attribute_set_id' => $garment, 'variant_values' => ['size' => ['M', 'L'], 'color' => ['Navy']]])->assertCreated()->json('data');
    $this->buyer = $buyer;
    $this->style = $style('NW-2611');
    $this->bareStyle = $style('NW-EMPTY');
    // Fabric 2.400 kg a dozen +5%, two buttons a piece (24 a dozen).
    $this->asToken($this->owner)->putJson($fac("styles/{$this->style['id']}/bom"), ['base_version' => $this->style['version'], 'lines' => [
        ['item_id' => $this->fabric['id'], 'consumption_milli' => 2400, 'wastage_bp' => 500],
        ['item_id' => $this->button['id'], 'consumption_milli' => 24000, 'wastage_bp' => 0],
    ]])->assertOk();

    $this->devUser = staffWithRoles($c1, makeRole($c1, ['product_dev.view', 'product_dev.manage'], 'Product developer'));
    $this->dev = orgToken($this->devUser, $c1);
    $this->coster = orgToken(staffWithRoles($c1, makeRole($c1, ['product_dev.view', 'product_dev.cost'], 'Costing officer')), $c1);
    $this->head = orgToken(staffWithRoles($c1, makeRole($c1, ['product_dev.view', 'product_dev.approve'], 'Head')), $c1);
    $this->viewer = orgToken(staffWithRoles($c1, makeRole($c1, ['product_dev.view'], 'Viewer')), $c1);

    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/product-dev/{$path}";
    $this->post = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->api)($path, $unit), $data);
    $this->patch = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->patchJson(($this->api)($path, $unit), $data);
    $this->get = fn (string $token, string $path, $unit = null) => $this->asToken($token)->getJson(($this->api)($path, $unit));
    $this->step = fn (string $token, string $kind, array $record, string $step, array $data = []) => ($this->post)($token, "{$kind}/{$record['id']}/{$step}", ['base_version' => $record['version'], ...$data]);
    ($this->post)($this->dev, 'presets/garments/apply')->assertOk();
    $this->types = collect(($this->get)($this->dev, 'setup')->json('data.sample_types'))->keyBy('code');
    $this->components = collect(($this->get)($this->dev, 'setup')->json('data.cost_components'))->keyBy('code');
    $this->sample = fn (array $extra = [], ?string $token = null) => ($this->post)($token ?? $this->dev, 'samples', [
        'style_id' => $this->style['id'], 'sample_type_id' => $this->types['fit']['id'], 'quantity' => 2, ...$extra,
    ]);
    // A purchase order (approved) that paid 460.00 a kg of fabric.
    $order = (string) Str::ulid();
    DB::table('pro_orders')->insert(['id' => $order, 'organization_id' => $c1->id, 'unit_id' => $c1->id, 'number' => 'PO-2026-00001', 'status' => 'approved',
        'party_id' => (string) Str::ulid(), 'warehouse_id' => $this->store['id'], 'currency_code' => 'BDT', 'order_date' => '2026-11-10', 'total_minor' => 4600000,
        'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('pro_order_lines')->insert(['id' => (string) Str::ulid(), 'organization_id' => $c1->id, 'order_id' => $order, 'line_no' => 1,
        'item_id' => $this->fabric['id'], 'quantity_milli' => 100000, 'unit_price_minor' => 46000]);
});

it('adds the ready-made lists once and keeps codes unique per company', function () {
    expect($this->types->keys()->all())->toBe(['proto', 'fit', 'size_set', 'pp', 'shipment'])
        ->and($this->components['commercial']['kind'])->toBe('percent');
    expect(($this->post)($this->dev, 'presets/garments/apply')->assertOk()->json('data'))->toBe(['sample_types' => 0, 'cost_components' => 0]);
    expect(($this->post)($this->dev, 'presets/furniture/apply')->json('data'))->toBe(['sample_types' => 3, 'cost_components' => 4]);
    ($this->post)($this->dev, 'presets/../x/apply')->assertNotFound();
    ($this->post)($this->dev, 'sample-types', ['code' => 'fit', 'name' => ['en' => 'Fit again']])->assertUnprocessable()->assertJsonValidationErrors('code');
    ($this->post)($this->dev, 'cost-components', ['code' => 'dyeing', 'name' => ['en' => 'Dyeing']])->assertUnprocessable()->assertJsonValidationErrors('kind');
    $off = ($this->patch)($this->dev, "sample-types/{$this->types['proto']['id']}", ['base_version' => 1, 'is_active' => false])->assertOk()->json('data');
    expect($off['is_active'])->toBeFalse();
    ($this->patch)($this->dev, "cost-components/{$this->components['wash']['id']}", ['base_version' => 1, 'kind' => 'percent'])->assertUnprocessable()->assertJsonValidationErrors('kind');
    ($this->post)($this->viewer, 'sample-types', ['code' => 'lab', 'name' => ['en' => 'Lab dip']])->assertForbidden();
    // A switched-off kind is not offered and not taken.
    expect(collect(($this->get)($this->viewer, 'lookups')->json('data.sample_types'))->pluck('code')->all())->not->toContain('proto');
    ($this->sample)(['sample_type_id' => $this->types['proto']['id']])->assertUnprocessable()->assertJsonPath('code', 'inactive');
});

it('keeps tech pack versions: spec sheet and files while a draft, read-only once released, files only through a short signed link', function () {
    $specs = ['unit' => 'cm', 'points' => [['code' => 'A', 'name' => 'Chest 1" below armhole', 'tolerance' => 1, 'values' => ['M' => 52, 'L' => 55]]]];
    $v1 = ($this->post)($this->dev, "styles/{$this->style['id']}/tech-packs", ['specs' => $specs, 'op_id' => 'tp-1'])->assertCreated()->json('data');
    expect($v1)->toMatchArray(['version_no' => 1, 'status' => 'draft', 'specs' => $specs])->and($v1['can'])->toBe(['edit' => true, 'release' => true]);
    expect(($this->post)($this->dev, "styles/{$this->style['id']}/tech-packs", ['op_id' => 'tp-1'])->json('data.id'))->toBe($v1['id']);
    ($this->post)($this->dev, "styles/{$this->style['id']}/tech-packs")->assertStatus(409)->assertJsonPath('code', 'open_tech_pack');
    ($this->post)($this->dev, "styles/{$this->style['id']}/tech-packs", ['specs' => ['unit' => 'feet', 'points' => [['code' => 'A', 'name' => 'x', 'values' => [], 'extra' => 1]]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['specs.unit', 'specs.points.0']);

    // Files: kind by name and content, size by the rule; never SVG.
    $upload = fn (UploadedFile $file, string $kind = 'spec') => $this->asToken($this->dev)->post(($this->api)("tech-packs/{$v1['id']}/files"), ['file' => $file, 'kind' => $kind], ['Accept' => 'application/json']);
    $upload(UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $upload(UploadedFile::fake()->create('fake.pdf', 10, 'text/html'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $upload(UploadedFile::fake()->create('huge.pdf', 11000, 'application/pdf'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $withFile = $upload(UploadedFile::fake()->create('Polo spec.pdf', 200, 'application/pdf'))->assertCreated()->json('data');
    $file = $withFile['files'][0];
    expect($file)->toMatchArray(['kind' => 'spec', 'title' => 'Polo spec', 'mime' => 'application/pdf']);
    $stored = DB::table('pd_tech_pack_files')->where('id', $file['id'])->value('file_path');
    expect($stored)->toStartWith("product-dev/{$this->w->c1->id}/")->and(Storage::disk('local')->exists($stored))->toBeTrue();

    $url = ($this->get)($this->viewer, "tech-packs/{$v1['id']}/files/{$file['id']}/link")->assertOk()->json('data.url');
    $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(AuditLog::query()->where('action', 'product_dev.tech_pack_file_opened')->count())->toBe(1);
    $this->get(str_replace($this->w->c1->id, $this->w->c2->id, $url))->assertForbidden();
    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();

    // Released: read-only; the next version starts from its specs and supersedes it when released.
    $v1 = ($this->patch)($this->dev, "tech-packs/{$v1['id']}", ['base_version' => $withFile['version'], 'note' => 'Buyer comments in'])->assertOk()->json('data');
    $v1 = ($this->post)($this->dev, "tech-packs/{$v1['id']}/release", ['base_version' => $v1['version']])->assertOk()->json('data');
    expect($v1)->toMatchArray(['status' => 'released', 'can' => ['edit' => false, 'release' => false]]);
    ($this->patch)($this->dev, "tech-packs/{$v1['id']}", ['base_version' => $v1['version'], 'note' => 'late'])->assertStatus(409);
    $upload(UploadedFile::fake()->create('more.pdf', 10, 'application/pdf'))->assertStatus(409);
    $this->asToken($this->dev)->deleteJson(($this->api)("tech-packs/{$v1['id']}/files/{$file['id']}"))->assertStatus(409);
    $v2 = ($this->post)($this->dev, "styles/{$this->style['id']}/tech-packs")->assertCreated()->json('data');
    expect($v2)->toMatchArray(['version_no' => 2, 'specs' => $specs, 'files' => []]);
    ($this->post)($this->dev, "tech-packs/{$v2['id']}/release", ['base_version' => $v2['version']])->assertOk();
    expect(collect(($this->get)($this->viewer, "styles/{$this->style['id']}/tech-packs")->json('data'))->pluck('status', 'version_no')->all())
        ->toBe([2 => 'released', 1 => 'superseded']);
    ($this->post)($this->viewer, "styles/{$this->style['id']}/tech-packs")->assertForbidden();
});

it('runs a sample through rounds: made, sent, rejected with the buyer\'s comment, the next round approved', function () {
    Event::fake([SampleApproved::class, SampleRejected::class]);
    $pack = ($this->post)($this->dev, "styles/{$this->style['id']}/tech-packs")->json('data');
    $other = ($this->post)($this->dev, "styles/{$this->bareStyle['id']}/tech-packs")->json('data');
    ($this->sample)(['tech_pack_id' => $other['id']])->assertUnprocessable()->assertJsonPath('code', 'tech_pack_of_other_style');
    ($this->sample)(['variant' => ['size' => 'XXL']])->assertUnprocessable();
    ($this->sample)(['owner_id' => (string) Str::ulid()])->assertUnprocessable()->assertJsonValidationErrors('owner_id');

    $sample = ($this->sample)(['tech_pack_id' => $pack['id'], 'variant' => ['size' => 'M'], 'op_id' => 'smp-1'])->assertCreated()->json('data');
    expect($sample)->toMatchArray(['number' => 'SMP-2026-00001', 'round' => 1, 'status' => 'requested', 'state' => 'due', 'buyer' => 'Nordic Wear AB',
        'style_code' => 'NW-2611', 'sample_type_code' => 'fit', 'variant' => 'M', 'requested_on' => '2026-11-20', 'due_on' => '2026-11-27', 'owner_id' => $this->devUser->id]);
    expect(($this->sample)(['op_id' => 'smp-1'])->json('data.id'))->toBe($sample['id']);

    $sample = ($this->step)($this->dev, 'samples', $sample, 'start')->assertOk()->json('data');
    ($this->step)($this->dev, 'samples', $sample, 'send', ['sent_on' => '2026-11-21'])->assertUnprocessable()->assertJsonValidationErrors('sent_on');
    ($this->step)($this->dev, 'samples', $sample, 'cancel')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $sample = ($this->step)($this->dev, 'samples', $sample, 'send', ['courier_ref' => 'DHL 778812'])->assertOk()->json('data');
    expect($sample)->toMatchArray(['status' => 'sent', 'sent_on' => '2026-11-20', 'courier_ref' => 'DHL 778812'])->and($sample['can']['decide'])->toBeTrue();
    ($this->patch)($this->dev, "samples/{$sample['id']}", ['base_version' => $sample['version'], 'quantity' => 3])->assertStatus(409);
    ($this->step)($this->dev, 'samples', $sample, 'reject')->assertUnprocessable()->assertJsonValidationErrors('comment');
    $rejected = ($this->step)($this->dev, 'samples', $sample, 'reject', ['comment' => 'Chest 1 cm too wide'])->assertOk()->json('data');
    expect($rejected)->toMatchArray(['status' => 'rejected', 'buyer_comment' => 'Chest 1 cm too wide', 'decided_on' => '2026-11-20'])->and($rejected['can']['next_round'])->toBeTrue();
    Event::assertDispatched(SampleRejected::class, fn ($event) => $event->sampleId === $sample['id']);

    // Round 2: same number, due anew; round 1 cannot be repeated.
    $second = ($this->step)($this->dev, 'samples', $rejected, 'next-round', ['due_on' => '2026-11-25'])->assertCreated()->json('data');
    expect($second)->toMatchArray(['number' => 'SMP-2026-00001', 'round' => 2, 'status' => 'requested', 'due_on' => '2026-11-25', 'buyer_comment' => null, 'variant' => 'M']);
    $rejected = ($this->get)($this->dev, "samples/{$rejected['id']}")->json('data');
    expect($rejected['can']['next_round'])->toBeFalse()->and(collect($rejected['rounds'])->pluck('round')->all())->toBe([2, 1]);
    ($this->step)($this->dev, 'samples', $rejected, 'next-round')->assertStatus(409);

    $second = ($this->step)($this->dev, 'samples', ($this->step)($this->dev, 'samples', $second, 'start')->json('data'), 'send')->json('data');
    expect(($this->step)($this->dev, 'samples', $second, 'approve', ['comment' => 'OK for PP'])->assertOk()->json('data.status'))->toBe('approved');
    Event::assertDispatched(SampleApproved::class, fn ($event) => $event->sampleId === $second['id']);

    // Late or due: the list and "mine".
    $late = ($this->sample)(['requested_on' => '2026-11-12', 'due_on' => '2026-11-18'])->json('data');
    $due = ($this->get)($this->viewer, 'samples/due')->assertOk()->json('data');
    expect(collect($due)->pluck('state', 'id')->all())->toBe([$late['id'] => 'late']);
    expect(($this->get)($this->viewer, 'samples/due?mine=1')->json('data'))->toBe([]);
    expect(($this->get)($this->dev, 'samples/due?mine=1')->json('data'))->toHaveCount(1);
    expect(AuditLog::query()->where('action', 'like', 'product_dev.sample_%')->count())->toBeGreaterThanOrEqual(9);
});

it('builds a cost sheet from the BOM, the last purchase price and the rules, checked by someone else, never changed once approved', function () {
    Event::fake([CostSheetApproved::class]);
    trustedOrgRule($this->w->c1, 'product_dev.cost_per_minute', ['currency_code' => 'BDT', 'milli_minor' => 600000]);
    $style = $this->style['id'];

    $sheet = ($this->post)($this->coster, "styles/{$style}/cost-sheets", ['op_id' => 'cs-1'])->assertCreated()->json('data');
    expect($sheet)->toMatchArray(['number' => 'CS-2026-00001', 'revision' => 1, 'status' => 'draft', 'currency_code' => 'BDT', 'per_pieces' => 12,
        'cost_per_minute_milli' => 600000, 'overhead_bp' => 0, 'profit_bp' => 1000, 'smv_milli' => 0])
        ->and(collect($sheet['lines'])->pluck('unit_price_minor', 'item_sku')->all())->toBe(['FAB-JERSEY' => 46000, 'BTN-12L' => 0])
        ->and($sheet['lines'][0]['component'])->toBe('Fabric');
    expect(($this->post)($this->coster, "styles/{$style}/cost-sheets", ['op_id' => 'cs-1'])->json('data.id'))->toBe($sheet['id']);
    ($this->post)($this->coster, "styles/{$style}/cost-sheets")->assertStatus(409)->assertJsonPath('code', 'open_cost_sheet');

    // Per dozen: fabric 2.520 kg x 460.00, buttons 24 x 0.80, wash 60.00, 12 minutes x 12 pieces x 6.00, commercial 2%, profit 10%.
    $lines = [
        ['kind' => 'material', 'component_id' => $this->components['fabric']['id'], 'item_id' => $this->fabric['id'], 'consumption_milli' => 2400, 'wastage_bp' => 500, 'unit_price_minor' => 46000],
        ['kind' => 'material', 'component_id' => $this->components['trims']['id'], 'item_id' => $this->button['id'], 'consumption_milli' => 24000, 'unit_price_minor' => 80],
        ['kind' => 'fixed', 'component_id' => $this->components['wash']['id'], 'amount_minor' => 6000],
        ['kind' => 'percent', 'component_id' => $this->components['commercial']['id'], 'rate_bp' => 200],
    ];
    ($this->patch)($this->coster, "cost-sheets/{$sheet['id']}", ['base_version' => $sheet['version'], 'lines' => [['kind' => 'fixed', 'component_id' => $this->components['fabric']['id']]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['lines.0.component_id', 'lines.0.amount_minor']);
    $sheet = ($this->patch)($this->coster, "cost-sheets/{$sheet['id']}", ['base_version' => $sheet['version'], 'smv_milli' => 12000, 'lines' => $lines])->assertOk()->json('data');
    expect($sheet)->toMatchArray(['material_minor' => 117840, 'labour_minor' => 86400, 'other_minor' => 10205, 'overhead_minor' => 0,
        'total_cost_minor' => 214445, 'profit_minor' => 21445, 'price_minor' => 235890, 'piece_price_minor' => 19658])
        ->and(collect($sheet['lines'])->pluck('amount_minor')->all())->toBe([115920, 1920, 6000, 4205]);

    // Checked by someone else (rule on by default): not by who wrote it, not by a coster.
    $sheet = ($this->step)($this->coster, 'cost-sheets', $sheet, 'submit')->assertOk()->json('data');
    expect($sheet['status'])->toBe('submitted');
    ($this->step)($this->coster, 'cost-sheets', $sheet, 'approve')->assertForbidden();
    ($this->step)($this->head, 'cost-sheets', $sheet, 'return')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $sheet = ($this->step)($this->head, 'cost-sheets', $sheet, 'return', ['reason' => 'Check the fabric price'])->assertOk()->json('data');
    expect($sheet)->toMatchArray(['status' => 'draft', 'return_reason' => 'Check the fabric price']);
    $sheet = ($this->step)($this->coster, 'cost-sheets', $sheet, 'submit')->json('data');
    expect(($this->get)($this->head, "cost-sheets/{$sheet['id']}")->json('data.can'))->toMatchArray(['approve' => true, 'edit' => false]);
    $sheet = ($this->step)($this->head, 'cost-sheets', $sheet, 'approve')->assertOk()->json('data');
    expect($sheet['status'])->toBe('approved');
    Event::assertDispatched(CostSheetApproved::class, fn ($event) => $event->costSheetId === $sheet['id']);
    ($this->patch)($this->coster, "cost-sheets/{$sheet['id']}", ['base_version' => $sheet['version'], 'profit_bp' => 0])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    expect(app(ApprovedCosts::class)->forStyle($this->w->c1, $style))->toMatchArray(['number' => 'CS-2026-00001', 'piece_price_minor' => 19658]);

    // Revision 2 starts from revision 1; approved, it supersedes it.
    $second = ($this->post)($this->coster, "styles/{$style}/cost-sheets")->assertCreated()->json('data');
    expect($second)->toMatchArray(['number' => 'CS-2026-00001', 'revision' => 2, 'price_minor' => 235890])->and($second['lines'])->toHaveCount(4);
    $second = ($this->patch)($this->coster, "cost-sheets/{$second['id']}", ['base_version' => $second['version'], 'profit_bp' => 800])->json('data');
    $second = ($this->step)($this->head, 'cost-sheets', ($this->step)($this->coster, 'cost-sheets', $second, 'submit')->json('data'), 'approve')->assertOk()->json('data');
    expect(collect(($this->get)($this->head, "styles/{$style}/cost-sheets")->json('data'))->pluck('status', 'revision')->all())->toBe([2 => 'approved', 1 => 'superseded']);

    // Nobody approves their own, where a company lets one person hold both sides.
    trustedOrgRule($this->w->c1, 'access.separation_of_duties', []);
    $both = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['product_dev.view', 'product_dev.cost', 'product_dev.approve'], 'Both')), $this->w->c1);
    $own = ($this->post)($both, "styles/{$style}/cost-sheets")->json('data');
    $own = ($this->step)($both, 'cost-sheets', $own, 'submit')->json('data');
    expect($own['can']['approve'])->toBeFalse();
    ($this->step)($both, 'cost-sheets', $own, 'approve')->assertForbidden()->assertJsonPath('code', 'own_record');

    // Nothing to cost: refused.
    $empty = ($this->post)($this->coster, "styles/{$this->bareStyle['id']}/cost-sheets", ['currency_code' => 'USD'])->assertCreated()->json('data');
    expect($empty)->toMatchArray(['currency_code' => 'USD', 'cost_per_minute_milli' => 0, 'lines' => []]);
    ($this->step)($this->coster, 'cost-sheets', $empty, 'submit')->assertUnprocessable()->assertJsonPath('code', 'empty_sheet');

    // Prices are not for every viewer.
    ($this->get)($this->viewer, 'cost-sheets')->assertForbidden();
    ($this->get)($this->dev, "cost-sheets/{$sheet['id']}")->assertForbidden();
});

it('works the numbers half up on integer minor units, per dozen and per piece', function () {
    $totals = CostSheets::compute(1, 7333, 65, 250, 1200, [
        ['kind' => 'material', 'consumption_milli' => 333, 'wastage_bp' => 333, 'unit_price_minor' => 199],
        ['kind' => 'percent', 'rate_bp' => 150],
    ]);
    // In minor units: 0.344 x 199 = 68; labour 7.333 min x 0.065 = 0.48 -> 0; 1.5% of 68 = 1; overhead 2.5% of 69 = 2; profit 12% of 71 = 9.
    expect($totals)->toMatchArray(['material_minor' => 68, 'labour_minor' => 0, 'other_minor' => 1, 'total_cost_minor' => 71, 'price_minor' => 80, 'piece_price_minor' => 80]);
    expect(CostSheets::divide(5, 2))->toBe(3)->and(CostSheets::divide(4, 3))->toBe(1);
});

it('sets an approval rule and the due days at a branch, inside what its company allows', function () {
    trustedOrgRule($this->w->b1, 'product_dev.cost_approval', false);
    trustedOrgRule($this->w->b1, 'product_dev.sample_due_days', 3);
    expect(ruleFor('product_dev.cost_approval', $this->w->c1))->toBeTrue();

    $branch = ($this->post)($this->coster, "styles/{$this->style['id']}/cost-sheets", ['unit_id' => $this->w->b1->id])->assertCreated()->json('data');
    $branch = ($this->patch)($this->coster, "cost-sheets/{$branch['id']}", ['base_version' => $branch['version'], 'lines' => [['kind' => 'fixed', 'amount_minor' => 100]]])->json('data');
    expect(($this->step)($this->coster, 'cost-sheets', $branch, 'submit')->assertOk()->json('data.status'))->toBe('approved');
    expect(($this->sample)(['unit_id' => $this->w->b1->id])->json('data.due_on'))->toBe('2026-11-23')
        ->and(($this->sample)()->json('data.due_on'))->toBe('2026-11-27');
});

it('compares the approved cost sheet with what the order really used', function () {
    $order = $this->asToken($this->owner)->postJson(($this->fac)('orders'), ['style_id' => $this->style['id'], 'ship_on' => '2026-12-15', 'unit_price_minor' => 425, 'lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 600], ['variant' => ['size' => 'L', 'color' => 'Navy'], 'quantity' => 240],
    ]])->assertCreated()->json('data');
    ($this->get)($this->coster, "orders/{$order['id']}/costing")->assertNotFound()->assertJsonPath('code', 'no_approved_sheet');

    trustedOrgRule($this->w->c1, 'product_dev.cost_approval', false);
    $sheet = ($this->post)($this->coster, "styles/{$this->style['id']}/cost-sheets")->json('data');
    ($this->step)($this->coster, 'cost-sheets', $sheet, 'submit')->assertOk();
    $this->asToken($this->owner)->postJson(($this->fac)("orders/{$order['id']}/confirm"), ['base_version' => $order['version']])->assertOk();
    // 100 kg of fabric (at 450.00) and 1,000 buttons (at 0.80) given to the floor.
    $this->asToken($this->keeper)->postJson(($this->fac)("orders/{$order['id']}/issues"), ['kind' => 'issue', 'warehouse_id' => $this->store['id'], 'lines' => [
        ['item_id' => $this->fabric['id'], 'quantity_milli' => 100000], ['item_id' => $this->button['id'], 'quantity_milli' => 1000000],
    ]])->assertCreated();

    $costing = ($this->get)($this->coster, "orders/{$order['id']}/costing")->assertOk()->json('data');
    $rows = collect($costing['materials'])->keyBy('item_sku');
    // 840 pieces: 176.400 kg of fabric at 460.00 planned; 1,680 buttons at 0 (no purchase price).
    expect($costing)->toMatchArray(['comparable' => true, 'actual_currency' => 'BDT', 'good_pieces' => 0, 'price_gap_minor' => null,
        'planned_material_minor' => 8114400, 'actual_material_minor' => 4580000, 'material_variance_minor' => -3534400])
        ->and($rows['FAB-JERSEY'])->toMatchArray(['planned_milli' => 176400, 'actual_milli' => 100000, 'actual_minor' => 4500000, 'variance_milli' => -76400])
        ->and($rows['BTN-12L'])->toMatchArray(['planned_milli' => 1680000, 'actual_milli' => 1000000, 'planned_minor' => 0]);
    ($this->get)($this->viewer, "orders/{$order['id']}/costing")->assertForbidden();
    // The orders to pick from: the unit's, narrowed to a style.
    expect(collect(($this->get)($this->coster, 'orders')->assertOk()->json('data'))->pluck('id')->all())->toBe([$order['id']])
        ->and(($this->get)($this->coster, "orders?style_id={$this->bareStyle['id']}")->json('data'))->toBe([]);
    ($this->get)($this->viewer, 'orders')->assertForbidden();
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['product_dev.view', 'product_dev.cost'], 'Elsewhere')), $this->w->c2);
    expect(($this->get)($c2, 'orders', $this->w->c2)->assertOk()->json('data'))->toBe([]);
});

it('keeps product development to its permissions, the module being on, and the company and partner it belongs to', function () {
    $sample = ($this->sample)()->json('data');
    $branch = ($this->sample)(['unit_id' => $this->w->b1->id])->json('data');

    // No product development permission: refused; a viewer cannot write.
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['crm.view'], 'Not product dev')), $this->w->c1);
    ($this->get)($hr, 'samples')->assertForbidden();
    ($this->sample)([], $this->viewer)->assertForbidden();
    ($this->step)($this->viewer, 'samples', $sample, 'start')->assertForbidden();
    ($this->step)($this->dev, 'samples', $sample, 'fly')->assertNotFound()->assertJsonPath('code', 'unknown_step');

    // A branch reader sees the branch's sample, not the head office's.
    $reader = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['product_dev.view'], 'Branch viewer')), $this->w->b1);
    expect(collect(($this->get)($reader, 'samples', $this->w->b1)->assertOk()->json('data'))->pluck('id')->all())->toBe([$branch['id']]);
    ($this->get)($reader, "samples/{$sample['id']}", $this->w->b1)->assertNotFound();

    // Another company of the same partner, and another partner's client: not found; their styles neither.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['product_dev.view', 'product_dev.manage', 'product_dev.cost'], 'Elsewhere')), $this->w->c2);
    ($this->get)($c2, "samples/{$sample['id']}")->assertNotFound();
    ($this->get)($c2, "samples/{$sample['id']}", $this->w->c2)->assertNotFound();
    ($this->get)($c2, "styles/{$this->style['id']}/tech-packs", $this->w->c2)->assertNotFound()->assertJsonPath('code', 'style_not_found');
    ($this->post)($c2, 'samples', ['style_id' => $this->style['id'], 'sample_type_id' => $this->types['fit']['id']], $this->w->c2)->assertNotFound();
    ($this->post)($c2, "styles/{$this->style['id']}/cost-sheets", [], $this->w->c2)->assertNotFound();
    expect(collect(($this->get)($c2, 'lookups', $this->w->c2)->json('data.styles'))->pluck('id')->all())->not->toContain($this->style['id']);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['product_dev.view'], 'Other partner')), $this->w->c4);
    ($this->get)($c4, 'samples')->assertNotFound();
    expect(($this->get)($c4, 'samples', $this->w->c4)->assertOk()->json('data'))->toBe([])
        ->and(($this->get)($c4, 'setup', $this->w->c4)->json('data.sample_types'))->toBe([]);

    // Module off at the group: refused; data kept.
    toggles()->disable($this->w->g1, 'product_dev', 'Test', confirm: true);
    ($this->get)($this->dev, 'samples')->assertForbidden();
    ($this->sample)()->assertForbidden();
    expect(app(ApprovedCosts::class)->forStyle($this->w->c1, $this->style['id']))->toBeNull();
    toggles()->enable($this->w->g1, 'product_dev', 'Test');
    expect(($this->get)($this->dev, 'samples')->assertOk()->json('data'))->toHaveCount(2);
});

it('fills a new cost sheet without purchase prices when purchasing is off', function () {
    toggles()->disable($this->w->g1, 'procurement', 'Test', confirm: true);
    $sheet = ($this->post)($this->coster, "styles/{$this->style['id']}/cost-sheets")->assertCreated()->json('data');
    expect(collect($sheet['lines'])->pluck('unit_price_minor')->all())->toBe([0, 0])
        ->and(($this->get)($this->coster, 'lookups')->json('data.procurement'))->toBeFalse();
});
