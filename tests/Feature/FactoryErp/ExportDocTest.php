<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * MF-9 part 2: export document sets from an L/C's shipped shipments (one
 * live set each), the checklist the L/C asks for (added documents, scans
 * behind signed links), presented to the bank only when done (or where the
 * company allows), late presentation as a discrepancy, the bank's
 * discrepancies, acceptance and the due date with its bell; who may do
 * what, the module off, other companies and partners.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2] as $company) {
        $company->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach (['inventory', 'accounting', 'crm', 'factory_erp'] as $module) {
        toggles()->enable($this->w->g1, $module, 'Test setup');
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->fac = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/factory/{$path}";
    $inv = fn (string $path) => "/api/organizations/{$this->w->c1->id}/inventory/{$path}";

    setUpBooks($this, $this->token, $this->w->c1, ['template' => 'factory'])->assertCreated();
    $this->keeper = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['inventory.view', 'inventory.manage', 'factory_erp.view', 'factory_erp.issue'], 'Store keeper')), $this->w->c1);
    $post = fn (string $path, array $data) => ($this->as)($this->keeper)->postJson($inv($path), $data)->assertCreated()->json('data');
    $kg = $post('units', ['code' => 'KG', 'name' => ['en' => 'Kilogram'], 'decimals' => 3]);
    $pcs = $post('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->store = $post('warehouses', ['code' => 'MAIN', 'name' => ['en' => 'Main store'], 'unit_id' => $this->w->c1->id]);
    $fabric = $post('items', ['sku' => 'FAB', 'name' => ['en' => 'Fabric'], 'unit_id' => $kg['id'], 'kind' => 'stock']);
    $this->polo = $post('items', ['sku' => 'FG-POLO', 'name' => ['en' => 'Polo (finished)'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $receipt = ($this->as)($this->keeper)->postJson($inv('documents'), ['type' => 'receipt', 'warehouse_id' => $this->store['id'], 'document_date' => '2026-11-01',
        'lines' => [['item_id' => $fabric['id'], 'quantity_milli' => 200000, 'unit_cost_minor' => 45000]]])->assertCreated()->json('data');
    ($this->as)($this->keeper)->postJson($inv("documents/{$receipt['id']}/post"), ['base_version' => $receipt['version']])->assertOk();

    $this->buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB', 'email' => 'orders@nordic.example'])->assertCreated()->json('data');
    $this->garment = garmentSet($this, $this->token, $this->w->c1);
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $this->buyer['id'], 'code' => 'NW-2611', 'name' => 'Basic polo', 'attribute_set_id' => $this->garment, 'variant_values' => ['size' => ['M', 'L'], 'color' => ['Navy']],
        'finished_item_id' => $this->polo['id']])->assertCreated()->json('data');
    ($this->as)()->putJson(($this->fac)("styles/{$style['id']}/bom"), ['base_version' => 1, 'lines' => [['item_id' => $fabric['id'], 'consumption_milli' => 2400, 'wastage_bp' => 500]]])->assertOk();
    // 600 pieces at 4.25 USD.
    $this->order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'po_number' => 'PO-4471', 'ship_on' => '2026-12-15', 'unit_price_minor' => 425,
        'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 400], ['variant' => ['size' => 'L', 'color' => 'Navy'], 'quantity' => 200]]])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/confirm"), ['base_version' => 1])->assertOk();
    // 100 kg on the floor (4,500,000), all cut, sewn and in the store: 7,500 a piece.
    ($this->as)($this->keeper)->postJson(($this->fac)("orders/{$this->order['id']}/issues"), ['kind' => 'issue', 'warehouse_id' => $this->store['id'], 'allow_over' => true,
        'lines' => [['item_id' => $fabric['id'], 'quantity_milli' => 100000]]])->assertCreated();
    $cells = [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 400], ['variant' => ['size' => 'L', 'color' => 'Navy'], 'quantity' => 200]];
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/cuttings"), ['lines' => $cells])->assertCreated();
    $line = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'L-01', 'name' => 'Line 1'])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)('outputs'), ['line_id' => $line['id'], 'order_id' => $this->order['id'], 'hour' => 9,
        'lines' => array_map(fn (array $cell) => ['variant' => $cell['variant'], 'good' => $cell['quantity']], $cells)])->assertCreated();
    ($this->as)($this->keeper)->postJson(($this->fac)("orders/{$this->order['id']}/receipts"), ['warehouse_id' => $this->store['id'], 'is_last' => true, 'lines' => $cells])->assertCreated();

    $this->shipment = fn (array $data = [], ?string $token = null) => ($this->as)($token)->postJson(($this->fac)('shipments'), [
        'order_id' => $this->order['id'], 'ship_on' => '2026-11-02', 'mode' => 'sea', 'carrier' => 'Maersk Line', 'transport_ref' => 'BL-778812', 'destination' => 'Gothenburg, Sweden',
        'warehouse_id' => $this->store['id'], 'exchange_rate' => '110.5',
        'cartons' => [['from_no' => 1, 'to_no' => 20, 'variant' => ['size' => 'M', 'color' => 'Navy'], 'pieces_each' => 12, 'net_grams_each' => 4800, 'gross_grams_each' => 5400, 'length_mm' => 600, 'width_mm' => 400, 'height_mm' => 300]],
        ...$data,
    ]);
    $this->passFinal = function () {
        $qc = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.qc'], 'QC')), $this->w->c1);
        ($this->as)($qc)->postJson(($this->fac)('inspections'), ['kind' => 'final', 'order_id' => $this->order['id'], 'lot_size' => 600])->assertCreated()->assertJsonPath('data.result', 'pass');
    };

    ($this->passFinal)();
    $this->lc = fn (array $data = [], ?string $token = null) => ($this->as)($token)->postJson(($this->fac)('lcs'), [
        'buyer_id' => $this->buyer['id'], 'number' => 'LC-0042/26', 'issued_on' => '2026-10-20', 'issuing_bank' => 'SEB, Stockholm', 'advising_bank' => 'Dutch-Bangla Bank, Dhaka',
        'currency' => 'USD', 'amount_minor' => 200000, 'tolerance_bp' => 500, 'latest_ship_on' => '2026-11-30', 'expires_on' => '2026-12-15',
        'partial_allowed' => true, 'payment_days' => 60, 'port_loading' => 'Chattogram', 'port_discharge' => 'Gothenburg',
        'documents' => ['commercial_invoice', 'packing_list', 'bill_of_lading', 'beneficiary_certificate'], 'order_ids' => [$this->order['id']], ...$data,
    ]);
    Storage::fake('local');
    $this->commercial = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.commercial'], 'Commercial')), $this->w->c1);
    $this->manager = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.manage'], 'Factory manager')), $this->w->c1);
    $this->lcData = ($this->lc)()->assertCreated()->json('data');
    // Two shipments under the L/C, shipped: 240 pieces (1,020.00) on 25 Oct and 120 pieces (510.00) on 2 Nov; a third left as a draft.
    $ship = function (array $data) {
        $made = ($this->shipment)($data)->assertCreated()->json('data');
        ($this->as)($this->keeper)->postJson(($this->fac)("shipments/{$made['id']}/ship"), ['base_version' => 1])->assertOk();

        return $made['id'];
    };
    $this->first = $ship(['ship_on' => '2026-10-25']);
    $this->second = $ship(['cartons' => [['from_no' => 21, 'to_no' => 30, 'variant' => ['size' => 'M', 'color' => 'Navy'], 'pieces_each' => 12]]]);
    $this->draft = ($this->shipment)(['cartons' => [['from_no' => 31, 'to_no' => 32, 'variant' => ['size' => 'L', 'color' => 'Navy'], 'pieces_each' => 12]]])->assertCreated()->json('data.id');
    $this->make = fn (array $data = [], ?string $token = null) => ($this->as)($token ?? $this->commercial)->postJson(($this->fac)('export-docs'), [
        'lc_id' => $this->lcData['id'], 'shipment_ids' => [$this->first, $this->second], ...$data,
    ]);
    $this->step = fn (string $id, string $step, array $data = [], ?string $token = null) => ($this->as)($token ?? $this->commercial)
        ->postJson(($this->fac)("export-docs/{$id}/{$step}"), $data);
    $this->doneAll = function (array $set) {
        foreach (($this->as)($this->commercial)->getJson(($this->fac)("export-docs/{$set['id']}"))->json('meta.items') as $item) {
            ($this->as)($this->commercial)->patchJson(($this->fac)("export-docs/{$set['id']}/items/{$item['id']}"), ['ref_no' => strtoupper($item['document']).'-1', 'issued_on' => '2026-11-02', 'done' => true])->assertOk();
        }
    };
});

it('makes a document set from the L/C\'s shipped shipments with the checklist the L/C asks for', function () {
    $made = ($this->make)()->assertCreated();
    $set = $made->json('data');
    expect($set)->toMatchArray(['number' => 'ED-2026-00001', 'status' => 'draft', 'currency' => 'USD', 'value_minor' => 153000, 'discrepancies' => []]);
    expect(collect($made->json('meta.items'))->pluck('document')->all())->toBe(['commercial_invoice', 'packing_list', 'bill_of_lading', 'beneficiary_certificate']);
    expect(AuditLog::query()->where('action', 'factory_erp.export_docs_made')->exists())->toBeTrue();

    // A shipment goes in one live set; a draft shipment is not ready.
    ($this->make)(['shipment_ids' => [$this->first]])->assertUnprocessable()->assertJsonPath('code', 'shipment_not_free');
    ($this->make)(['shipment_ids' => [$this->draft]])->assertUnprocessable()->assertJsonPath('code', 'shipment_not_free');
    ($this->make)(['shipment_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('shipment_ids');
    ($this->make)(['value_minor' => 1])->assertUnprocessable();

    // The checklist: one the L/C did not ask for can be added (and removed); the L/C's stay.
    $extra = ($this->as)($this->commercial)->postJson(($this->fac)("export-docs/{$set['id']}/items"), ['document' => 'certificate_of_origin'])->assertCreated()->json('data');
    expect($extra['required'])->toBeFalse();
    ($this->as)($this->commercial)->postJson(($this->fac)("export-docs/{$set['id']}/items"), ['document' => 'packing_list'])->assertUnprocessable();
    ($this->as)($this->commercial)->deleteJson(($this->fac)("export-docs/{$set['id']}/items/{$extra['id']}"))->assertOk();
    $required = $made->json('meta.items.0.id');
    ($this->as)($this->commercial)->deleteJson(($this->fac)("export-docs/{$set['id']}/items/{$required}"))->assertStatus(409);

    // Only the second shipment: the value follows.
    $changed = ($this->as)($this->commercial)->patchJson(($this->fac)("export-docs/{$set['id']}"), ['shipment_ids' => [$this->second], 'base_version' => 1])->assertOk();
    expect($changed->json('data.value_minor'))->toBe(51000);
    expect(collect($changed->json('meta.free_shipments'))->pluck('id')->all())->toBe([$this->first]);

    // Cancelled: its shipments are free again.
    ($this->step)($set['id'], 'cancel', ['base_version' => 2])->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->make)()->assertCreated()->assertJsonPath('data.number', 'ED-2026-00002');
    expect(($this->as)()->getJson(($this->fac)("lcs/{$this->lcData['id']}"))->json('meta.export_docs'))->toHaveCount(2);
});

it('goes to the bank only with its documents done, then is found discrepant or accepted with its due date', function () {
    $set = ($this->make)()->assertCreated()->json('data');
    ($this->step)($set['id'], 'submit', ['submitted_on' => '2026-11-02', 'base_version' => 1])->assertUnprocessable()
        ->assertJsonPath('code', 'export_docs_incomplete')->assertJsonPath('documents', ['commercial_invoice', 'packing_list', 'bill_of_lading', 'beneficiary_certificate']);
    ($this->doneAll)($set);
    ($this->step)($set['id'], 'submit', ['submitted_on' => '2026-11-03', 'base_version' => 1])->assertUnprocessable()->assertJsonPath('code', 'future_date');
    // Presented 8 days after the first shipment, where the company allows 5: late.
    orgRule($this->w->c1, 'factory_erp.presentation_days', 5);
    $submitted = ($this->step)($set['id'], 'submit', ['submitted_on' => '2026-11-02', 'bank_ref' => 'DBBL/FDBC/2026/118', 'base_version' => 1])->assertOk()->json('data');
    expect($submitted)->toMatchArray(['status' => 'submitted', 'bank_ref' => 'DBBL/FDBC/2026/118', 'discrepancies' => ['presented_late']]);
    // No more changes to the checklist at the bank.
    $item = ($this->as)($this->commercial)->getJson(($this->fac)("export-docs/{$set['id']}"))->json('meta.items.0.id');
    ($this->as)($this->commercial)->patchJson(($this->fac)("export-docs/{$set['id']}/items/{$item}"), ['done' => false])->assertStatus(409);

    ($this->step)($set['id'], 'discrepant', ['notes' => [], 'base_version' => 2])->assertUnprocessable()->assertJsonValidationErrors('notes');
    ($this->step)($set['id'], 'discrepant', ['notes' => ['Late presentation', 'B/L date differs'], 'base_version' => 2])->assertOk()->assertJsonPath('data.bank_notes', ['Late presentation', 'B/L date differs']);
    ($this->step)($set['id'], 'accept', ['accepted_on' => '2026-11-01', 'base_version' => 3])->assertUnprocessable()->assertJsonValidationErrors('accepted_on');
    $accepted = ($this->step)($set['id'], 'accept', ['accepted_on' => '2026-11-02', 'base_version' => 3])->assertOk()->json('data');
    // 60 days after acceptance; the buyer waived the discrepancies.
    expect($accepted)->toMatchArray(['status' => 'accepted', 'due_on' => '2027-01-01', 'buyer_waived' => true]);
    expect(AuditLog::query()->whereIn('action', ['factory_erp.export_docs_submitted', 'factory_erp.export_docs_discrepant', 'factory_erp.export_docs_accepted'])->count())->toBe(3);

    $bell = fn () => collect(($this->as)($this->commercial)->getJson('/api/attention')->assertOk()->json('data'))->pluck('key')->all();
    expect($bell())->not->toContain('factory_erp.export_due');
    orgRule($this->w->c1, 'factory_erp.export_due_warn_days', 60);
    expect($bell())->toContain('factory_erp.export_due');

    ($this->as)($this->commercial)->getJson(($this->fac)('export-docs?status=accepted'))->assertOk()->assertJsonCount(1, 'data');
});

it('keeps the documents\' scans behind short-lived links', function () {
    $set = ($this->make)()->assertCreated();
    $item = $set->json('meta.items.0');
    $path = ($this->fac)("export-docs/{$set->json('data.id')}/items/{$item['id']}");
    ($this->as)($this->commercial)->post("{$path}/file", ['file' => UploadedFile::fake()->create('invoice.html', 10, 'text/html')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    ($this->as)($this->commercial)->post("{$path}/file", ['file' => UploadedFile::fake()->create('invoice.pdf', 30, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.has_file', true);
    $url = ($this->as)($this->keeper)->getJson("{$path}/link")->assertOk()->json('data.url');
    $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
    expect(AuditLog::query()->where('action', 'factory_erp.export_doc_file_opened')->exists())->toBeTrue();
});

it('keeps document sets to their permission, the module being on, and their company and partner', function () {
    $set = ($this->make)()->assertCreated()->json('data');
    $merchandiser = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.merchandise'], 'Merchandiser')), $this->w->c1);
    ($this->as)($merchandiser)->getJson(($this->fac)("export-docs/{$set['id']}"))->assertOk()->assertJsonPath('meta.can.commercial', false);
    ($this->make)([], $merchandiser)->assertForbidden();
    // A company that lets incomplete sets go to the bank.
    orgRule($this->w->c1, 'factory_erp.export_docs_complete_to_submit', false);
    ($this->step)($set['id'], 'submit', ['submitted_on' => '2026-11-02', 'base_version' => 1])->assertOk();
    // At the bank: only a manager cancels it.
    ($this->step)($set['id'], 'cancel', ['base_version' => 2])->assertForbidden();
    ($this->step)($set['id'], 'cancel', ['base_version' => 2, 'reason' => 'Bank returned it'], $this->manager)->assertOk();

    foreach ([$this->w->c2, $this->w->c4] as $unit) {
        $unit->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach (['inventory', 'accounting', 'crm', 'factory_erp'] as $module) {
        toggles()->enable($this->w->g3, $module, 'Test setup');
    }
    foreach ([$this->w->c2, $this->w->c4] as $unit) {
        $token = orgToken(staffWithRoles($unit, makeRole($unit, ['factory_erp.view', 'factory_erp.commercial', 'factory_erp.manage'], 'Elsewhere')), $unit);
        ($this->as)($token)->getJson(($this->fac)("export-docs/{$set['id']}", $unit))->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("export-docs/{$set['id']}/submit", $unit), ['submitted_on' => '2026-11-02', 'base_version' => 3])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('export-docs', $unit), ['lc_id' => $this->lcData['id'], 'shipment_ids' => [$this->first]])->assertNotFound();
        expect(($this->as)($token)->getJson(($this->fac)('export-docs', $unit))->assertOk()->json('data'))->toBe([]);
    }

    toggles()->disable($this->w->c1, 'factory_erp', 'Test');
    ($this->as)($this->commercial)->getJson(($this->fac)('export-docs'))->assertForbidden();
});
