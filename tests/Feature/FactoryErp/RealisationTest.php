<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * MF-9 part 3: realisation of accepted export document sets (in parts,
 * retention and charges, short with a reason, BTB L/Cs paid from proceeds,
 * the buyer's invoices received in Accounting and the rest journalled,
 * append-only with a manager's reversal), the L/C position and dues, cash
 * incentive claims by the company's percent; who may do what, the module
 * off, other companies and partners.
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
    // MF-9 part 3: the set made, presented and accepted on 2 Nov; due 1 Jan 2027.
    $this->set = ($this->make)()->assertCreated()->json('data');
    ($this->doneAll)($this->set);
    ($this->step)($this->set['id'], 'submit', ['submitted_on' => '2026-11-02', 'base_version' => 1])->assertOk();
    ($this->step)($this->set['id'], 'accept', ['accepted_on' => '2026-11-02', 'base_version' => 2])->assertOk();
    $this->realise = fn (array $data = [], ?string $token = null) => ($this->as)($token ?? $this->commercial)->postJson(($this->fac)("export-docs/{$this->set['id']}/realisations"), [
        'received_on' => '2026-11-02', 'amount_minor' => 100000, 'exchange_rate' => '112', 'op_id' => 'op-'.Str::random(12), ...$data,
    ]);
    // The buyer's invoices (made as drafts when shipped) posted by accounts.
    $this->postInvoices = function () {
        trustedOrgRule($this->w->c1, 'accounting.allow_backdated_entries_days', 30);
        $sales = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['accounting.view', 'accounting.sell'], 'Sales accountant')), $this->w->c1);
        foreach (DB::table('fac_shipments')->whereIn('id', [$this->first, $this->second])->pluck('invoice_id') as $invoice) {
            $version = DB::table('acc_documents')->where('id', $invoice)->value('version');
            ($this->as)($sales)->postJson("/api/organizations/{$this->w->c1->id}/accounting/documents/{$invoice}/submit", ['base_version' => $version])->assertOk();
        }
    };
});

it('records the money in parts with retention and charges, receives the buyer\'s invoices and books the rest', function () {
    // Invoices still drafts: accounts post them first.
    ($this->realise)()->assertUnprocessable()->assertJsonPath('code', 'invoices_not_posted');
    expect(DB::table('fac_realisations')->count())->toBe(0);
    ($this->postInvoices)();
    trustedOrgRule($this->w->c1, 'factory_erp.erq_percent', '7.5');

    // 1,000.00 of 1,530.00 at 112, 15.00 charges: retention 75.00, net 910.00.
    ($this->realise)(['exchange_rate' => null])->assertUnprocessable()->assertJsonPath('code', 'rate_needed');
    ($this->realise)(['short_minor' => 100])->assertUnprocessable()->assertJsonValidationErrors('short_reason');
    ($this->realise)(['received_on' => '2026-11-01'])->assertUnprocessable()->assertJsonValidationErrors('received_on');
    ($this->realise)(['net_minor' => 1])->assertUnprocessable();
    $first = ($this->realise)(['bank_charges_minor' => 1500, 'bank_ref' => 'DBBL/RCV/77', 'op_id' => 'op-first-part'])->assertCreated();
    expect($first->json('data'))->toMatchArray(['amount_minor' => 100000, 'erq_minor' => 7500, 'net_minor' => 91000, 'rate_micro' => 112000000,
        'own_amount_minor' => 11200000, 'own_charges_minor' => 168000, 'own_erq_minor' => 840000, 'own_fx_minor' => 0]);
    expect($first->json('meta.set.status'))->toBe('accepted');
    // Received on the first invoice only (11,271,120 owed), as far as the money goes.
    expect(array_column($first->json('data.receipts'), 'amount_minor'))->toBe([11200000]);
    // The same entry sent twice is one.
    ($this->realise)(['bank_charges_minor' => 1500, 'op_id' => 'op-first-part'])->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));
    expect(DB::table('fac_realisations')->count())->toBe(1);

    // 530.00 left: more is refused.
    ($this->realise)(['amount_minor' => 60000])->assertUnprocessable()->assertJsonPath('code', 'realisation_over');

    // The rest: 500.00 paid, 30.00 short, a 200.00 BTB L/C paid by the bank out of it.
    $accountant = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['accounting.view', 'accounting.buy'], 'Accountant')), $this->w->c1);
    $mill = ($this->as)($accountant)->postJson("/api/organizations/{$this->w->c1->id}/accounting/parties", ['name' => 'Square Textiles Ltd', 'is_vendor' => true])->assertCreated()->json('data.id');
    $btb = ($this->as)($this->commercial)->postJson(($this->fac)('btb-lcs'), ['lc_id' => $this->lcData['id'], 'supplier_id' => $mill, 'currency' => 'USD', 'number' => 'BTB-001',
        'opened_on' => '2026-11-01', 'bank' => 'Dutch-Bangla Bank', 'amount_minor' => 20000, 'purpose' => 'fabric', 'usance_days' => 0, 'expires_on' => '2027-02-28'])->assertCreated()->json('data');
    $rest = ['amount_minor' => 50000, 'short_minor' => 3000, 'short_reason' => 'Late delivery claim', 'btbs' => [['btb_lc_id' => $btb['id'], 'amount_minor' => 20000]]];
    // Not accepted by the bank yet: it cannot be paid.
    ($this->realise)($rest)->assertUnprocessable()->assertJsonPath('code', 'btb_not_payable');
    ($this->as)($this->commercial)->postJson(($this->fac)("btb-lcs/{$btb['id']}/accept"), ['accepted_on' => '2026-11-01', 'accepted_minor' => 20000, 'base_version' => 1])->assertOk();
    $second = ($this->realise)($rest)->assertCreated();
    // Retention 37.50; net 500.00 - 200.00 - 37.50.
    expect($second->json('data'))->toMatchArray(['erq_minor' => 3750, 'btb_minor' => 20000, 'net_minor' => 26250, 'own_amount_minor' => 5600000, 'own_short_minor' => 336000]);
    expect($second->json('meta.set.status'))->toBe('realised');
    // Both invoices received in full (71,120 + 5,635,560); 5,936,000 at 112 is a gain of 229,320 over the shipment rate.
    expect(array_column($second->json('data.receipts'), 'amount_minor'))->toBe([71120, 5635560]);
    expect($second->json('data.own_fx_minor'))->toBe(229320);
    expect(DB::table('acc_documents')->whereIn('id', DB::table('fac_shipments')->whereIn('id', [$this->first, $this->second])->pluck('invoice_id'))->pluck('status')->unique()->all())->toBe(['paid']);
    $lines = DB::table('acc_journal_lines')->where('journal_id', $second->json('data.journal_id'))->get();
    expect((int) $lines->sum('debit_minor'))->toBe((int) $lines->sum('credit_minor'))->and((int) $lines->sum('debit_minor'))->toBe(336000 + 420000);
    expect(($this->as)($this->commercial)->getJson(($this->fac)("btb-lcs/{$btb['id']}"))->json('data.status'))->toBe('paid');

    // The L/C at a glance, and nothing left due.
    $position = ($this->as)($this->commercial)->getJson(($this->fac)("lcs/{$this->lcData['id']}/position"))->assertOk()->json('data');
    expect($position)->toMatchArray(['shipped_minor' => 153000, 'presented_minor' => 153000, 'accepted_minor' => 153000, 'realised_minor' => 150000, 'short_minor' => 3000,
        'erq_minor' => 11250, 'outstanding_minor' => 0]);
    expect($position['btb'])->toMatchArray(['used_minor' => 20000, 'paid_minor' => 20000, 'used_bp' => 1000]);
    ($this->as)($this->commercial)->getJson(($this->fac)('export-dues'))->assertOk()->assertJsonCount(0, 'data');
    expect(AuditLog::query()->where('action', 'factory_erp.export_realised')->count())->toBe(2);

    // A mistake: only a manager takes it back; the receipts voided, the BTB accepted again, the set accepted again.
    $reverse = fn (?string $token = null) => ($this->as)($token ?? $this->manager)->postJson(($this->fac)("realisations/{$second->json('data.id')}/reverse"),
        ['reason' => 'Entered against the wrong set', 'op_id' => 'op-reverse-two']);
    $reverse($this->commercial)->assertForbidden();
    $reversal = $reverse()->assertCreated()->json('data');
    expect($reversal)->toMatchArray(['reverses_id' => $second->json('data.id'), 'amount_minor' => -50000, 'short_minor' => -3000, 'own_fx_minor' => -229320]);
    expect(DB::table('acc_settlements')->whereIn('id', array_column($second->json('data.receipts'), 'receipt_id'))->pluck('status')->unique()->all())->toBe(['void']);
    expect(($this->as)($this->commercial)->getJson(($this->fac)("btb-lcs/{$btb['id']}"))->json('data.status'))->toBe('accepted');
    expect(($this->as)($this->commercial)->getJson(($this->fac)("export-docs/{$this->set['id']}"))->json('data.status'))->toBe('accepted');
    $reversedLines = DB::table('acc_journal_lines')->where('journal_id', $reversal['journal_id'])->get();
    expect((int) $reversedLines->sum('debit_minor'))->toBe((int) $reversedLines->sum('credit_minor'));
    // Once only; the list marks the original as reversed; 530.00 due again.
    ($this->as)($this->manager)->postJson(($this->fac)("realisations/{$second->json('data.id')}/reverse"), ['reason' => 'Again', 'op_id' => 'op-reverse-again'])->assertStatus(409);
    $list = ($this->as)($this->commercial)->getJson(($this->fac)("realisations?export_doc_id={$this->set['id']}"))->assertOk()->json('data');
    expect(collect($list)->firstWhere('id', $second->json('data.id'))['reversed'])->toBeTrue();
    ($this->as)($this->commercial)->getJson(($this->fac)('export-dues'))->assertOk()->assertJsonPath('data.0.outstanding_minor', 53000);
    expect(AuditLog::query()->where('action', 'factory_erp.export_realisation_reversed')->exists())->toBeTrue();
});

it('claims the cash incentive on realised sets by the company\'s percent', function () {
    ($this->postInvoices)();
    $file = fn (array $data = []) => ($this->as)($this->commercial)->postJson(($this->fac)('incentives'), ['export_doc_ids' => [$this->set['id']], 'filed_on' => '2026-11-02', ...$data]);
    // No percent set: the company does not claim.
    $file()->assertUnprocessable()->assertJsonPath('code', 'incentive_off');
    trustedOrgRule($this->w->c1, 'factory_erp.cash_incentive_percent', '4');
    // Not realised yet.
    $file()->assertUnprocessable()->assertJsonPath('code', 'export_doc_not_claimable');
    $real = ($this->realise)(['amount_minor' => 153000])->assertCreated()->json('data');
    expect(($this->as)($this->commercial)->getJson(($this->fac)('incentives'))->json('meta.claimable.0'))->toMatchArray(['id' => $this->set['id'], 'base_minor' => 17136000]);
    $file(['claimed_minor' => 1])->assertUnprocessable();
    // 4 % of 1,530.00 at 112 (171,360.00).
    $claim = $file()->assertCreated()->json('data');
    expect($claim)->toMatchArray(['number' => 'CI-2026-00001', 'currency' => 'BDT', 'base_minor' => 17136000, 'percent_bp' => 400, 'claimed_minor' => 685440, 'status' => 'filed']);
    $file()->assertUnprocessable()->assertJsonPath('code', 'export_doc_not_claimable');
    // On a claim: the money is not taken back.
    ($this->as)($this->manager)->postJson(($this->fac)("realisations/{$real['id']}/reverse"), ['reason' => 'Mistake', 'op_id' => 'op-reverse-claimed'])
        ->assertStatus(409)->assertJsonPath('code', 'realisation_claimed');

    $step = fn (string $step, array $data) => ($this->as)($this->commercial)->postJson(($this->fac)("incentives/{$claim['id']}/{$step}"), $data);
    $step('receive', ['received_on' => '2026-11-01', 'received_minor' => 685440, 'base_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('received_on');
    $step('receive', ['received_on' => '2026-11-02', 'received_minor' => 680000, 'bank_ref' => 'BB/CI/9', 'base_version' => 1])->assertOk()
        ->assertJsonPath('data.status', 'received')->assertJsonPath('data.received_minor', 680000);
    $step('reject', ['reason' => 'Too late', 'base_version' => 2])->assertStatus(409);
    expect(AuditLog::query()->whereIn('action', ['factory_erp.incentive_filed', 'factory_erp.incentive_received'])->count())->toBe(2);
    ($this->as)($this->commercial)->getJson(($this->fac)('incentives?status=received'))->assertOk()->assertJsonCount(1, 'data');
});

it('keeps realisations and claims to their permission, the module being on, and their company and partner', function () {
    ($this->postInvoices)();
    $merchandiser = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.merchandise'], 'Merchandiser')), $this->w->c1);
    ($this->realise)([], $merchandiser)->assertForbidden();
    ($this->as)($merchandiser)->getJson(($this->fac)("lcs/{$this->lcData['id']}/position"))->assertOk();
    $real = ($this->realise)()->assertCreated()->json('data');

    foreach ([$this->w->c2, $this->w->c4] as $unit) {
        $unit->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach (['inventory', 'accounting', 'crm', 'factory_erp'] as $module) {
        toggles()->enable($this->w->g3, $module, 'Test setup');
    }
    foreach ([$this->w->c2, $this->w->c4] as $unit) {
        $token = orgToken(staffWithRoles($unit, makeRole($unit, ['factory_erp.view', 'factory_erp.commercial', 'factory_erp.manage'], 'Elsewhere')), $unit);
        ($this->as)($token)->postJson(($this->fac)("export-docs/{$this->set['id']}/realisations", $unit), ['received_on' => '2026-11-02', 'amount_minor' => 100, 'exchange_rate' => '112', 'op_id' => 'op-elsewhere-1'])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("realisations/{$real['id']}/reverse", $unit), ['reason' => 'Not mine', 'op_id' => 'op-elsewhere-2'])->assertNotFound();
        ($this->as)($token)->getJson(($this->fac)("lcs/{$this->lcData['id']}/position", $unit))->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('incentives', $unit), ['export_doc_ids' => [$this->set['id']], 'filed_on' => '2026-11-02'])->assertUnprocessable();
        expect(($this->as)($token)->getJson(($this->fac)('realisations', $unit))->assertOk()->json('data'))->toBe([]);
    }

    toggles()->disable($this->w->c1, 'factory_erp', 'Test');
    ($this->as)($this->commercial)->getJson(($this->fac)('realisations'))->assertForbidden();
    ($this->realise)()->assertForbidden();
});
