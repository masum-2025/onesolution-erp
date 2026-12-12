<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\Inventory\Services\Stock;
use Modules\Procurement\Events\GoodsReceived;
use Modules\Procurement\Events\PurchaseOrderApproved;
use Modules\Procurement\Events\RequisitionApproved;
use Modules\Procurement\Services\PurchaseRequests;

/*
 * MF-1a: requisition -> request for quotation -> purchase order -> goods
 * received in parts (Inventory receipts) -> supplier bill (Accounting);
 * the rules (approval limits, quotes needed, over-receipt, approved
 * suppliers) with a branch override; separation of duties; the public
 * PurchaseRequests service; permissions, module off, and isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-19 04:00:00', 'UTC'));
    $this->w = hrmWorld($this);
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        toggles()->enable($group, 'accounting', 'Test setup');
        toggles()->enable($group, 'inventory', 'Test setup');
        toggles()->enable($group, 'procurement', 'Test setup');
    }
    $c1 = $this->w->c1;
    $this->keeper = orgToken(staffWithRoles($c1, makeRole($c1, ['inventory.view', 'inventory.manage'], 'Store keeper')), $c1);
    $books = orgToken(staffWithRoles($c1, makeRole($c1, ['accounting.view', 'accounting.manage'], 'Books')), $c1);
    setUpBooks($this, $books, $c1)->assertCreated();
    $this->requesterUser = staffWithRoles($c1, makeRole($c1, ['procurement.view', 'procurement.request'], 'Requester'));
    $this->requester = orgToken($this->requesterUser, $c1);
    $this->head = orgToken(staffWithRoles($c1, makeRole($c1, ['procurement.view', 'procurement.request', 'procurement.approve'], 'Head')), $c1);
    $this->buyer = orgToken(staffWithRoles($c1, makeRole($c1, ['procurement.view', 'procurement.manage', 'accounting.view', 'accounting.buy'], 'Buyer')), $c1);
    $this->store = orgToken(staffWithRoles($c1, makeRole($c1, ['procurement.view', 'procurement.receive'], 'Store')), $c1);

    $inv = fn (string $path, array $data) => $this->asToken($this->keeper)->postJson("/api/organizations/{$c1->id}/inventory/{$path}", $data)->assertCreated()->json('data');
    $pcs = $inv('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $kg = $inv('units', ['code' => 'KG', 'name' => ['en' => 'Kilogram'], 'decimals' => 3]);
    $this->main = $inv('warehouses', ['code' => 'MAIN', 'name' => ['en' => 'Main store'], 'unit_id' => $c1->id]);
    $this->shop = $inv('warehouses', ['code' => 'SHOP', 'name' => ['en' => 'Branch store'], 'unit_id' => $this->w->b1->id]);
    $this->soap = $inv('items', ['sku' => 'SOAP', 'name' => ['en' => 'Soap'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $this->rice = $inv('items', ['sku' => 'RICE', 'name' => ['en' => 'Rice'], 'unit_id' => $kg['id'], 'kind' => 'stock']);
    $vendor = fn (string $name) => $this->asToken($this->buyer)->postJson("/api/organizations/{$c1->id}/accounting/parties", ['name' => $name, 'is_vendor' => true])->assertCreated()->json('data.id');
    $this->square = $vendor('Square Toiletries');
    $this->acme = $vendor('Acme Traders');

    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/procurement/{$path}";
    $this->post = fn (string $token, string $path, array $data = []) => $this->asToken($token)->postJson(($this->api)($path), $data);
    $this->step = fn (string $token, string $kind, array $record, string $step, array $data = []) => ($this->post)($token, "{$kind}/{$record['id']}/{$step}", ['base_version' => $record['version'], ...$data]);
    $this->order = fn (array $lines, array $extra = []) => ($this->post)($this->buyer, 'orders', [
        'party_id' => $this->square, 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-19', 'lines' => $lines, ...$extra,
    ])->assertCreated()->json('data');
    $this->onHand = fn (array $item, ?array $warehouse = null) => app(Stock::class)->onHand($this->w->c1, ($warehouse ?? $this->main)['id'], [$item['id']])[$item['id']] ?? 0;
});

it('runs a requisition through quotes, an order, two deliveries and the supplier bill', function () {
    Event::fake([RequisitionApproved::class, PurchaseOrderApproved::class, GoodsReceived::class]);

    // Asked for; the same op id again returns the same requisition.
    $ask = ['needed_by' => '2026-11-30', 'purpose' => 'Monthly stock', 'op_id' => 'phone-1', 'lines' => [
        ['item_id' => $this->soap['id'], 'quantity_milli' => 100000, 'est_unit_cost_minor' => 1000],
        ['item_id' => $this->rice['id'], 'quantity_milli' => 50000],
    ]];
    $requisition = ($this->post)($this->requester, 'requisitions', $ask)->assertCreated()->json('data');
    expect($requisition)->toMatchArray(['number' => 'PR-2026-00001', 'status' => 'draft'])->and($requisition['can']['submit'])->toBeTrue();
    expect(($this->post)($this->requester, 'requisitions', $ask)->json('data.id'))->toBe($requisition['id']);

    $requisition = ($this->step)($this->requester, 'requisitions', $requisition, 'submit')->assertOk()->json('data');
    expect($requisition['status'])->toBe('submitted');
    ($this->step)($this->requester, 'requisitions', $requisition, 'approve')->assertForbidden();
    $requisition = ($this->step)($this->head, 'requisitions', $requisition, 'approve')->assertOk()->json('data');
    expect($requisition['status'])->toBe('approved');
    Event::assertDispatched(RequisitionApproved::class, fn ($event) => $event->requisitionId === $requisition['id']);

    // Quotes from two suppliers, compared; the cheaper one awarded.
    $rfq = ($this->post)($this->buyer, 'rfqs', ['requisition_id' => $requisition['id'], 'due_date' => '2026-11-22'])->assertCreated()->json('data');
    expect($rfq['lines'])->toHaveCount(2)->and($rfq['number'])->toBe('RFQ-2026-00001');
    [$soapLine, $riceLine] = [$rfq['lines'][0]['id'], $rfq['lines'][1]['id']];
    $rfq = ($this->post)($this->buyer, "rfqs/{$rfq['id']}/quotes", ['base_version' => $rfq['version'], 'party_id' => $this->acme, 'lead_days' => 3,
        'prices' => [$soapLine => 1100, $riceLine => 7000]])->assertOk()->json('data');
    $rfq = ($this->post)($this->buyer, "rfqs/{$rfq['id']}/quotes", ['base_version' => $rfq['version'], 'party_id' => $this->square, 'lead_days' => 5,
        'prices' => [$soapLine => 1000, $riceLine => 7200]])->assertOk()->json('data');
    $compare = $this->asToken($this->requester)->getJson(($this->api)("rfqs/{$rfq['id']}/compare"))->assertOk()->json('data');
    $squareQuote = collect($compare['quotes'])->firstWhere('party_id', $this->square);
    expect($squareQuote['total_minor'])->toBe(100000 + 360000)
        ->and($compare['lowest_quote_id'])->toBe($squareQuote['id'])
        ->and($compare['lines'][0]['lowest_quote_id'])->toBe($squareQuote['id'])
        ->and($compare['lines'][1]['lowest_quote_id'])->not->toBe($squareQuote['id']);

    $awarded = ($this->step)($this->buyer, 'rfqs', $rfq, 'award', ['quote_id' => $squareQuote['id'], 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-19'])
        ->assertOk()->json('data');
    expect($awarded['status'])->toBe('awarded');
    $order = $this->asToken($this->buyer)->getJson(($this->api)("orders/{$awarded['order_id']}"))->assertOk()->json('data');
    expect($order)->toMatchArray(['number' => 'PO-2026-00001', 'status' => 'draft', 'party_id' => $this->square, 'supplier' => 'Square Toiletries',
        'total_minor' => 460000, 'expected_date' => '2026-11-24', 'currency_code' => 'BDT']);

    // No approval limit: approved when submitted; the requisition is fully ordered.
    $order = ($this->step)($this->buyer, 'orders', $order, 'submit')->assertOk()->json('data');
    expect($order['status'])->toBe('approved');
    Event::assertDispatched(PurchaseOrderApproved::class);
    expect($this->asToken($this->requester)->getJson(($this->api)("requisitions/{$requisition['id']}"))->json('data.status'))->toBe('ordered');
    $order = ($this->step)($this->buyer, 'orders', $order, 'send')->assertOk()->json('data');

    // First delivery: part of the soap (5 rejected) and all the rice; sent twice, received once.
    $delivery = ['base_version' => $order['version'], 'op_id' => 'grn-phone-1', 'received_on' => '2026-11-20', 'delivery_note' => 'DN-55', 'lines' => [
        ['order_line_id' => $order['lines'][0]['id'], 'quantity_milli' => 60000, 'rejected_milli' => 5000],
        ['order_line_id' => $order['lines'][1]['id'], 'quantity_milli' => 50000],
    ]];
    ($this->post)($this->buyer, "orders/{$order['id']}/receive", $delivery)->assertForbidden();
    $first = ($this->post)($this->store, "orders/{$order['id']}/receive", $delivery)->assertCreated()->json('data');
    expect($first['status'])->toBe('partly_received')->and($first['receipts'][0])->toMatchArray(['grn_number' => 'GRN-2026-00001', 'value_minor' => 60000 + 360000]);
    $again = ($this->post)($this->store, "orders/{$order['id']}/receive", $delivery)->assertCreated()->json('data');
    expect($again['receipt_id'])->toBe($first['receipt_id'])->and(($this->onHand)($this->soap))->toBe(60000)->and(($this->onHand)($this->rice))->toBe(50000);
    Event::assertDispatchedTimes(GoodsReceived::class, 1);

    $second = ($this->post)($this->store, "orders/{$order['id']}/receive", ['base_version' => $first['version'], 'op_id' => 'grn-phone-2', 'received_on' => '2026-11-23',
        'lines' => [['order_line_id' => $order['lines'][0]['id'], 'quantity_milli' => 40000]]])->assertCreated()->json('data');
    expect($second['status'])->toBe('received')->and($second['receipts'])->toHaveCount(2)->and(($this->onHand)($this->soap))->toBe(100000);

    // The supplier's bill for the first delivery: once, by a buyer who buys in Accounting.
    expect(collect($second['receipts'])->firstWhere('id', $first['receipt_id'])['can']['bill'])->toBeFalse();
    $asBuyer = $this->asToken($this->buyer)->getJson(($this->api)("orders/{$order['id']}"))->assertOk()->json('data');
    $receipt = collect($asBuyer['receipts'])->firstWhere('id', $first['receipt_id']);
    expect($receipt['can']['bill'])->toBeTrue();
    ($this->post)($this->store, "receipts/{$receipt['id']}/bill", ['base_version' => $receipt['version']])->assertForbidden();
    $billed = ($this->post)($this->buyer, "receipts/{$receipt['id']}/bill", ['base_version' => $receipt['version']])->assertOk()->json('data');
    expect($billed['bill_id'])->not->toBeNull();
    ($this->post)($this->buyer, "receipts/{$receipt['id']}/bill", ['base_version' => $billed['version']])->assertConflict()->assertJsonPath('code', 'not_billable');
    $bill = $this->asToken($this->buyer)->getJson("/api/organizations/{$this->w->c1->id}/accounting/documents/{$billed['bill_id']}")->assertOk()->json('data');
    expect($bill)->toMatchArray(['type' => 'bill', 'status' => 'draft', 'total_minor' => 420000, 'party_id' => $this->square]);

    // The supplier's record and nothing left waiting.
    $square = collect($this->asToken($this->requester)->getJson(($this->api)('suppliers'))->assertOk()->json('data'))->firstWhere('id', $this->square);
    expect($square)->toMatchArray(['orders' => 1, 'on_time_percent' => 100, 'rejected_percent' => intdiv(5000 * 100, 155000)]);
    expect($this->asToken($this->requester)->getJson(($this->api)('pending'))->assertOk()->json('data'))->toMatchArray(['to_order' => [], 'to_receive' => [], 'late' => []]);
    expect(AuditLog::query()->where('action', 'like', 'procurement.%')->pluck('action')->countBy()->all())->toMatchArray([
        'procurement.requisition_approved' => 1, 'procurement.quote_saved' => 2, 'procurement.rfq_awarded' => 1, 'procurement.order_approved' => 1,
        'procurement.goods_received' => 2, 'procurement.receipt_billed' => 1,
    ]);
});

it('refuses bad input with messages per field', function () {
    ($this->post)($this->requester, 'requisitions', ['lines' => [['item_id' => str_repeat('A', 26), 'quantity_milli' => 1000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.item_id');
    ($this->post)($this->requester, 'requisitions', ['lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 1500]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity_milli');
    ($this->post)($this->requester, 'requisitions', ['organization_id' => $this->w->c2->id, 'lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 1000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    ($this->post)($this->buyer, 'rfqs', [])->assertUnprocessable()->assertJsonValidationErrors('lines');

    $rfq = ($this->post)($this->buyer, 'rfqs', ['lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 1000], ['item_id' => $this->rice['id'], 'quantity_milli' => 1000]]])
        ->assertCreated()->json('data');
    ($this->post)($this->buyer, "rfqs/{$rfq['id']}/quotes", ['base_version' => $rfq['version'], 'party_id' => $this->acme, 'prices' => [$rfq['lines'][0]['id'] => 100]])
        ->assertUnprocessable()->assertJsonValidationErrors("prices.{$rfq['lines'][1]['id']}");

    $order = ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 10000, 'unit_price_minor' => 1000]]);
    ($this->step)($this->buyer, 'orders', $order, 'reject', ['reason' => 'Not needed'])->assertForbidden();
    $order = ($this->step)($this->buyer, 'orders', $order, 'submit')->assertOk()->json('data');
    ($this->post)($this->store, "orders/{$order['id']}/receive", ['base_version' => $order['version'], 'op_id' => 'x1', 'received_on' => '2026-11-19',
        'lines' => [['order_line_id' => $order['lines'][0]['id'], 'quantity_milli' => 0]]])->assertUnprocessable()->assertJsonPath('code', 'nothing_received');
    ($this->post)($this->store, "orders/{$order['id']}/receive", ['base_version' => $order['version'], 'op_id' => 'x2', 'received_on' => '2026-11-19',
        'lines' => [['order_line_id' => str_repeat('B', 26), 'quantity_milli' => 1000]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.order_line_id');
    ($this->post)($this->store, "orders/{$order['id']}/receive", ['base_version' => $order['version'] - 1, 'op_id' => 'x3', 'received_on' => '2026-11-19',
        'lines' => [['order_line_id' => $order['lines'][0]['id'], 'quantity_milli' => 1000]]])->assertConflict()->assertJsonPath('code', 'version_conflict');
});

it('holds an order above the limit for someone other than the buyer, and nobody approves their own requisition', function () {
    trustedOrgRule($this->w->c1, 'procurement.po_approval_above', ['amount' => 100000, 'currency' => 'BDT']);
    $small = ($this->step)($this->buyer, 'orders', ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 100000, 'unit_price_minor' => 1000]]), 'submit')
        ->assertOk()->json('data');
    expect($small['status'])->toBe('approved');

    $big = ($this->step)($this->buyer, 'orders', ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 101000, 'unit_price_minor' => 1000]]), 'submit')
        ->assertOk()->json('data');
    expect($big['status'])->toBe('submitted')->and($big['can']['approve'])->toBeFalse();
    ($this->step)($this->buyer, 'orders', $big, 'approve')->assertForbidden();
    ($this->step)($this->head, 'orders', $big, 'reject')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $back = ($this->step)($this->head, 'orders', $big, 'reject', ['reason' => 'Too many at once'])->assertOk()->json('data');
    expect($back)->toMatchArray(['status' => 'draft', 'reject_reason' => 'Too many at once']);
    $big = ($this->step)($this->buyer, 'orders', $back, 'submit')->assertOk()->json('data');
    expect(($this->step)($this->head, 'orders', $big, 'approve')->assertOk()->json('data.status'))->toBe('approved');

    // The head asks for something: someone else must approve it.
    $own = ($this->post)($this->head, 'requisitions', ['lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 1000]]])->assertCreated()->json('data');
    $own = ($this->step)($this->head, 'requisitions', $own, 'submit')->assertOk()->json('data');
    expect($own['can']['approve'])->toBeFalse();
    ($this->step)($this->head, 'requisitions', $own, 'approve')->assertForbidden()->assertJsonPath('code', 'own_record');

    // A requester changes only their own requisition.
    $other = ($this->post)($this->requester, 'requisitions', ['lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 1000]]])->assertCreated()->json('data');
    $this->asToken($this->head)->patchJson(($this->api)("requisitions/{$other['id']}"), ['base_version' => $other['version'], 'purpose' => 'Mine now'])
        ->assertForbidden()->assertJsonPath('code', 'own_record');
});

it('needs enough quotes for a big order and only approved suppliers where the rules say so', function () {
    trustedOrgRule($this->w->c1, 'procurement.min_quotes', 2);
    trustedOrgRule($this->w->c1, 'procurement.min_quotes_above', ['amount' => 50000, 'currency' => 'BDT']);
    ($this->step)($this->buyer, 'orders', ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 50000, 'unit_price_minor' => 1000]]), 'submit')->assertOk();
    ($this->step)($this->buyer, 'orders', ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 60000, 'unit_price_minor' => 1000]]), 'submit')
        ->assertUnprocessable()->assertJsonPath('code', 'quotes_needed');

    $rfq = ($this->post)($this->buyer, 'rfqs', ['lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 60000]]])->assertCreated()->json('data');
    $quote = fn (array $rfq, string $party, int $price) => ($this->post)($this->buyer, "rfqs/{$rfq['id']}/quotes", ['base_version' => $rfq['version'], 'party_id' => $party,
        'prices' => [$rfq['lines'][0]['id'] => $price]])->assertOk()->json('data');
    $rfq = $quote($rfq, $this->square, 1000);
    $award = fn (array $rfq) => ($this->step)($this->buyer, 'rfqs', $rfq, 'award', ['quote_id' => $rfq['quotes'][0]['id'], 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-19']);
    $one = $this->asToken($this->buyer)->getJson(($this->api)('orders/'.$award($rfq)->assertOk()->json('data.order_id')))->json('data');
    ($this->step)($this->buyer, 'orders', $one, 'submit')->assertUnprocessable()->assertJsonPath('have', '1');

    $rfq = ($this->post)($this->buyer, 'rfqs', ['lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 60000]]])->assertCreated()->json('data');
    $rfq = $quote($quote($rfq, $this->acme, 1200), $this->square, 1000);

    // Only approved suppliers: an approver puts Square on the list, a buyer cannot.
    trustedOrgRule($this->w->c1, 'procurement.approved_suppliers_only', true);
    $two = $this->asToken($this->buyer)->getJson(($this->api)('orders/'.$award($rfq)->assertOk()->json('data.order_id')))->json('data');
    ($this->step)($this->buyer, 'orders', $two, 'submit')->assertUnprocessable()->assertJsonPath('code', 'supplier_not_approved');
    $this->asToken($this->buyer)->patchJson(($this->api)("suppliers/{$this->square}"), ['approved' => true])->assertForbidden();
    $this->asToken($this->buyer)->patchJson(($this->api)("suppliers/{$this->square}"), ['categories' => ['Toiletries']])->assertOk()->assertJsonPath('data.approved', false);
    $this->asToken($this->head)->patchJson(($this->api)("suppliers/{$this->square}"), ['approved' => true])->assertOk()->assertJsonPath('data.approved', true);
    expect(($this->step)($this->buyer, 'orders', $two, 'submit')->assertOk()->json('data.status'))->toBe('approved');
    expect(AuditLog::query()->where('action', 'procurement.supplier_profile_saved')->count())->toBe(2);
});

it('receives no more than ordered plus the rule, which a branch may raise', function () {
    trustedOrgRule($this->w->b1, 'procurement.over_receipt_percent', 10);
    expect(ruleFor('procurement.over_receipt_percent', $this->w->c1))->toBe(0);
    $receive = fn (array $order, int $quantity, string $op) => ($this->post)($this->store, "orders/{$order['id']}/receive", ['base_version' => $order['version'], 'op_id' => $op,
        'received_on' => '2026-11-20', 'lines' => [['order_line_id' => $order['lines'][0]['id'], 'quantity_milli' => $quantity]]]);

    $main = ($this->step)($this->buyer, 'orders', ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 100000, 'unit_price_minor' => 1000]]), 'submit')->json('data');
    $receive($main, 101000, 'm1')->assertUnprocessable()->assertJsonPath('code', 'over_receipt')->assertJsonPath('most', '100');

    $shop = ($this->step)($this->buyer, 'orders', ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 100000, 'unit_price_minor' => 1000]],
        ['warehouse_id' => $this->shop['id']]), 'submit')->json('data');
    expect($shop['unit_id'])->toBe($this->w->b1->id);
    $receive($shop, 111000, 's1')->assertUnprocessable()->assertJsonPath('code', 'over_receipt');
    expect($receive($shop, 110000, 's2')->assertCreated()->json('data.status'))->toBe('received')
        ->and(($this->onHand)($this->soap, $this->shop))->toBe(110000);
});

it('raises a requisition for another module once, approved at once where no approval is needed', function () {
    Event::fake([RequisitionApproved::class]);
    trustedOrgRule($this->w->c1, 'procurement.requisition_approval', false);
    $source = ['module' => 'merchandising', 'type' => 'order', 'id' => (string) str()->ulid()];
    $requests = app(PurchaseRequests::class);
    $id = $requests->raise($this->w->c1, $source, [['item_id' => $this->rice['id'], 'quantity_milli' => 250000]], $this->requesterUser, neededBy: '2026-12-01');
    expect($requests->raise($this->w->c1, $source, [['item_id' => $this->rice['id'], 'quantity_milli' => 1000]], $this->requesterUser))->toBe($id)
        ->and($requests->status($this->w->c1, $id))->toMatchArray(['status' => 'approved', 'lines' => [['item_id' => $this->rice['id'], 'quantity_milli' => 250000, 'ordered_milli' => 0]]]);
    Event::assertDispatched(RequisitionApproved::class, fn ($event) => $event->requisitionId === $id && $event->sourceModule === 'merchandising' && $event->sourceId === $source['id']);

    $pending = $this->asToken($this->buyer)->getJson(($this->api)('pending'))->assertOk()->json('data.to_order');
    expect($pending)->toHaveCount(1)->and($pending[0])->toMatchArray(['requisition_id' => $id, 'open_milli' => 250000]);
});

it('keeps procurement to its permissions, the module being on, and the company and partner it belongs to', function () {
    $shopOrder = ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 1000, 'unit_price_minor' => 100]], ['warehouse_id' => $this->shop['id']]);
    $mainOrder = ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 1000, 'unit_price_minor' => 100]]);

    // No procurement permission: refused; a requester cannot buy.
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view'], 'Not buying')), $this->w->c1);
    $this->asToken($hr)->getJson(($this->api)('orders'))->assertForbidden();
    ($this->post)($this->requester, 'orders', ['party_id' => $this->square, 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-19',
        'lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 1000, 'unit_price_minor' => 100]]])->assertForbidden();

    // A branch reader sees the branch's order, not the head office's.
    $branch = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['procurement.view'], 'Branch viewer')), $this->w->b1);
    expect(collect($this->asToken($branch)->getJson(($this->api)('orders', $this->w->b1))->assertOk()->json('data'))->pluck('id')->all())->toBe([$shopOrder['id']]);
    $this->asToken($branch)->getJson(($this->api)("orders/{$mainOrder['id']}", $this->w->b1))->assertNotFound();

    // Another company of the same partner, and another partner's client: not found.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['procurement.view', 'procurement.manage'], 'Elsewhere')), $this->w->c2);
    $this->asToken($c2)->getJson("/api/organizations/{$this->w->c1->id}/procurement/orders/{$mainOrder['id']}")->assertNotFound();
    $this->asToken($c2)->getJson(($this->api)("orders/{$mainOrder['id']}", $this->w->c2))->assertNotFound();
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['procurement.view'], 'Other partner')), $this->w->c4);
    $this->asToken($c4)->getJson("/api/organizations/{$this->w->c1->id}/procurement/orders")->assertNotFound();
    expect($this->asToken($c4)->getJson(($this->api)('orders', $this->w->c4))->assertOk()->json('data'))->toBe([]);

    // Module off at the group: refused, data kept.
    toggles()->disable($this->w->g1, 'procurement', 'Test', confirm: true);
    $this->asToken($this->buyer)->getJson(($this->api)('orders'))->assertForbidden();
    toggles()->enable($this->w->g1, 'procurement', 'Test');
    expect($this->asToken($this->buyer)->getJson(($this->api)('orders'))->assertOk()->json('data'))->toHaveCount(2);
});

it('gives the forms what to choose from, only of the unit and company asked about', function () {
    $lookups = $this->asToken($this->requester)->getJson(($this->api)('lookups'))->assertOk()->json('data');
    expect(collect($lookups['items'])->pluck('sku')->sort()->values()->all())->toBe(['RICE', 'SOAP'])
        ->and(collect($lookups['warehouses'])->pluck('code')->sort()->values()->all())->toBe(['MAIN', 'SHOP'])
        ->and(collect($lookups['vendors'])->pluck('name')->sort()->values()->all())->toBe(['Acme Traders', 'Square Toiletries'])
        ->and($lookups['currency'])->toBe('BDT');

    $branch = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['procurement.view'], 'Branch viewer')), $this->w->b1);
    expect(collect($this->asToken($branch)->getJson(($this->api)('lookups', $this->w->b1))->assertOk()->json('data.warehouses'))->pluck('code')->all())->toBe(['SHOP']);
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view'], 'Not buying')), $this->w->c1);
    $this->asToken($hr)->getJson(($this->api)('lookups'))->assertForbidden();
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['procurement.view'], 'Other partner')), $this->w->c4);
    $this->asToken($c4)->getJson(($this->api)('lookups'))->assertNotFound();
    expect($this->asToken($c4)->getJson(($this->api)('lookups', $this->w->c4))->assertOk()->json('data.vendors'))->toBe([]);
});

it('counts late orders on the dashboard and puts them and waiting approvals in the bell', function () {
    trustedOrgRule($this->w->c1, 'procurement.po_approval_above', ['amount' => 1000, 'currency' => 'BDT']);
    $late = ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 1000, 'unit_price_minor' => 500]], ['expected_date' => '2026-11-20']);
    ($this->step)($this->buyer, 'orders', $late, 'submit')->assertOk()->assertJsonPath('data.status', 'approved');
    $waiting = ($this->order)([['item_id' => $this->soap['id'], 'quantity_milli' => 10000, 'unit_price_minor' => 500]]);
    ($this->step)($this->buyer, 'orders', $waiting, 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');

    $widget = fn (string $token) => $this->asToken($token)->getJson('/api/modules/procurement/dashboard/late')->json('data.value');
    $bell = fn (string $token) => collect($this->asToken($token)->getJson('/api/attention')->assertOk()->json('data'))->pluck('count', 'key')->all();
    expect($widget($this->buyer))->toBe(0)->and($bell($this->buyer))->not->toHaveKey('procurement.late');

    $this->travelTo(CarbonImmutable::parse('2026-11-22 04:00:00', 'UTC'));
    $this->buyer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['procurement.view', 'procurement.manage'], 'Buyer again')), $this->w->c1);
    $this->head = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['procurement.view', 'procurement.approve'], 'Head again')), $this->w->c1);
    expect($widget($this->buyer))->toBe(1)
        ->and($bell($this->buyer))->toMatchArray(['procurement.late' => 1])->not->toHaveKey('procurement.orders_waiting')
        ->and($bell($this->head))->toMatchArray(['procurement.late' => 1, 'procurement.orders_waiting' => 1]);

    // Module off: nothing in the bell.
    toggles()->disable($this->w->g1, 'procurement', 'Test', confirm: true);
    expect($bell($this->head))->not->toHaveKey('procurement.late');
});

it('marks an order for a project; from approval on it is the project\'s actual cost (PJ-7)', function () {
    $c1 = $this->w->c1;
    setPlan($this->w->g1, 'business');
    foreach (['crm', 'projects'] as $module) {
        toggles()->enable($this->w->g1, $module, 'Test setup');
    }
    $biller = orgToken(staffWithRoles($c1, makeRole($c1, ['projects.view', 'projects.manage', 'projects.bill'], 'Project biller')), $c1);
    $projects = "/api/organizations/{$c1->id}/projects";
    $project = $this->asToken($biller)->postJson($projects, ['name' => 'Factory audit', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-01'])->assertCreated()->json('data');
    $line = [['item_id' => $this->soap['id'], 'quantity_milli' => 10000, 'unit_price_minor' => 1000]];

    // The buyer sees no project: none offered, and one sent is refused.
    expect(($this->asToken($this->buyer)->getJson(($this->api)('lookups'))->assertOk()->json('data.projects')))->toBe([]);
    ($this->post)($this->buyer, 'orders', ['party_id' => $this->square, 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-19', 'lines' => $line, 'project_id' => $project['id']])
        ->assertUnprocessable()->assertJsonValidationErrors('project_id');

    $buyerUser = staffWithRoles($c1, makeRole($c1, ['procurement.view', 'procurement.manage', 'projects.view'], 'Project buyer'));
    $buyer = orgToken($buyerUser, $c1);
    expect(array_column($this->asToken($buyer)->getJson(($this->api)('lookups'))->json('data.projects'), 'id'))->toBe([$project['id']]);
    $order = $this->asToken($buyer)->postJson(($this->api)('orders'), ['party_id' => $this->square, 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-19', 'lines' => $line, 'project_id' => $project['id']])
        ->assertCreated()->assertJsonPath('data.project_id', $project['id'])->assertJsonPath('data.project.name', 'Factory audit')->json('data');

    // A draft is not cost yet; approved it is (materials, in the order's currency).
    $budget = "{$projects}/{$project['id']}/budget";
    $this->asToken($biller)->getJson($budget)->assertOk()->assertJsonPath('meta.summary.total.spent_minor', 0);
    ($this->step)($buyer, 'orders', $order, 'submit')->assertOk()->assertJsonPath('data.status', 'approved');
    $summary = $this->asToken($biller)->getJson($budget)->assertOk()->json('meta.summary');
    expect($summary['total']['spent_minor'])->toBe($order['total_minor'])
        ->and($summary['costs'][0])->toMatchArray(['module' => 'procurement', 'category' => 'materials', 'reference' => $order['number']]);

    // Taken off a draft: the project may be emptied.
    $draft = $this->asToken($buyer)->postJson(($this->api)('orders'), ['party_id' => $this->square, 'warehouse_id' => $this->main['id'], 'order_date' => '2026-11-19', 'lines' => $line, 'project_id' => $project['id']])->assertCreated()->json('data');
    $this->asToken($buyer)->patchJson(($this->api)("orders/{$draft['id']}"), ['base_version' => $draft['version'], 'project_id' => null])->assertOk()->assertJsonPath('data.project_id', null);

    // With Procurement off, its cost is skipped (nothing deleted).
    toggles()->disable($this->w->g1, 'procurement', 'Test');
    $this->asToken($biller)->getJson($budget)->assertOk()->assertJsonPath('meta.summary.total.spent_minor', 0);
});
