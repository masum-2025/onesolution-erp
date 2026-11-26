<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\Accounting\Services\Customers;
use Modules\DealerNetwork\Portal\DealerSubjects;
use Modules\DealerSales\Contracts\DealerStockSource;
use Modules\DealerSales\Events\DealerInvoicePosted;
use Modules\DealerSales\Events\PrimaryOrderConfirmed;
use Modules\DealerSales\Events\PrimaryOrderDelivered;
use Modules\DealerSales\Models\Delivery;
use Modules\Inventory\Models\Item;
use Modules\Inventory\Services\Stock;

/*
 * DL-2a: dealer sales part 2. Primary orders priced from the dealer's price
 * lists and checked against credit (dues + open orders + unposted
 * deliveries): confirmed, waiting for someone else's approval over the
 * limit, or refused (hold, block); deliveries out of Inventory with the cost
 * of sales and a draft invoice in Accounting (part deliveries by rule);
 * returns and damage claims within the window, approved by someone else,
 * with stock back and a draft credit note; the suggested order (stock norm
 * days); territory scope, the dealer portal, permissions, module off, rule
 * hierarchy and company and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'distribution'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['crm', 'accounting', 'inventory', 'dealer_network', 'dealer_sales', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $c1 = $this->w->c1;
    orgRule($c1, 'dealer_network.require_kyc_before_approval', false);
    $this->owner = orgToken(createMember($c1), $c1);
    setUpBooks($this, $this->owner, $c1, ['template' => 'retail'])->assertCreated();

    $network = ['dealer_network.view', 'dealer_network.view_all'];
    $all = [...$network, 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage', 'dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deposits', 'dealer_sales.deliver', 'inventory.view', 'inventory.manage'];
    $this->managerUser = staffWithRoles($c1, makeRole($c1, $all, 'Sales head'));
    $this->manager = orgToken($this->managerUser, $c1);
    $this->approver = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.approve', 'dealer_sales.view', 'dealer_sales.approve'], 'Approver')), $c1);
    $this->officerUser = staffWithRoles($c1, makeRole($c1, ['dealer_network.view', 'dealer_network.edit', 'dealer_sales.view', 'dealer_sales.edit'], 'Territory officer'));
    $this->officer = orgToken($this->officerUser, $c1);
    $this->keeper = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_sales.view', 'dealer_sales.deliver', 'inventory.view'], 'Depot keeper')), $c1);

    $this->url = fn (string $module, string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/{$module}/{$path}";
    $this->api = fn (string $path, $unit = null) => ($this->url)('dealer-sales', $path, $unit);
    $this->post = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->api)($path, $unit), $data);
    $this->patch = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->patchJson(($this->api)($path, $unit), $data);
    $this->get = fn (string $token, string $path, $unit = null) => $this->asToken($token)->getJson(($this->api)($path, $unit));
    $this->dn = fn (string $path, array $data = []) => $this->asToken($this->manager)->postJson(($this->url)('dealer-network', $path), $data);

    // Network: A → T-MIRPUR (the officer's) / T-PALLABI.
    ($this->dn)('presets/distribution/apply')->assertOk();
    $setup = $this->asToken($this->manager)->getJson(($this->url)('dealer-network', 'setup'))->json('data');
    $levels = collect($setup['levels'])->keyBy('code');
    $tiers = collect($setup['tiers'])->keyBy('code');
    $territory = fn (string $level, string $code, ?array $parent) => ($this->dn)('territories', [
        'level_id' => $levels[$level]['id'], 'parent_id' => $parent['id'] ?? null, 'code' => $code, 'name' => ['en' => "{$code} name"],
    ])->assertCreated()->json('data');
    $area = $territory('area', 'A', $territory('region', 'R', $territory('zone', 'Z', null)));
    $t1 = $territory('territory', 'T-MIRPUR', $area);
    $t2 = $territory('territory', 'T-PALLABI', $area);
    ($this->dn)('assignments', ['user_id' => $this->officerUser->id, 'territory_id' => $t1['id']])->assertCreated();
    $dealer = function (string $name, array $territory) use ($tiers) {
        $made = ($this->dn)('dealers', ['territory_id' => $territory['id'], 'tier_id' => $tiers['distributor']['id'], 'name' => $name, 'phone' => '01712345678'])->assertCreated()->json('data');
        $sent = ($this->dn)("dealers/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');

        return $this->asToken($this->approver)->postJson(($this->url)('dealer-network', "dealers/{$made['id']}/approve"), ['base_version' => $sent['version']])->assertOk()->json('data');
    };
    $this->d1 = $dealer('Rahim Traders', $t1);
    $this->d2 = $dealer('Pallabi Agency', $t2);

    // Items, a depot with 100 soaps at 60.00 each, and an active price list (soap: list 100.00, dealer 90.00).
    $inv = fn (string $path, array $data) => $this->asToken($this->manager)->postJson(($this->url)('inventory', $path), $data)->assertCreated()->json('data');
    $pcs = $inv('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->depot = $inv('warehouses', ['code' => 'DEPOT', 'name' => ['en' => 'Mirpur depot'], 'unit_id' => $c1->id]);
    $this->soap = $inv('items', ['sku' => 'SOAP-100', 'name' => ['en' => 'Soap 100 g'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $this->oil = $inv('items', ['sku' => 'OIL-1L', 'name' => ['en' => 'Soybean oil 1 L'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $receipt = $inv('documents', ['type' => 'receipt', 'warehouse_id' => $this->depot['id'], 'document_date' => '2026-11-20', 'lines' => [
        ['item_id' => $this->soap['id'], 'quantity_milli' => 100000, 'unit_cost_minor' => 6000],
    ]]);
    $this->asToken($this->manager)->postJson(($this->url)('inventory', "documents/{$receipt['id']}/post"), ['base_version' => $receipt['version']])->assertOk();
    $list = ($this->post)($this->manager, 'price-lists', ['name' => ['en' => 'Trade'], 'starts_on' => '2026-11-01',
        'lines' => [['item_id' => $this->soap['id'], 'list_price_minor' => 10000, 'dealer_price_minor' => 9000, 'retail_price_minor' => 11000]]])->assertCreated()->json('data');
    $sent = ($this->post)($this->manager, "price-lists/{$list['id']}/submit", ['base_version' => $list['version']])->assertOk()->json('data');
    ($this->post)($this->approver, "price-lists/{$list['id']}/approve", ['base_version' => $sent['version']])->assertOk();

    $this->limit = function (array $dealer, int $limit) {
        $asked = ($this->post)($this->manager, "dealers/{$dealer['id']}/credit-requests", ['kind' => 'terms', 'new_limit_minor' => $limit, 'reason' => 'Review'])->json('data.request');
        if ($asked['status'] === 'pending') {
            ($this->post)($this->approver, "credit-requests/{$asked['id']}/approve", ['base_version' => $asked['version']])->assertOk();
        }
    };
    $this->order = fn (string $token, array $dealer, int $pieces, array $data = []) => ($this->post)($token, 'orders', [
        'dealer_id' => $dealer['id'], 'warehouse_id' => $this->depot['id'], 'lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => $pieces * 1000]], ...$data,
    ]);
    $this->step = fn (string $token, array $order, string $step, array $data = []) => ($this->post)($token, "orders/{$order['id']}/{$step}", ['base_version' => $order['version'], ...$data]);
    $this->confirmed = function (array $dealer, int $pieces) {
        $sent = ($this->step)($this->manager, ($this->order)($this->manager, $dealer, $pieces)->assertCreated()->json('data'), 'submit')->assertOk()->json('data');
        expect($sent['status'])->toBe('confirmed');

        return $sent;
    };
    $this->onHand = fn () => app(Stock::class)->onHand($this->w->c1, $this->depot['id'], [$this->soap['id']])[$this->soap['id']] ?? 0;
});

it('takes an order, confirms it within credit, delivers it in parts with an invoice, and takes goods back with a credit note', function () {
    Event::fake([PrimaryOrderConfirmed::class, PrimaryOrderDelivered::class, DealerInvoicePosted::class]);
    ($this->limit)($this->d1, 100000000);

    // Validation: no unknown fields or prices, each item once, quantities above zero, a depot in use, no future day, only priced items.
    ($this->order)($this->officer, $this->d1, 1, ['unit_price_minor' => 1])->assertUnprocessable()->assertJsonValidationErrors('unit_price_minor');
    ($this->post)($this->officer, 'orders', ['dealer_id' => $this->d1['id'], 'warehouse_id' => $this->depot['id'], 'lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 1000], ['item_id' => $this->soap['id'], 'quantity_milli' => 1000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.1.item_id');
    ($this->order)($this->officer, $this->d1, 0)->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity_milli');
    ($this->order)($this->officer, $this->d1, 1, ['warehouse_id' => str_repeat('A', 26)])->assertUnprocessable()->assertJsonPath('code', 'warehouse_not_found');
    ($this->order)($this->officer, $this->d1, 1, ['order_on' => '2026-11-27'])->assertUnprocessable()->assertJsonValidationErrors('order_on');
    ($this->order)($this->officer, $this->d1, 1, ['lines' => [['item_id' => $this->oil['id'], 'quantity_milli' => 1000]]])->assertUnprocessable()
        ->assertJsonPath('code', 'not_priced')->assertJsonPath('item_ids', [$this->oil['id']]);

    // A draft at the dealer's price (90.00 × 20), the same op_id once; the credit it would meet is shown.
    $draft = ($this->order)($this->officer, $this->d1, 20, ['op_id' => 'tab-1:o-1'])->assertCreated()->json('data');
    expect($draft)->toMatchArray(['number' => 'ORD-2026-0001', 'status' => 'draft', 'total_minor' => 180000, 'dealer_name' => 'Rahim Traders', 'warehouse_name' => 'Mirpur depot', 'currency' => 'BDT'])
        ->and($draft['lines'][0])->toMatchArray(['sku' => 'SOAP-100', 'unit_price_minor' => 9000, 'list_price_minor' => 10000, 'amount_minor' => 180000, 'remaining_milli' => 20000])
        ->and($draft['credit'])->toMatchArray(['result' => 'ok', 'limit_minor' => 100000000])
        ->and($draft['can'])->toMatchArray(['edit' => true, 'submit' => true, 'deliver' => false]);
    expect(($this->order)($this->officer, $this->d1, 20, ['op_id' => 'tab-1:o-1'])->assertOk()->json('data.id'))->toBe($draft['id']);
    $draft = ($this->patch)($this->officer, "orders/{$draft['id']}", ['base_version' => 1, 'lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => 10000]]])->assertOk()->json('data');
    expect($draft['total_minor'])->toBe(90000);
    ($this->patch)($this->officer, "orders/{$draft['id']}", ['base_version' => 1, 'note' => 'late'])->assertConflict()->assertJsonPath('code', 'version_conflict');

    // Sent: confirmed at once (within credit).
    $order = ($this->step)($this->officer, $draft, 'submit')->assertOk()->json('data');
    expect($order)->toMatchArray(['status' => 'confirmed', 'credit_result' => 'ok', 'credit' => null]);
    Event::assertDispatchedTimes(PrimaryOrderConfirmed::class, 1);
    ($this->patch)($this->officer, "orders/{$order['id']}", ['base_version' => $order['version'], 'note' => 'x'])->assertConflict()->assertJsonPath('code', 'wrong_status');

    // Delivered in parts by the depot keeper, never more than owed; the officer may not deliver.
    $line = $order['lines'][0]['id'];
    ($this->post)($this->officer, "orders/{$order['id']}/deliveries", ['base_version' => $order['version']])->assertForbidden();
    ($this->post)($this->keeper, "orders/{$order['id']}/deliveries", ['base_version' => $order['version'], 'lines' => [['order_line_id' => $line, 'quantity_milli' => 11000]]])
        ->assertUnprocessable()->assertJsonPath('code', 'over_delivery');
    ($this->post)($this->keeper, "orders/{$order['id']}/deliveries", ['base_version' => $order['version'], 'delivered_on' => '2026-11-25'])->assertUnprocessable()->assertJsonValidationErrors('delivered_on');
    $part = ($this->post)($this->keeper, "orders/{$order['id']}/deliveries", ['base_version' => $order['version'], 'op_id' => 'tab-2:d-1', 'lines' => [['order_line_id' => $line, 'quantity_milli' => 4000]]])->assertCreated()->json('data');
    expect($part)->toMatchArray(['status' => 'partly_delivered'])
        ->and($part['lines'][0])->toMatchArray(['delivered_milli' => 4000, 'remaining_milli' => 6000])
        ->and($part['deliveries'][0])->toMatchArray(['number' => 'DLV-2026-0001', 'value_minor' => 36000, 'cost_minor' => 24000])
        ->and($part['deliveries'][0]['invoice'])->toMatchArray(['status' => 'draft', 'total_minor' => 36000, 'due_date' => '2026-12-26'])
        ->and(($this->onHand)())->toBe(96000);
    expect(($this->post)($this->keeper, "orders/{$order['id']}/deliveries", ['base_version' => $order['version'], 'op_id' => 'tab-2:d-1'])->assertOk()->json('data.delivery_id'))->toBe($part['delivery_id']);
    Event::assertDispatchedTimes(PrimaryOrderDelivered::class, 1);
    Event::assertDispatchedTimes(DealerInvoicePosted::class, 1);
    $rest = ($this->post)($this->keeper, "orders/{$order['id']}/deliveries", ['base_version' => $part['version']])->assertCreated()->json('data');
    expect($rest['status'])->toBe('delivered')->and($rest['deliveries'])->toHaveCount(2)->and(($this->onHand)())->toBe(90000);
    ($this->post)($this->keeper, "orders/{$order['id']}/deliveries", ['base_version' => $rest['version']])->assertConflict()->assertJsonPath('code', 'wrong_status');

    // Goods back from the first delivery: at most what was delivered less what is claimed; approved by someone else.
    $delivery = ($this->get)($this->officer, "deliveries/{$part['delivery_id']}")->assertOk()->json('data');
    $dline = $delivery['lines'][0]['id'];
    expect($delivery['lines'][0]['returnable_milli'])->toBe(4000);
    $return = fn (string $token, string $kind, int $milli, array $data = []) => ($this->post)($token, "deliveries/{$part['delivery_id']}/returns", [
        'kind' => $kind, 'reason' => 'Torn wrappers', 'lines' => [['delivery_line_id' => $dline, 'quantity_milli' => $milli]], ...$data,
    ]);
    $return($this->officer, 'swap', 1000)->assertUnprocessable()->assertJsonValidationErrors('kind');
    $return($this->officer, 'return', 5000)->assertUnprocessable()->assertJsonPath('code', 'over_return');
    $back = $return($this->officer, 'return', 2000, ['op_id' => 'tab-1:r-1'])->assertCreated()->json('data');
    expect($back)->toMatchArray(['number' => 'RTN-2026-0001', 'kind' => 'return', 'status' => 'pending', 'value_minor' => 18000]);
    $return($this->officer, 'damage', 3000)->assertUnprocessable()->assertJsonPath('code', 'over_return');
    $damage = $return($this->manager, 'damage', 1000)->assertCreated()->json('data');
    ($this->post)($this->officer, "returns/{$back['id']}/approve", ['base_version' => 1])->assertForbidden();
    ($this->post)($this->manager, "returns/{$damage['id']}/approve", ['base_version' => 1])->assertForbidden()->assertJsonPath('code', 'own_approval');
    ($this->post)($this->approver, "returns/{$damage['id']}/reject", ['base_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('reason');

    $approved = ($this->post)($this->approver, "returns/{$back['id']}/approve", ['base_version' => 1])->assertOk()->json('data');
    expect($approved)->toMatchArray(['status' => 'approved', 'cost_minor' => 12000])->and($approved['credit_note_id'])->not->toBeNull()
        ->and(($this->onHand)())->toBe(92000);
    $claim = ($this->post)($this->approver, "returns/{$damage['id']}/approve", ['base_version' => 1])->assertOk()->json('data');
    expect($claim)->toMatchArray(['status' => 'approved', 'cost_minor' => 0])->and($claim['credit_note_id'])->not->toBeNull()
        ->and(($this->onHand)())->toBe(92000);
    ($this->post)($this->approver, "returns/{$back['id']}/approve", ['base_version' => 2])->assertConflict()->assertJsonPath('code', 'wrong_status');
    expect(($this->get)($this->officer, "deliveries/{$part['delivery_id']}")->json('data.lines.0.returnable_milli'))->toBe(1000)
        ->and(($this->get)($this->officer, 'returns?status=approved')->json('meta.total'))->toBe(2);

    // Deliveries never change; every step is in the audit log.
    $row = Delivery::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->whereKey($part['delivery_id'])->first();
    expect(fn () => $row->forceFill(['value_minor' => 1])->save())->toThrow(LogicException::class)
        ->and(fn () => $row->delete())->toThrow(LogicException::class)
        ->and(AuditLog::query()->where('action', 'like', 'dealer_sales.order_%')->count())->toBe(5)
        ->and(AuditLog::query()->where('action', 'like', 'dealer_sales.return_%')->count())->toBe(4);
});

it('checks credit on open orders and unposted deliveries: approval over the limit by someone else, block, hold, and part deliveries by rule', function () {
    ($this->limit)($this->d1, 100000);

    // 15 × 90.00 = 1,350.00 over a 1,000.00 limit: waits for approval (the rule allows 0 % over).
    $big = ($this->step)($this->manager, ($this->order)($this->manager, $this->d1, 15)->json('data'), 'submit')->assertOk()->json('data');
    expect($big)->toMatchArray(['status' => 'pending_approval', 'credit_result' => 'warn', 'credit_short_minor' => 35000]);
    ($this->step)($this->officer, $big, 'approve')->assertForbidden();
    ($this->step)($this->manager, $big, 'approve')->assertForbidden()->assertJsonPath('code', 'own_approval');
    ($this->step)($this->approver, $big, 'reject')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $big = ($this->step)($this->approver, $big, 'approve')->assertOk()->json('data');
    expect($big['status'])->toBe('confirmed');

    // The open order counts: one more soap is 440.00 over; with 50 % allowed (500.00) it is confirmed with a warning.
    trustedOrgRule($this->w->c1, 'dealer_sales.approval_over_limit_pct', 50);
    $small = ($this->step)($this->officer, ($this->order)($this->officer, $this->d1, 1)->json('data'), 'submit')->assertOk()->json('data');
    expect($small)->toMatchArray(['status' => 'confirmed', 'credit_result' => 'warn', 'credit_short_minor' => 44000]);

    // Delivered (an unposted invoice still counts); block mode refuses and says what to pay.
    ($this->post)($this->keeper, "orders/{$big['id']}/deliveries", ['base_version' => $big['version']])->assertCreated();
    trustedOrgRule($this->w->c1, 'dealer_sales.credit_check', 'block');
    $refused = ($this->step)($this->officer, ($this->order)($this->officer, $this->d1, 2)->json('data'), 'submit')->assertUnprocessable()->json();
    expect($refused)->toMatchArray(['code' => 'credit_over_limit', 'because' => 'over_limit', 'short_minor' => 62000, 'currency' => 'BDT']);

    // A hold stops new orders and deliveries.
    trustedOrgRule($this->w->c1, 'dealer_sales.credit_check', 'off');
    ($this->post)($this->officer, "dealers/{$this->d1['id']}/credit-requests", ['kind' => 'hold', 'reason' => 'Cheque bounced'])->assertCreated();
    $draft = ($this->order)($this->officer, $this->d1, 1)->json('data');
    ($this->step)($this->officer, $draft, 'submit')->assertUnprocessable()->assertJsonPath('code', 'credit_on_hold');
    ($this->post)($this->keeper, "orders/{$small['id']}/deliveries", ['base_version' => $small['version']])->assertUnprocessable()->assertJsonPath('code', 'credit_on_hold');

    // Part deliveries off (rule): only everything still owed goes; cancel needs a reason once sent.
    $other = ($this->confirmed)($this->d2, 4);
    orgRule($this->w->c1, 'dealer_sales.allow_partial_delivery', false);
    ($this->post)($this->keeper, "orders/{$other['id']}/deliveries", ['base_version' => $other['version'], 'lines' => [['order_line_id' => $other['lines'][0]['id'], 'quantity_milli' => 1000]]])
        ->assertUnprocessable()->assertJsonPath('code', 'partial_not_allowed');
    ($this->step)($this->officer, $draft, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->step)($this->manager, $other, 'cancel')->assertUnprocessable()->assertJsonValidationErrors('reason');
    ($this->post)($this->keeper, "orders/{$other['id']}/deliveries", ['base_version' => $other['version']])->assertCreated()->assertJsonPath('data.status', 'delivered');

    // Returns only within the window (rule, 30 days).
    $delivery = ($this->get)($this->manager, "orders/{$other['id']}")->json('data.deliveries.0');
    $this->travel(31)->days();
    ($this->post)(orgToken($this->managerUser, $this->w->c1), "deliveries/{$delivery['id']}/returns", ['kind' => 'return', 'reason' => 'Late', 'lines' => [['delivery_line_id' => $delivery['lines'][0]['id'], 'quantity_milli' => 1000]]])
        ->assertUnprocessable()->assertJsonPath('code', 'return_window_closed');
});

it('suggests an order from the stock norm days: deliveries less returns, or secondary sales and stock when Field force knows them', function () {
    ($this->limit)($this->d1, 100000000);
    $order = ($this->confirmed)($this->d1, 30);
    ($this->post)($this->keeper, "orders/{$order['id']}/deliveries", ['base_version' => $order['version']])->assertCreated();

    // 30 soaps in 90 days, a 15-day norm: 5 to order, at 90.00.
    $suggested = ($this->get)($this->officer, "dealers/{$this->d1['id']}/suggested-order")->assertOk()->json('data');
    expect($suggested)->toMatchArray(['basis' => 'primary', 'stock_norm_days' => 15, 'lookback_days' => 90, 'total_minor' => 45000])
        ->and($suggested['lines'][0])->toMatchArray(['sku' => 'SOAP-100', 'offtake_milli' => 30000, 'stock_milli' => null, 'suggested_milli' => 5000, 'amount_minor' => 45000]);
    orgRule($this->w->c1, 'dealer_sales.stock_norm_days', 30);
    expect(($this->get)($this->officer, "dealers/{$this->d1['id']}/suggested-order")->json('data.lines.0.suggested_milli'))->toBe(10000)
        ->and(($this->get)($this->officer, "dealers/{$this->d2['id']}/suggested-order")->assertNotFound()->json('code'))->toBe('dealer_not_found');

    // Field force (DL-6) tells secondary sales and stock: 90 sold, 3 held → 30 days of 1 a day, less 3.
    app()->instance(DealerStockSource::class, new class implements DealerStockSource
    {
        public function forDealer(Organization $company, string $dealerId, ?array $itemIds, CarbonImmutable $from, CarbonImmutable $to): ?array
        {
            $soap = Item::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)->where('sku', 'SOAP-100')->value('id');

            return ['offtake' => [$soap => 90000], 'stock' => [$soap => 3000]];
        }
    });
    expect(($this->get)($this->officer, "dealers/{$this->d1['id']}/suggested-order")->json('data'))->toMatchArray(['basis' => 'secondary'])
        ->and(($this->get)($this->officer, "dealers/{$this->d1['id']}/suggested-order")->json('data.lines.0'))->toMatchArray(['stock_milli' => 3000, 'suggested_milli' => 27000]);
});

it('keeps orders to territories, the portal to its own dealer, permissions, the module, rules by level, and the company and partner', function () {
    ($this->limit)($this->d1, 100000000);
    ($this->limit)($this->d2, 100000000);
    // Rule hierarchy: the group sets an order prefix, the company its own.
    orgRule($this->w->g1, 'dealer_sales.order_prefix', 'GRP');
    $first = ($this->confirmed)($this->d1, 2);
    orgRule($this->w->c1, 'dealer_sales.order_prefix', 'SO');
    $second = ($this->confirmed)($this->d2, 3);
    expect($first['number'])->toBe('GRP-2026-0001')->and($second['number'])->toBe('SO-2026-0002');
    ($this->order)($this->manager, $this->d1, 1)->assertCreated();

    // The officer (T-MIRPUR) sees only Rahim's orders; Pallabi's is not found, nor can an order be made for it.
    expect(collect(($this->get)($this->officer, 'orders')->json('data'))->pluck('dealer_name')->unique()->values()->all())->toBe(['Rahim Traders']);
    ($this->get)($this->officer, "orders/{$second['id']}")->assertNotFound()->assertJsonPath('code', 'order_not_found');
    ($this->order)($this->officer, $this->d2, 1)->assertNotFound()->assertJsonPath('code', 'dealer_not_found');
    ($this->step)($this->officer, $second, 'cancel', ['reason' => 'x'])->assertNotFound();
    expect(($this->get)($this->manager, 'orders')->json('meta.total'))->toBe(3)
        ->and(($this->get)($this->manager, 'orders?status=draft')->json('meta.total'))->toBe(1);

    // Dealer portal: Rahim's owner sees Rahim's sent orders without staff names or actions; never Pallabi's.
    $owner = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle($this->w->c1, $owner, MembershipType::Portal, AccessScope::Own);
    $membership = OrganizationMembership::query()->where('user_id', $owner->id)->where('organization_id', $this->w->c1->id)->sole();
    $link = (new PortalLink)->forceFill([
        'organization_id' => $this->w->c1->id, 'membership_id' => $membership->id, 'user_id' => $owner->id,
        'subject_type' => DealerSubjects::KEY, 'subject_id' => $this->d1['id'], 'relation' => 'self', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ]);
    $link->save();
    $portal = orgToken($owner, $this->w->c1);
    $this->withHeader('Origin', config('app.url'));
    $mine = $this->asToken($portal)->getJson("/api/portal/dealer-sales/orders?record={$link->id}")->assertOk()->json('data');
    expect(collect($mine)->pluck('number')->all())->toBe(['GRP-2026-0001'])
        ->and($mine[0])->not->toHaveKey('can')->and($mine[0]['created_by'])->toBeNull();
    expect($this->asToken($portal)->getJson("/api/portal/dealer-sales/orders?record={$link->id}&order={$first['id']}")->assertOk()->json('data.lines.0.sku'))->toBe('SOAP-100');
    $this->asToken($portal)->getJson("/api/portal/dealer-sales/orders?record={$link->id}&order={$second['id']}")->assertNotFound();
    $this->asToken($portal)->getJson(($this->api)('orders'))->assertForbidden();
    $this->asToken($this->manager)->getJson("/api/portal/dealer-sales/orders?record={$link->id}")->assertNotFound();

    // No dealer sales permission; reading alone cannot order or deliver.
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_network.view_all'], 'Network only')), $this->w->c1);
    ($this->get)($hr, 'orders')->assertForbidden();
    ($this->get)($hr, "dealers/{$this->d1['id']}/suggested-order")->assertForbidden();
    ($this->order)($this->approver, $this->d1, 1)->assertForbidden();
    ($this->post)($this->approver, "orders/{$first['id']}/deliveries", ['base_version' => $first['version']])->assertForbidden();

    // Another company of the same partner, and another partner's client: not found; their lists empty.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deliver'], 'Elsewhere')), $this->w->c2);
    ($this->get)($c2, "orders/{$first['id']}")->assertNotFound();
    ($this->get)($c2, "orders/{$first['id']}", $this->w->c2)->assertNotFound();
    ($this->post)($c2, "orders/{$first['id']}/deliveries", ['base_version' => $first['version']], $this->w->c2)->assertNotFound();
    ($this->order)($c2, $this->d1, 1, ['warehouse_id' => $this->depot['id']])->assertNotFound();
    expect(($this->get)($c2, 'orders', $this->w->c2)->json('data'))->toBe([])
        ->and(($this->get)($c2, 'returns', $this->w->c2)->json('data'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view'], 'Other partner')), $this->w->c4);
    ($this->get)($c4, 'orders')->assertNotFound();
    expect(($this->get)($c4, 'orders', $this->w->c4)->assertOk()->json('data'))->toBe([]);

    // Module off at the group: refused; data kept.
    toggles()->disable($this->w->g1, 'dealer_sales', 'Test', confirm: true);
    ($this->get)($this->manager, 'orders')->assertForbidden();
    ($this->post)($this->keeper, "orders/{$first['id']}/deliveries", ['base_version' => $first['version']])->assertForbidden();
    $this->asToken($portal)->getJson("/api/portal/dealer-sales/orders?record={$link->id}")->assertForbidden();
    toggles()->enable($this->w->g1, 'dealer_sales', 'Test');
    expect(($this->get)($this->manager, 'orders')->assertOk()->json('meta.total'))->toBe(3)
        ->and(app(Customers::class)->available($this->w->c1))->toBeTrue();
});
