<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Carbon\CarbonImmutable;
use Modules\DealerNetwork\Portal\DealerSubjects;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Models\FlashClaimUse;
use Modules\TradeSchemes\Services\Accruals;
use Modules\TradeSchemes\Services\FlashOffers;
use Modules\TradeSchemes\Services\SchemeBooks;

/*
 * DL-4a-1: trade schemes part 1. Schemes (slab discount, free goods,
 * cash-back, combo) made, sent and approved by someone else; given when
 * Dealer sales prices an order (highest slab reached, most generous first,
 * stacking and the discount cap by rule); trade budgets with what the
 * schemes cost accrued on delivery, and the budget check (warn / block);
 * territory scope, the portal, permissions, module off, rule hierarchy and
 * company and partner isolation.
 *
 * DL-4a-2: targets and achievement (delivered less returns), commission on
 * invoice or collection by rule (slabs by achievement or one flat rate),
 * runs approved by someone else becoming claims, cash-back claimed when a
 * scheme ends, returns reversing accruals, claims settled as credit notes by
 * someone other than the approver; scope, portal, permissions, module off and
 * isolation for these too.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'distribution'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['crm', 'accounting', 'inventory', 'dealer_network', 'dealer_sales', 'trade_schemes', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $c1 = $this->w->c1;
    orgRule($c1, 'dealer_network.require_kyc_before_approval', false);
    $this->owner = orgToken(createMember($c1), $c1);
    setUpBooks($this, $this->owner, $c1, ['template' => 'retail'])->assertCreated();

    $network = ['dealer_network.view', 'dealer_network.view_all'];
    $sales = ['dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deliver'];
    $this->managerUser = staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage', ...$sales, 'inventory.view', 'inventory.manage', 'trade_schemes.view', 'trade_schemes.edit', 'trade_schemes.budget'], 'Trade marketing'));
    $this->manager = orgToken($this->managerUser, $c1);
    $this->approverUser = staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.approve', 'dealer_sales.view', 'dealer_sales.approve', 'trade_schemes.view', 'trade_schemes.approve'], 'Sales head'));
    $this->approver = orgToken($this->approverUser, $c1);
    $this->officerUser = staffWithRoles($c1, makeRole($c1, ['dealer_network.view', 'dealer_network.edit', 'dealer_sales.view', 'dealer_sales.edit', 'trade_schemes.view'], 'Territory officer'));
    $this->officer = orgToken($this->officerUser, $c1);

    $this->url = fn (string $module, string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/{$module}/{$path}";
    $this->ts = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->url)('trade-schemes', $path, $unit), $data);
    $this->tsGet = fn (string $token, string $path, $unit = null) => $this->asToken($token)->getJson(($this->url)('trade-schemes', $path, $unit));
    $this->ds = fn (string $token, string $path, array $data = []) => $this->asToken($token)->postJson(($this->url)('dealer-sales', $path), $data);
    $this->dn = fn (string $path, array $data = []) => $this->asToken($this->manager)->postJson(($this->url)('dealer-network', $path), $data);

    // Network: A → T-MIRPUR (the officer's) / T-PALLABI; Rahim in Mirpur, Pallabi in Pallabi.
    ($this->dn)('presets/distribution/apply')->assertOk();
    $setup = $this->asToken($this->manager)->getJson(($this->url)('dealer-network', 'setup'))->json('data');
    $levels = collect($setup['levels'])->keyBy('code');
    $tiers = collect($setup['tiers'])->keyBy('code');
    $territory = fn (string $level, string $code, ?array $parent) => ($this->dn)('territories', [
        'level_id' => $levels[$level]['id'], 'parent_id' => $parent['id'] ?? null, 'code' => $code, 'name' => ['en' => "{$code} name"],
    ])->assertCreated()->json('data');
    $area = $territory('area', 'A', $territory('region', 'R', $territory('zone', 'Z', null)));
    $this->t1 = $territory('territory', 'T-MIRPUR', $area);
    $t2 = $territory('territory', 'T-PALLABI', $area);
    ($this->dn)('assignments', ['user_id' => $this->officerUser->id, 'territory_id' => $this->t1['id']])->assertCreated();
    $dealer = function (string $name, array $territory, string $phone) use ($tiers) {
        $made = ($this->dn)('dealers', ['territory_id' => $territory['id'], 'tier_id' => $tiers['distributor']['id'], 'name' => $name, 'phone' => $phone])->assertCreated()->json('data');
        $sent = ($this->dn)("dealers/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');

        return $this->asToken($this->approver)->postJson(($this->url)('dealer-network', "dealers/{$made['id']}/approve"), ['base_version' => $sent['version']])->assertOk()->json('data');
    };
    $this->d1 = $dealer('Rahim Traders', $this->t1, '01712345678');
    $this->d2 = $dealer('Pallabi Agency', $t2, '01812345678');

    // A depot with 100 soaps at 60.00 and 50 oils at 150.00; prices: soap dealer 90.00 (list 100.00), oil dealer 180.00 (list 200.00).
    $inv = fn (string $path, array $data) => $this->asToken($this->manager)->postJson(($this->url)('inventory', $path), $data)->assertCreated()->json('data');
    $pcs = $inv('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->depot = $inv('warehouses', ['code' => 'DEPOT', 'name' => ['en' => 'Mirpur depot'], 'unit_id' => $c1->id]);
    $this->soap = $inv('items', ['sku' => 'SOAP-100', 'name' => ['en' => 'Soap 100 g'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $this->oil = $inv('items', ['sku' => 'OIL-1L', 'name' => ['en' => 'Soybean oil 1 L'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $receipt = $inv('documents', ['type' => 'receipt', 'warehouse_id' => $this->depot['id'], 'document_date' => '2026-12-01', 'lines' => [
        ['item_id' => $this->soap['id'], 'quantity_milli' => 100000, 'unit_cost_minor' => 6000],
        ['item_id' => $this->oil['id'], 'quantity_milli' => 50000, 'unit_cost_minor' => 15000],
    ]]);
    $this->asToken($this->manager)->postJson(($this->url)('inventory', "documents/{$receipt['id']}/post"), ['base_version' => $receipt['version']])->assertOk();
    $list = ($this->ds)($this->manager, 'price-lists', ['name' => ['en' => 'Trade'], 'starts_on' => '2026-11-01', 'lines' => [
        ['item_id' => $this->soap['id'], 'list_price_minor' => 10000, 'dealer_price_minor' => 9000, 'retail_price_minor' => 11000],
        ['item_id' => $this->oil['id'], 'list_price_minor' => 20000, 'dealer_price_minor' => 18000],
    ]])->assertCreated()->json('data');
    $sent = ($this->ds)($this->manager, "price-lists/{$list['id']}/submit", ['base_version' => $list['version']])->assertOk()->json('data');
    ($this->ds)($this->approver, "price-lists/{$list['id']}/approve", ['base_version' => $sent['version']])->assertOk();

    // A scheme made by the manager and approved by the sales head.
    $this->scheme = function (array $data) {
        $made = ($this->ts)($this->manager, 'schemes', ['name' => ['en' => 'Scheme'], 'basis' => 'quantity', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', ...$data])->assertCreated()->json('data');
        $sent = ($this->ts)($this->manager, "schemes/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');

        return ($this->ts)($this->approver, "schemes/{$made['id']}/approve", ['base_version' => $sent['version']])->assertOk()->json('data');
    };
    $this->order = fn (array $dealer, array $lines, string $token = '') => ($this->ds)($token ?: $this->manager, 'orders', [
        'dealer_id' => $dealer['id'], 'warehouse_id' => $this->depot['id'],
        'lines' => array_map(fn (array $line) => ['item_id' => $line[0]['id'], 'quantity_milli' => $line[1] * 1000], $lines),
    ])->assertCreated()->json('data');
    $this->paid = fn (array $order, array $item) => collect($order['lines'])->first(fn (array $line) => $line['item_id'] === $item['id'] && ! $line['is_free']);

    // DL-4a-2 helpers: room on the dealer's credit, an order sent and delivered, goods sent back and approved, an approved target.
    $this->credit = function (array $dealer) {
        $asked = ($this->ds)($this->manager, "dealers/{$dealer['id']}/credit-requests", ['kind' => 'terms', 'new_limit_minor' => 100000000, 'reason' => 'Review'])->json('data.request');
        ($this->ds)($this->approver, "credit-requests/{$asked['id']}/approve", ['base_version' => $asked['version']])->assertOk();
    };
    $this->deliver = function (array $dealer, array $lines) {
        $order = ($this->order)($dealer, $lines);
        $sent = ($this->ds)($this->manager, "orders/{$order['id']}/submit", ['base_version' => $order['version']])->assertOk()->json('data');

        return ($this->ds)($this->manager, "orders/{$order['id']}/deliveries", ['base_version' => $sent['version']])->assertCreated()->json('data');
    };
    $this->giveBack = function (string $deliveryId, array $item, int $quantity) {
        $delivery = $this->asToken($this->manager)->getJson(($this->url)('dealer-sales', "deliveries/{$deliveryId}"))->assertOk()->json('data');
        $line = collect($delivery['lines'])->first(fn (array $line) => $line['item_id'] === $item['id'] && $line['unit_price_minor'] > 0);
        $back = ($this->ds)($this->manager, "deliveries/{$deliveryId}/returns", ['kind' => 'return', 'reason' => 'Torn wrappers',
            'lines' => [['delivery_line_id' => $line['id'], 'quantity_milli' => $quantity * 1000]]])->assertCreated()->json('data');

        return ($this->ds)($this->approver, "returns/{$back['id']}/approve", ['base_version' => $back['version']])->assertOk()->json('data');
    };
    $this->target = function (array $lines, string $basis = 'value') {
        $made = ($this->ts)($this->manager, 'targets', ['name' => ['en' => 'December target'], 'basis' => $basis, 'period' => 'monthly', 'starts_on' => '2026-12-01', 'lines' => $lines])
            ->assertCreated()->json('data');
        $sent = ($this->ts)($this->manager, "targets/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');

        return ($this->ts)($this->approver, "targets/{$made['id']}/approve", ['base_version' => $sent['version']])->assertOk()->json('data');
    };
    $this->dealerAccounts = fn () => staffWithRoles($this->w->c1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'dealer_sales.collect', 'trade_schemes.view', 'trade_schemes.settle'], 'Dealer accounts'));
    // After travelling past the period, tokens are issued again.
    $this->nextMonth = function (array $users) {
        $this->travelTo(CarbonImmutable::parse('2027-01-02 04:00:00', 'UTC'));
        $this->manager = orgToken($this->managerUser, $this->w->c1);
        $this->approver = orgToken($this->approverUser, $this->w->c1);

        return array_map(fn (User $user) => orgToken($user, $this->w->c1), $users);
    };
});

it('makes a slab discount, has it approved by someone else, and gives the highest slab reached on dealer orders', function () {
    $base = ['name' => ['en' => 'Soap push'], 'kind' => 'slab_discount', 'basis' => 'quantity', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'items' => [['item_id' => $this->soap['id']]]];

    // Validation: no unknown fields, the reward the kind allows, within the discount cap (20 %), dates in order, each threshold once.
    ($this->ts)($this->manager, 'schemes', [...$base, 'cost_minor' => 1, 'slabs' => [['threshold' => 10000, 'discount_bp' => 500]]])->assertUnprocessable()->assertJsonValidationErrors('cost_minor');
    ($this->ts)($this->manager, 'schemes', [...$base, 'slabs' => [['threshold' => 10000, 'free_item_id' => $this->soap['id'], 'free_quantity_milli' => 1000]]])->assertUnprocessable()->assertJsonValidationErrors('slabs.0');
    ($this->ts)($this->manager, 'schemes', [...$base, 'slabs' => [['threshold' => 10000, 'discount_bp' => 2500]]])->assertUnprocessable()->assertJsonValidationErrors('slabs');
    ($this->ts)($this->manager, 'schemes', [...$base, 'ends_on' => '2026-11-30', 'slabs' => [['threshold' => 10000, 'discount_bp' => 500]]])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    ($this->ts)($this->manager, 'schemes', [...$base, 'slabs' => [['threshold' => 10000, 'discount_bp' => 500], ['threshold' => 10000, 'discount_bp' => 600]]])->assertUnprocessable()->assertJsonValidationErrors('slabs.1.threshold');

    // A draft without slabs cannot be sent; with slabs it is sent, the maker cannot approve it, someone else can.
    $empty = ($this->ts)($this->manager, 'schemes', $base)->assertCreated()->json('data');
    ($this->ts)($this->manager, "schemes/{$empty['id']}/submit", ['base_version' => $empty['version']])->assertUnprocessable()->assertJsonPath('code', 'no_slabs');
    $made = ($this->ts)($this->manager, 'schemes', [...$base, 'op_id' => 'tab-1:s-1', 'slabs' => [['threshold' => 10000, 'discount_bp' => 500], ['threshold' => 50000, 'discount_bp' => 800]]])->assertCreated()->json('data');
    ($this->ts)($this->manager, 'schemes', [...$base, 'op_id' => 'tab-1:s-1', 'slabs' => [['threshold' => 10000, 'discount_bp' => 500]]])->assertOk()->assertJsonPath('data.id', $made['id']);
    expect($made)->toMatchArray(['number' => 'SCH-2026-0002', 'status' => 'draft', 'kind' => 'slab_discount', 'for' => 'all', 'currency' => 'BDT'])
        ->and(collect($made['slabs'])->pluck('discount_bp')->all())->toBe([500, 800])
        ->and($made['items'][0]['sku'])->toBe('SOAP-100');
    $sent = ($this->ts)($this->manager, "schemes/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');
    expect($sent['status'])->toBe('pending');
    $this->asToken($this->manager)->patchJson(($this->url)('trade-schemes', "schemes/{$made['id']}"), ['base_version' => $sent['version'], 'note' => 'x'])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    ($this->ts)($this->manager, "schemes/{$made['id']}/approve", ['base_version' => $sent['version']])->assertForbidden();
    ($this->ts)($this->approver, "schemes/{$made['id']}/reject", ['base_version' => $sent['version']])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $active = ($this->ts)($this->approver, "schemes/{$made['id']}/approve", ['base_version' => $sent['version']])->assertOk()->json('data');
    expect($active['status'])->toBe('active')->and($active['approved_by'])->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'trade_schemes.scheme_approve')->where('target_id', $made['id'])->exists())->toBeTrue();

    // 20 soaps reach 5 % (4.50 off 90.00); 60 reach 8 %; 5 reach nothing, and the next slab is shown.
    $twenty = ($this->order)($this->d1, [[$this->soap, 20]], $this->officer);
    expect(($this->paid)($twenty, $this->soap))->toMatchArray(['unit_price_minor' => 8550, 'scheme_discount_minor' => 450, 'amount_minor' => 171000])
        ->and($twenty['total_minor'])->toBe(171000)
        ->and($twenty['schemes']['applied'][0])->toMatchArray(['number' => 'SCH-2026-0002', 'kind' => 'slab_discount', 'cost_minor' => 9000, 'over_budget' => false]);
    expect(($this->paid)(($this->order)($this->d1, [[$this->soap, 60]]), $this->soap)['unit_price_minor'])->toBe(8280);
    $five = ($this->order)($this->d1, [[$this->soap, 5]]);
    expect(($this->paid)($five, $this->soap)['unit_price_minor'])->toBe(9000)
        ->and($five['schemes']['skipped'][0])->toMatchArray(['number' => 'SCH-2026-0002', 'reason' => 'below_slab', 'next_threshold' => 10000]);

    // Sending the order fixes the scheme price; ending an active scheme is the approver's; then new orders get nothing.
    $confirmed = ($this->ds)($this->manager, "orders/{$twenty['id']}/submit", ['base_version' => $twenty['version']])->assertOk()->json('data');
    expect($confirmed['total_minor'])->toBe(171000);
    ($this->ts)($this->manager, "schemes/{$made['id']}/end", ['base_version' => $active['version']])->assertForbidden();
    ($this->ts)($this->approver, "schemes/{$made['id']}/end", ['base_version' => $active['version'], 'reason' => 'Done'])->assertOk()->assertJsonPath('data.status', 'ended');
    expect(($this->paid)(($this->order)($this->d1, [[$this->soap, 20]]), $this->soap)['unit_price_minor'])->toBe(9000);
});

it('gives free goods and cash-back, stacks them by rule, and accrues what they cost on delivery against the budget', function () {
    $asked = ($this->ds)($this->manager, "dealers/{$this->d1['id']}/credit-requests", ['kind' => 'terms', 'new_limit_minor' => 100000000, 'reason' => 'Review'])->json('data.request');
    ($this->ds)($this->approver, "credit-requests/{$asked['id']}/approve", ['base_version' => $asked['version']])->assertOk();
    $keeper = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'dealer_sales.deliver', 'inventory.view'], 'Depot keeper')), $this->w->c1);

    $budget = ($this->ts)($this->manager, 'budgets', ['name' => ['en' => 'December soap'], 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'amount_minor' => 500000])->assertCreated()->json('data');
    expect($budget)->toMatchArray(['amount_minor' => 500000, 'spent_minor' => 0, 'left_minor' => 500000, 'status' => 'active']);
    // A scheme outside its budget's period is refused.
    ($this->ts)($this->manager, 'schemes', ['name' => ['en' => 'Late'], 'kind' => 'cash_back', 'basis' => 'value', 'budget_id' => $budget['id'], 'starts_on' => '2026-12-01', 'ends_on' => '2027-01-15',
        'slabs' => [['threshold' => 100000, 'cash_back_bp' => 200]]])->assertUnprocessable()->assertJsonPath('code', 'outside_budget');

    // Buy 10 soaps, get 1 free (each 10); 2 % cash-back from 1,000.00 of anything.
    $free = ($this->scheme)(['name' => ['en' => 'Soap 10+1'], 'kind' => 'free_goods', 'budget_id' => $budget['id'], 'items' => [['item_id' => $this->soap['id']]],
        'slabs' => [['threshold' => 10000, 'free_item_id' => $this->soap['id'], 'free_quantity_milli' => 1000, 'repeat' => true]]]);
    $cash = ($this->scheme)(['name' => ['en' => 'Cash-back 2%'], 'kind' => 'cash_back', 'basis' => 'value', 'budget_id' => $budget['id'], 'slabs' => [['threshold' => 100000, 'cash_back_bp' => 200]]]);

    // Not stacked (default): the more generous one (2 free soaps = 180.00) wins over cash-back (36.00).
    $one = ($this->order)($this->d1, [[$this->soap, 20]]);
    expect(collect($one['schemes']['applied'])->pluck('number')->all())->toBe([$free['number']])
        ->and($one['schemes']['skipped'][0])->toMatchArray(['number' => $cash['number'], 'reason' => 'not_stacked']);

    // Stacked: both. The paid line keeps its price and carries the cash-back; the free line is at 0.
    trustedOrgRule($this->w->c1, 'trade_schemes.stack_schemes', true);
    $both = ($this->order)($this->d1, [[$this->soap, 20]]);
    $freeLine = collect($both['lines'])->firstWhere('is_free', true);
    expect(($this->paid)($both, $this->soap))->toMatchArray(['unit_price_minor' => 9000, 'scheme_discount_minor' => 0, 'schemes' => [['id' => $cash['id'], 'kind' => 'cash_back', 'minor' => 180]]])
        ->and($freeLine)->toMatchArray(['item_id' => $this->soap['id'], 'quantity_milli' => 2000, 'unit_price_minor' => 0, 'scheme_discount_minor' => 9000, 'amount_minor' => 0])
        ->and($both['total_minor'])->toBe(180000)
        ->and(collect($both['schemes']['applied'])->sum('cost_minor'))->toBe(21600);

    // Sent and delivered: 22 soaps go out; the budget has spent 216.00 (free goods 180.00, cash-back 36.00), once only.
    $sent = ($this->ds)($this->manager, "orders/{$both['id']}/submit", ['base_version' => $both['version']])->assertOk()->json('data');
    expect($sent['status'])->toBe('confirmed')->and($sent['lines'])->toHaveCount(2);
    $delivery = ($this->ds)($keeper, "orders/{$both['id']}/deliveries", ['base_version' => $sent['version']])->assertCreated()->json('data');
    expect(app(Stock::class)->onHand($this->w->c1, $this->depot['id'], [$this->soap['id']])[$this->soap['id']])->toBe(78000);
    $after = ($this->tsGet)($this->manager, "budgets/{$budget['id']}")->assertOk()->json('data');
    expect($after)->toMatchArray(['spent_minor' => 21600, 'left_minor' => 478400, 'used_bp' => 432])
        ->and(collect($after['schemes'])->keyBy('number')[$free['number']]['spent_by_kind'])->toBe(['free' => 18000])
        ->and(collect($after['schemes'])->keyBy('number')[$cash['number']]['spent_by_kind'])->toBe(['cash_back' => 3600]);
    expect(app(Accruals::class)->fromDelivery($this->w->c1, $delivery['delivery_id']))->toBe(0);

    // The budget cannot go below what it has spent; closing it is audited.
    $this->asToken($this->manager)->patchJson(($this->url)('trade-schemes', "budgets/{$budget['id']}"), ['base_version' => $after['version'], 'amount_minor' => 20000])
        ->assertUnprocessable()->assertJsonPath('code', 'below_accrued');
    ($this->ts)($this->manager, "budgets/{$budget['id']}/close", ['base_version' => $after['version']])->assertOk()->assertJsonPath('data.status', 'closed');
    expect(AuditLog::query()->where('action', 'trade_schemes.budget_close')->exists())->toBeTrue();
});

it('checks the budget (warn, block), needs every item of a combo, and caps discounts by rule level', function () {
    $budget = ($this->ts)($this->manager, 'budgets', ['name' => ['en' => 'Small'], 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'amount_minor' => 10000])->assertCreated()->json('data');
    ($this->scheme)(['name' => ['en' => 'Soap 10+1'], 'kind' => 'free_goods', 'budget_id' => $budget['id'], 'items' => [['item_id' => $this->soap['id']]],
        'slabs' => [['threshold' => 10000, 'free_item_id' => $this->soap['id'], 'free_quantity_milli' => 1000, 'repeat' => true]]]);

    // Warn (default): 2 free soaps (180.00) over a 100.00 budget still go, marked over budget. Block: nothing is given.
    expect(($this->order)($this->d1, [[$this->soap, 20]])['schemes']['applied'][0]['over_budget'])->toBeTrue();
    trustedOrgRule($this->w->c1, 'trade_schemes.budget_check', 'block');
    $blocked = ($this->order)($this->d1, [[$this->soap, 20]]);
    expect($blocked['lines'])->toHaveCount(1)
        ->and($blocked['schemes']['skipped'][0])->toMatchArray(['reason' => 'budget_used_up', 'budget_left_minor' => 10000]);

    // Combo: 10 soaps and 5 oils together get 10 % off both; 4 oils is not the combo.
    ($this->scheme)(['name' => ['en' => 'Soap + oil'], 'kind' => 'combo', 'items' => [['item_id' => $this->soap['id'], 'min_quantity_milli' => 10000], ['item_id' => $this->oil['id'], 'min_quantity_milli' => 5000]],
        'slabs' => [['threshold' => 1, 'discount_bp' => 1000]]]);
    ($this->ts)($this->manager, 'schemes', ['name' => ['en' => 'Bad combo'], 'kind' => 'combo', 'basis' => 'quantity', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
        'items' => [['item_id' => $this->soap['id']]], 'slabs' => [['threshold' => 1, 'discount_bp' => 500]]])->assertUnprocessable()->assertJsonValidationErrors('items.0.min_quantity_milli');
    $combo = ($this->order)($this->d1, [[$this->soap, 10], [$this->oil, 5]]);
    expect(($this->paid)($combo, $this->soap)['unit_price_minor'])->toBe(8100)->and(($this->paid)($combo, $this->oil)['unit_price_minor'])->toBe(16200);
    $short = ($this->order)($this->d1, [[$this->soap, 10], [$this->oil, 4]]);
    expect(($this->paid)($short, $this->oil)['unit_price_minor'])->toBe(18000)
        ->and(collect($short['schemes']['skipped'])->pluck('reason')->all())->toContain('combo_incomplete');

    // Rule hierarchy: the group caps discounts at 8 % (the combo now gives 7.20 off soap) and a 10 % slab cannot be saved; the company may allow 12 %.
    trustedOrgRule($this->w->g1, 'trade_schemes.max_discount_pct', 8);
    expect(($this->paid)(($this->order)($this->d1, [[$this->soap, 10], [$this->oil, 5]]), $this->soap)['unit_price_minor'])->toBe(8280);
    $tenPct = ['name' => ['en' => 'Ten'], 'kind' => 'slab_discount', 'basis' => 'quantity', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'slabs' => [['threshold' => 1000, 'discount_bp' => 1000]]];
    ($this->ts)($this->manager, 'schemes', $tenPct)->assertUnprocessable()->assertJsonValidationErrors('slabs');
    trustedOrgRule($this->w->c1, 'trade_schemes.max_discount_pct', 12);
    ($this->ts)($this->manager, 'schemes', $tenPct)->assertCreated();
});

it('keeps schemes to territories, the portal to what it was given, permissions, the module, and the company and partner', function () {
    $scheme = ($this->scheme)(['name' => ['en' => 'Mirpur 5%'], 'kind' => 'slab_discount', 'territory_id' => $this->t1['id'], 'slabs' => [['threshold' => 10000, 'discount_bp' => 500]]]);
    expect($scheme)->toMatchArray(['for' => 'group', 'territory_name' => 'T-MIRPUR name']);

    // Only dealers of Mirpur get it; the officer sees Rahim's schemes, not Pallabi's dealer.
    $rahim = ($this->order)($this->d1, [[$this->soap, 20]]);
    expect(($this->paid)($rahim, $this->soap)['unit_price_minor'])->toBe(8550)
        ->and(($this->paid)(($this->order)($this->d2, [[$this->soap, 20]]), $this->soap)['unit_price_minor'])->toBe(9000);
    expect(collect(($this->tsGet)($this->officer, "dealers/{$this->d1['id']}/schemes")->assertOk()->json('data'))->pluck('number')->all())->toBe([$scheme['number']]);
    ($this->tsGet)($this->officer, "dealers/{$this->d2['id']}/schemes")->assertNotFound()->assertJsonPath('code', 'dealer_not_found');

    // DL-4b lookups: the officer chooses only from the dealers it looks after; territories and items with trade_schemes.view alone.
    $look = ($this->tsGet)($this->officer, 'lookups')->assertOk()->json('data');
    expect(collect($look['dealers'])->pluck('name')->all())->toBe(['Rahim Traders'])
        ->and(collect($look['territories'])->pluck('name')->all())->toContain('T-MIRPUR name')
        ->and($look)->toMatchArray(['currency' => 'BDT', 'max_discount_pct' => 20, 'budget_check' => 'warn']);
    expect(collect(($this->tsGet)($this->officer, 'items?q=SOAP')->assertOk()->json('data'))->pluck('sku')->all())->toBe(['SOAP-100']);

    // Portal: Rahim's owner sees what the order was given, without budget notes or schemes left out.
    $owner = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle($this->w->c1, $owner, MembershipType::Portal, AccessScope::Own);
    $membership = OrganizationMembership::query()->where('user_id', $owner->id)->where('organization_id', $this->w->c1->id)->sole();
    $link = (new PortalLink)->forceFill([
        'organization_id' => $this->w->c1->id, 'membership_id' => $membership->id, 'user_id' => $owner->id,
        'subject_type' => DealerSubjects::KEY, 'subject_id' => $this->d1['id'], 'relation' => 'self', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ]);
    $link->save();
    $sent = ($this->ds)($this->manager, "orders/{$rahim['id']}/submit", ['base_version' => $rahim['version']])->assertOk()->json('data');
    $portal = orgToken($owner, $this->w->c1);
    $this->withHeader('Origin', config('app.url'));
    $seen = $this->asToken($portal)->getJson("/api/portal/dealer-sales/orders?record={$link->id}&order={$sent['id']}")->assertOk()->json('data');
    expect($seen['schemes']['applied'][0])->toEqual(['scheme_id' => $scheme['id'], 'number' => $scheme['number'], 'name' => 'Mirpur 5%', 'kind' => 'slab_discount', 'cost_minor' => 9000])
        ->and($seen['schemes']['skipped'])->toBe([]);
    ($this->tsGet)($portal, 'schemes')->assertForbidden();

    // Permissions: the officer reads but cannot make; without a trade schemes permission nothing.
    ($this->ts)($this->officer, 'schemes', ['name' => ['en' => 'Mine'], 'kind' => 'cash_back', 'basis' => 'value', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'])->assertForbidden();
    ($this->ts)($this->officer, 'budgets', ['name' => ['en' => 'Mine'], 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'amount_minor' => 1000])->assertForbidden();
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_sales.view'], 'Sales only')), $this->w->c1);
    ($this->tsGet)($hr, 'schemes')->assertForbidden();
    ($this->tsGet)($hr, 'lookups')->assertForbidden();

    // Another company of the same partner, and another partner's client: not found; their lists empty.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'trade_schemes.view', 'trade_schemes.edit', 'trade_schemes.approve'], 'Elsewhere')), $this->w->c2);
    ($this->tsGet)($c2, "schemes/{$scheme['id']}")->assertNotFound();
    ($this->tsGet)($c2, "schemes/{$scheme['id']}", $this->w->c2)->assertNotFound();
    ($this->ts)($c2, "schemes/{$scheme['id']}/end", ['base_version' => $scheme['version']], $this->w->c2)->assertNotFound();
    expect(($this->tsGet)($c2, 'schemes', $this->w->c2)->assertOk()->json('data'))->toBe([]);
    ($this->tsGet)($c2, 'lookups')->assertNotFound();
    expect(($this->tsGet)($c2, 'items?q=SOAP', $this->w->c2)->assertOk()->json('data'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['dealer_network.view', 'dealer_sales.view', 'trade_schemes.view'], 'Other partner')), $this->w->c4);
    ($this->tsGet)($c4, 'schemes')->assertNotFound();
    expect(($this->tsGet)($c4, 'schemes', $this->w->c4)->assertOk()->json('data'))->toBe([]);

    // Module off at the group: the API is refused and orders get no scheme; data kept.
    toggles()->disable($this->w->g1, 'trade_schemes', 'Test', confirm: true);
    ($this->tsGet)($this->manager, 'schemes')->assertForbidden();
    ($this->tsGet)($this->manager, 'lookups')->assertForbidden();
    expect(($this->paid)(($this->order)($this->d1, [[$this->soap, 20]]), $this->soap)['unit_price_minor'])->toBe(9000);
    toggles()->enable($this->w->g1, 'trade_schemes', 'Test');
    expect(($this->tsGet)($this->manager, 'schemes')->assertOk()->json('meta.total'))->toBe(1);
});

it('sets dealer targets by value or item, has them approved by someone else, and counts deliveries less returns as achievement', function () {
    ($this->credit)($this->d1);
    $base = ['name' => ['en' => 'December push'], 'basis' => 'value', 'period' => 'monthly', 'starts_on' => '2026-12-10'];
    // Validation: unknown fields, a dealer twice for the same thing, an unknown item; an empty target cannot be sent.
    ($this->ts)($this->manager, 'targets', [...$base, 'colour' => 'red'])->assertUnprocessable()->assertJsonValidationErrors('colour');
    ($this->ts)($this->manager, 'targets', [...$base, 'lines' => [['dealer_id' => $this->d1['id'], 'amount' => 1000], ['dealer_id' => $this->d1['id'], 'amount' => 2000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.1');
    ($this->ts)($this->manager, 'targets', [...$base, 'lines' => [['dealer_id' => $this->d1['id'], 'item_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'amount' => 1000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.item_id');
    $empty = ($this->ts)($this->manager, 'targets', $base)->assertCreated()->json('data');
    ($this->ts)($this->manager, "targets/{$empty['id']}/submit", ['base_version' => $empty['version']])->assertUnprocessable()->assertJsonPath('code', 'no_target_lines');
    ($this->ts)($this->officer, 'targets', $base)->assertForbidden();

    // The month of the day given; per dealer all items, or one item.
    $made = ($this->ts)($this->manager, 'targets', [...$base, 'lines' => [
        ['dealer_id' => $this->d1['id'], 'amount' => 200000],
        ['dealer_id' => $this->d1['id'], 'item_id' => $this->oil['id'], 'amount' => 100000],
        ['dealer_id' => $this->d2['id'], 'amount' => 100000],
    ]])->assertCreated()->json('data');
    expect($made)->toMatchArray(['number' => 'TGT-2026-0002', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'status' => 'draft'])
        ->and($made['lines'])->toHaveCount(3)->and(collect($made['lines'])->sum('achieved'))->toBe(0);
    $sent = ($this->ts)($this->manager, "targets/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');
    ($this->ts)($this->manager, "targets/{$made['id']}/approve", ['base_version' => $sent['version']])->assertForbidden();
    $target = ($this->ts)($this->approver, "targets/{$made['id']}/approve", ['base_version' => $sent['version']])->assertOk()->json('data');
    expect($target['status'])->toBe('active')->and(AuditLog::query()->where('action', 'trade_schemes.target_approve')->where('target_id', $made['id'])->exists())->toBeTrue();

    // 10 soaps (900.00) and 5 oils (900.00) delivered to Rahim: 90 % of both lines.
    $delivery = ($this->deliver)($this->d1, [[$this->soap, 10], [$this->oil, 5]]);
    $lines = fn (string $token = '') => collect(($this->tsGet)($token ?: $this->manager, "targets/{$made['id']}")->assertOk()->json('data.lines'))
        ->map(fn (array $line) => [$line['dealer_id'], $line['item_id'], $line['achieved'], $line['achievement_bp']])->all();
    expect($lines())->toBe([[$this->d1['id'], null, 180000, 9000], [$this->d1['id'], $this->oil['id'], 90000, 9000], [$this->d2['id'], null, 0, 0]]);

    // 2 oils sent back: off both lines. The officer sees only Rahim's lines.
    ($this->giveBack)($delivery['delivery_id'], $this->oil, 2);
    expect($lines())->toBe([[$this->d1['id'], null, 144000, 7200], [$this->d1['id'], $this->oil['id'], 54000, 5400], [$this->d2['id'], null, 0, 0]])
        ->and($lines($this->officer))->toHaveCount(2);

    // An active target is closed by an approver only.
    ($this->ts)($this->manager, "targets/{$made['id']}/close", ['base_version' => $target['version']])->assertForbidden();
    ($this->ts)($this->approver, "targets/{$made['id']}/close", ['base_version' => $target['version']])->assertOk()->assertJsonPath('data.status', 'closed');
});

it('works out commission on invoiced sales by how much of the target each dealer reached, and settles the claim as a credit note', function () {
    $accountsUser = ($this->dealerAccounts)();
    $accounts = orgToken($accountsUser, $this->w->c1);
    ($this->credit)($this->d1);
    $target = ($this->target)([['dealer_id' => $this->d1['id'], 'amount' => 150000], ['dealer_id' => $this->d2['id'], 'amount' => 100000]]);
    $plan = ['name' => ['en' => 'December commission'], 'target_id' => $target['id'], 'slabs' => [
        ['min_achievement_pct' => 0, 'rate_bp' => 100], ['min_achievement_pct' => 80, 'rate_bp' => 200], ['min_achievement_pct' => 100, 'rate_bp' => 300],
    ]];

    // Commission on collections is off by default (rule); on invoices it takes the target's dates.
    ($this->ts)($this->manager, 'commission-plans', [...$plan, 'basis' => 'collection'])->assertUnprocessable()->assertJsonPath('code', 'basis_off_collection');
    $made = ($this->ts)($this->manager, 'commission-plans', [...$plan, 'basis' => 'invoice'])->assertCreated()->json('data');
    expect($made)->toMatchArray(['number' => 'COM-2026-0001', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'target_number' => $target['number'], 'status' => 'draft'])
        ->and($made['slabs'])->toHaveCount(3);
    $sent = ($this->ts)($this->manager, "commission-plans/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');
    ($this->ts)($this->approver, "commission-plans/{$made['id']}/approve", ['base_version' => $sent['version']])->assertOk()->assertJsonPath('data.status', 'active');

    // Rahim buys 1,800.00 against 1,500.00 (120 %); Pallabi nothing. Not before the month is over, and only by dealer accounts.
    ($this->deliver)($this->d1, [[$this->soap, 10], [$this->oil, 5]]);
    ($this->ts)($accounts, 'commission-runs', ['plan_id' => $made['id']])->assertUnprocessable()->assertJsonPath('code', 'period_open');
    [$accounts] = ($this->nextMonth)([$accountsUser]);
    ($this->ts)($this->manager, 'commission-runs', ['plan_id' => $made['id']])->assertForbidden();
    $run = ($this->ts)($accounts, 'commission-runs', ['plan_id' => $made['id']])->assertCreated()->json('data');
    $byDealer = collect($run['lines'])->keyBy('dealer_id');
    expect($run)->toMatchArray(['number' => 'COMR-2027-0001', 'period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'total_minor' => 5400, 'status' => 'draft'])
        ->and($byDealer[$this->d1['id']])->toMatchArray(['base_minor' => 180000, 'target_amount' => 150000, 'achieved' => 180000, 'achievement_bp' => 12000, 'rate_bp' => 300, 'amount_minor' => 5400])
        ->and($byDealer[$this->d2['id']])->toMatchArray(['base_minor' => 0, 'achievement_bp' => 0, 'rate_bp' => 100, 'amount_minor' => 0]);
    ($this->ts)($accounts, 'commission-runs', ['plan_id' => $made['id']])->assertStatus(409)->assertJsonPath('code', 'run_exists');

    // Sent by dealer accounts, approved by the sales head: Rahim's commission becomes a claim.
    $pending = ($this->ts)($accounts, "commission-runs/{$run['id']}/submit", ['base_version' => $run['version']])->assertOk()->json('data');
    ($this->ts)($accounts, "commission-runs/{$run['id']}/approve", ['base_version' => $pending['version']])->assertForbidden();
    ($this->ts)($this->approver, "commission-runs/{$run['id']}/approve", ['base_version' => $pending['version']])->assertOk()->assertJsonPath('data.status', 'approved');
    $claims = ($this->tsGet)($accounts, "claims?run_id={$run['id']}")->assertOk()->json('data');
    expect($claims)->toHaveCount(1)
        ->and($claims[0])->toMatchArray(['number' => 'CLM-2027-0001', 'kind' => 'commission', 'dealer_id' => $this->d1['id'], 'amount_minor' => 5400, 'status' => 'pending', 'run_number' => $run['number']]);

    // Approved by the sales head, settled by dealer accounts: a draft credit note for Rahim; the amount never changes.
    $claim = ($this->ts)($this->approver, "claims/{$claims[0]['id']}/approve", ['base_version' => $claims[0]['version']])->assertOk()->json('data');
    ($this->ts)($this->approver, "claims/{$claim['id']}/settle", ['base_version' => $claim['version']])->assertForbidden();
    $settled = ($this->ts)($accounts, "claims/{$claim['id']}/settle", ['base_version' => $claim['version']])->assertOk()->json('data');
    expect($settled['status'])->toBe('settled')->and($settled['credit_note_id'])->not->toBeNull()->and($settled['amount_minor'])->toBe(5400)
        ->and(AuditLog::query()->where('action', 'trade_schemes.claim_settle')->where('target_id', $claim['id'])->exists())->toBeTrue();
});

it('claims cash-back when a scheme ends, takes returned goods off it, and keeps commission bases to their rules', function () {
    $accountsUser = ($this->dealerAccounts)();
    $accounts = orgToken($accountsUser, $this->w->c1);
    ($this->credit)($this->d1);

    // 2 % cash-back on 1,800.00 is 36.00; 5 soaps back take 9.00 off.
    $cash = ($this->scheme)(['name' => ['en' => 'Cash-back 2%'], 'kind' => 'cash_back', 'basis' => 'value', 'slabs' => [['threshold' => 100000, 'cash_back_bp' => 200]]]);
    $delivery = ($this->deliver)($this->d1, [[$this->soap, 20]]);
    ($this->giveBack)($delivery['delivery_id'], $this->soap, 5);
    expect(($this->tsGet)($this->manager, "schemes/{$cash['id']}")->json('data.spent_by_kind'))->toBe(['cash_back' => 2700]);
    ($this->ts)($accounts, "schemes/{$cash['id']}/claims")->assertStatus(409)->assertJsonPath('code', 'wrong_status');

    // Ended: the dealer's cash-back becomes one claim, made by the system; asking again finds nothing more.
    ($this->ts)($this->approver, "schemes/{$cash['id']}/end", ['base_version' => $cash['version']])->assertOk();
    $claims = ($this->tsGet)($accounts, "claims?scheme_id={$cash['id']}")->assertOk()->json('data');
    expect($claims)->toHaveCount(1)->and($claims[0])->toMatchArray(['kind' => 'cash_back', 'dealer_id' => $this->d1['id'], 'amount_minor' => 2700, 'status' => 'pending', 'created_by' => null]);
    ($this->ts)($accounts, "schemes/{$cash['id']}/claims")->assertUnprocessable()->assertJsonPath('code', 'nothing_to_claim');

    // Sent back needs a reason; whoever approved cannot settle.
    ($this->ts)($this->approver, "claims/{$claims[0]['id']}/reject", ['base_version' => $claims[0]['version']])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $both = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_network.view_all', 'trade_schemes.view', 'trade_schemes.approve', 'trade_schemes.settle'], 'Finance head')), $this->w->c1);
    $claim = ($this->ts)($both, "claims/{$claims[0]['id']}/approve", ['base_version' => $claims[0]['version']])->assertOk()->json('data');
    ($this->ts)($both, "claims/{$claim['id']}/settle", ['base_version' => $claim['version']])->assertForbidden()->assertJsonPath('code', 'own_settlement');
    ($this->ts)($accounts, "claims/{$claim['id']}/settle", ['base_version' => $claim['version']])->assertOk()->assertJsonPath('data.status', 'settled');

    // Rules at the company: invoices off, collections on. Without a target one flat rate.
    trustedOrgRule($this->w->c1, 'trade_schemes.commission_on_invoice', 'inactive');
    trustedOrgRule($this->w->c1, 'trade_schemes.commission_on_collection', 'active');
    $plan = ['name' => ['en' => 'Mirpur collections'], 'territory_id' => $this->t1['id'], 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'slabs' => [['min_achievement_pct' => 0, 'rate_bp' => 150]]];
    ($this->ts)($this->manager, 'commission-plans', [...$plan, 'basis' => 'invoice'])->assertUnprocessable()->assertJsonPath('code', 'basis_off_invoice');
    ($this->ts)($this->manager, 'commission-plans', [...$plan, 'basis' => 'collection', 'slabs' => [['min_achievement_pct' => 0, 'rate_bp' => 100], ['min_achievement_pct' => 50, 'rate_bp' => 200]]])
        ->assertUnprocessable()->assertJsonValidationErrors('slabs');
    $made = ($this->ts)($this->manager, 'commission-plans', [...$plan, 'basis' => 'collection'])->assertCreated()->json('data');
    $sent = ($this->ts)($this->manager, "commission-plans/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');
    ($this->ts)($this->approver, "commission-plans/{$made['id']}/approve", ['base_version' => $sent['version']])->assertOk();

    // Cash from Rahim (Mirpur) and Pallabi; only Mirpur counts.
    foreach ([[$this->d1, 100000], [$this->d2, 50000]] as [$dealer, $amount]) {
        ($this->ds)($accounts, 'collections', ['dealer_id' => $dealer['id'], 'method' => 'cash', 'amount_minor' => $amount, 'collected_on' => '2026-12-03'])->assertCreated();
    }
    [$accounts] = ($this->nextMonth)([$accountsUser]);
    ($this->ts)($accounts, 'commission-runs', ['plan_id' => $made['id'], 'period_from' => '2026-11-01', 'period_to' => '2026-12-31'])->assertUnprocessable()->assertJsonValidationErrors('period_from');
    $run = ($this->ts)($accounts, 'commission-runs', ['plan_id' => $made['id'], 'period_from' => '2026-12-01', 'period_to' => '2026-12-31'])->assertCreated()->json('data');
    expect($run['lines'])->toHaveCount(1)
        ->and($run['lines'][0])->toMatchArray(['dealer_id' => $this->d1['id'], 'base_minor' => 100000, 'target_amount' => null, 'achievement_bp' => null, 'rate_bp' => 150, 'amount_minor' => 1500]);
});

it('keeps targets and claims to territories, the portal to its own dealer, permissions, the module, and the company and partner', function () {
    $target = ($this->target)([['dealer_id' => $this->d1['id'], 'amount' => 200000], ['dealer_id' => $this->d2['id'], 'amount' => 100000]]);
    expect(collect(($this->tsGet)($this->officer, "targets/{$target['id']}")->assertOk()->json('data.lines'))->pluck('dealer_id')->all())->toBe([$this->d1['id']]);

    // Portal: Rahim's owner sees Rahim's line of the target and its claims, no staff or other dealers.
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
    $seen = $this->asToken($portal)->getJson("/api/portal/trade-schemes?record={$link->id}")->assertOk()->json('data');
    expect($seen['dealer']['id'])->toBe($this->d1['id'])->and($seen['targets'])->toHaveCount(1)
        ->and($seen['targets'][0]['lines'])->toBe([['item_id' => null, 'sku' => null, 'item_name' => null, 'category_id' => null, 'category_name' => null, 'amount' => 200000, 'achieved' => 0, 'achievement_bp' => 0]])
        ->and($seen['claims'])->toBe([]);
    $this->asToken($portal)->getJson('/api/portal/trade-schemes?record=01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
    // DL-4b-2: the dealer opens it from its record in the portal.
    $pages = collect(app(ModuleRegistry::class)->get('trade_schemes')->portalPages);
    expect($pages->pluck('route')->all())->toBe(['/portal/trade-schemes/{record}'])->and($pages->first()['subject'])->toBe(DealerSubjects::KEY);
    ($this->tsGet)($portal, 'targets')->assertForbidden();
    $this->asToken($this->manager)->getJson("/api/portal/trade-schemes?record={$link->id}")->assertNotFound();

    // Permissions: the officer reads but cannot make or approve; without a trade schemes permission nothing.
    ($this->ts)($this->officer, "targets/{$target['id']}/close", ['base_version' => $target['version']])->assertForbidden();
    ($this->ts)($this->officer, 'commission-plans', ['name' => ['en' => 'Mine'], 'basis' => 'invoice', 'target_id' => $target['id']])->assertForbidden();
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_sales.view'], 'Sales only')), $this->w->c1);
    ($this->tsGet)($hr, 'targets')->assertForbidden();
    ($this->tsGet)($hr, 'claims')->assertForbidden();

    // Another company of the same partner, and another partner's client: not found; their lists empty.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'trade_schemes.view', 'trade_schemes.approve', 'trade_schemes.settle'], 'Elsewhere')), $this->w->c2);
    ($this->tsGet)($c2, "targets/{$target['id']}")->assertNotFound();
    ($this->tsGet)($c2, "targets/{$target['id']}", $this->w->c2)->assertNotFound();
    ($this->ts)($c2, "targets/{$target['id']}/close", ['base_version' => $target['version']], $this->w->c2)->assertNotFound();
    expect(($this->tsGet)($c2, 'targets', $this->w->c2)->assertOk()->json('data'))->toBe([])
        ->and(($this->tsGet)($c2, 'claims', $this->w->c2)->assertOk()->json('data'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['dealer_network.view', 'dealer_sales.view', 'trade_schemes.view'], 'Other partner')), $this->w->c4);
    ($this->tsGet)($c4, 'targets')->assertNotFound();
    expect(($this->tsGet)($c4, 'commission-plans', $this->w->c4)->assertOk()->json('data'))->toBe([]);

    // Module off at the group: staff and portal are refused; data kept.
    toggles()->disable($this->w->g1, 'trade_schemes', 'Test', confirm: true);
    ($this->tsGet)($this->manager, 'targets')->assertForbidden();
    $this->asToken($portal)->getJson("/api/portal/trade-schemes?record={$link->id}")->assertForbidden();
    toggles()->enable($this->w->g1, 'trade_schemes', 'Test');
    expect(($this->tsGet)($this->manager, 'targets')->assertOk()->json('meta.total'))->toBe(1);
});

/*
 * DL-5a-1: flash offers. A scheme open by the time with a quantity set aside
 * and a most per dealer; claims first come, first served and held for the
 * dealer; given on orders only on what is held; used up on delivery; given
 * back when not ordered in time or by staff; notices to the dealers' portal
 * members and their staff; rules, scope, portal, permissions, module off and
 * isolation.
 */
it('makes a flash offer, takes claims within the caps, gives it only on what is held, and uses it up on delivery', function () {
    $flash = ['name' => ['en' => 'Soap flash'], 'is_flash' => true, 'kind' => 'slab_discount', 'basis' => 'quantity', 'items' => [['item_id' => $this->soap['id']]],
        'starts_at' => '2026-12-04T04:00:00Z', 'ends_at' => '2026-12-05T04:00:00Z', 'total_cap_milli' => 30000, 'dealer_cap_milli' => 20000,
        'slabs' => [['threshold' => 1000, 'discount_bp' => 1000]]];

    // Validation: a price off or free goods only, at most flash_max_hours (72) long, a dealer's most within the whole, times needed.
    ($this->ts)($this->manager, 'schemes', [...$flash, 'kind' => 'cash_back', 'slabs' => [['threshold' => 1000, 'cash_back_bp' => 500]]])->assertUnprocessable()->assertJsonValidationErrors('kind');
    ($this->ts)($this->manager, 'schemes', [...$flash, 'ends_at' => '2026-12-07T05:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    ($this->ts)($this->manager, 'schemes', [...$flash, 'dealer_cap_milli' => 40000])->assertUnprocessable()->assertJsonValidationErrors('dealer_cap_milli');
    ($this->ts)($this->manager, 'schemes', [...$flash, 'starts_at' => null, 'total_cap_milli' => null])->assertUnprocessable()->assertJsonValidationErrors(['starts_at', 'total_cap_milli']);

    $offer = ($this->scheme)($flash);
    expect($offer)->toMatchArray(['is_flash' => true, 'status' => 'active', 'total_cap_milli' => 30000, 'dealer_cap_milli' => 20000])
        ->and($offer['starts_at'])->toStartWith('2026-12-04T04:00:00');

    // Live with its countdown and the stock on hand; nobody gets it without a claim.
    $live = ($this->tsGet)($this->manager, 'flash-offers')->assertOk()->json('data.0');
    expect($live)->toMatchArray(['id' => $offer['id'], 'state' => 'live', 'left_milli' => 30000, 'seconds_left' => 86400, 'on_hand_milli' => 100000]);
    expect(($this->paid)(($this->order)($this->d1, [[$this->soap, 20]]), $this->soap)['unit_price_minor'])->toBe(9000);

    // Claims: the same op_id once; a dealer's most; what is left in all.
    $claim = ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d1['id'], 'quantity_milli' => 15000, 'op_id' => 'tab-1:f-1'])->assertCreated()->json('data');
    ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d1['id'], 'quantity_milli' => 15000, 'op_id' => 'tab-1:f-1'])->assertOk()->assertJsonPath('data.id', $claim['id']);
    expect($claim)->toMatchArray(['status' => 'held', 'quantity_milli' => 15000, 'left_milli' => 15000, 'via' => 'staff', 'dealer_name' => 'Rahim Traders'])
        ->and(AuditLog::query()->where('action', 'trade_schemes.flash_claimed')->where('target_id', $claim['id'])->exists())->toBeTrue();
    ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d1['id'], 'quantity_milli' => 10000])->assertStatus(409)
        ->assertJsonPath('code', 'flash_dealer_cap')->assertJsonFragment(['message' => 'This dealer can claim only 5 more of this offer.']);
    ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d2['id'], 'quantity_milli' => 20000])->assertStatus(409)->assertJsonPath('code', 'flash_sold_out');
    ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d2['id'], 'quantity_milli' => 15000, 'unknown' => 1])->assertUnprocessable()->assertJsonValidationErrors('unknown');
    ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d2['id'], 'quantity_milli' => 15000])->assertCreated();
    expect(($this->tsGet)($this->manager, 'flash-offers')->json('data.0.left_milli'))->toBe(0);

    // 20 soaps for Rahim: 10 % off on the 15 held, spread over the line (675 of 9000 each).
    $order = ($this->order)($this->d1, [[$this->soap, 20]]);
    expect(($this->paid)($order, $this->soap))->toMatchArray(['unit_price_minor' => 8325, 'scheme_discount_minor' => 675])
        ->and($order['schemes']['applied'][0])->toMatchArray(['scheme_id' => $offer['id'], 'cost_minor' => 13500]);
    expect(collect(($this->tsGet)($this->manager, "dealers/{$this->d1['id']}/flash-offers")->assertOk()->json('data'))->first())
        ->toMatchArray(['held_milli' => 15000, 'may_claim_milli' => 0]);

    // Delivered: the claim is used up, the cost accrued; the next order gets nothing.
    ($this->credit)($this->d1);
    $delivery = ($this->deliver)($this->d1, [[$this->soap, 20]]);
    $claims = collect(($this->tsGet)($this->manager, "schemes/{$offer['id']}/flash-claims")->assertOk()->json('data'))->keyBy('dealer_id');
    expect($claims[$this->d1['id']])->toMatchArray(['status' => 'used', 'used_milli' => 15000, 'left_milli' => 0])
        ->and(app(Accruals::class)->totals($this->w->c1, 'scheme_id', [$offer['id']])[$offer['id']])->toBe(13500);
    // The same delivery is never counted twice.
    expect(app(FlashOffers::class)->useFromDelivery($this->w->c1, $delivery['delivery_id']))->toBe(0)
        ->and(app(SchemeBooks::class)->query(FlashClaimUse::class, $this->w->c1)->where('delivery_id', $delivery['delivery_id'])->count())->toBe(1);
    expect(($this->paid)(($this->order)($this->d1, [[$this->soap, 20]]), $this->soap)['unit_price_minor'])->toBe(9000);
});

it('gives back claims not ordered in time, keeps flash offers to their rules, dealers, the portal, permissions, the module and the company', function () {
    // Rahim's owner in the portal before the offer goes live, to be told.
    $owner = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle($this->w->c1, $owner, MembershipType::Portal, AccessScope::Own);
    $membership = OrganizationMembership::query()->where('user_id', $owner->id)->where('organization_id', $this->w->c1->id)->sole();
    $link = (new PortalLink)->forceFill([
        'organization_id' => $this->w->c1->id, 'membership_id' => $membership->id, 'user_id' => $owner->id,
        'subject_type' => DealerSubjects::KEY, 'subject_id' => $this->d1['id'], 'relation' => 'self', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ]);
    $link->save();

    // Rule hierarchy: the company shortens flash offers to 12 hours.
    $flash = ['name' => ['en' => 'Mirpur flash'], 'is_flash' => true, 'kind' => 'slab_discount', 'basis' => 'quantity', 'territory_id' => $this->t1['id'],
        'items' => [['item_id' => $this->soap['id']]], 'starts_at' => '2026-12-04T04:00:00Z', 'ends_at' => '2026-12-06T04:00:00Z', 'total_cap_milli' => 10000,
        'slabs' => [['threshold' => 1000, 'discount_bp' => 1000]]];
    orgRule($this->w->c1, 'trade_schemes.flash_max_hours', 12);
    ($this->ts)($this->manager, 'schemes', $flash)->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    orgRule($this->w->c1, 'trade_schemes.flash_max_hours', 72);
    $offer = ($this->scheme)($flash);
    $mine = ($this->scheme)([...$flash, 'name' => ['en' => 'Pallabi only'], 'territory_id' => null, 'dealer_id' => $this->d2['id']]);

    // Told: the officer who looks after Mirpur and Rahim's portal member (to its own page).
    $told = NotificationDelivery::query()->where('notification_key', 'trade_schemes.flash_offer')->get();
    expect($told->pluck('user_id')->unique()->sort()->values()->all())->toBe(collect([$this->officerUser->id, $owner->id])->sort()->values()->all());

    // Only dealers it is for; the officer reads but cannot claim, and sees only its dealers.
    ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d2['id'], 'quantity_milli' => 1000])->assertForbidden()->assertJsonPath('code', 'flash_not_for_dealer');
    ($this->ts)($this->officer, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d1['id'], 'quantity_milli' => 1000])->assertForbidden();
    ($this->tsGet)($this->officer, "dealers/{$this->d2['id']}/flash-offers")->assertNotFound();

    // Portal: its own live offers; claims for itself only (no dealer from the body), an offer for another dealer is not found.
    $portal = orgToken($owner, $this->w->c1);
    $this->withHeader('Origin', config('app.url'));
    $seen = $this->asToken($portal)->getJson("/api/portal/trade-schemes/flash-offers?record={$link->id}")->assertOk()->json('data');
    expect(collect($seen)->pluck('id')->all())->toBe([$offer['id']])->and($seen[0])->toMatchArray(['may_claim_milli' => 10000, 'held_milli' => 0])
        ->and($seen[0])->not->toHaveKeys(['budget_id', 'note', 'created_by']);
    $claimUrl = fn (string $id) => "/api/portal/trade-schemes/flash-offers/{$id}/claim?record={$link->id}";
    $this->asToken($portal)->postJson($claimUrl($offer['id']), ['quantity_milli' => 4000, 'dealer_id' => $this->d2['id']])->assertUnprocessable()->assertJsonValidationErrors('dealer_id');
    $this->asToken($portal)->postJson($claimUrl($mine['id']), ['quantity_milli' => 1000])->assertNotFound();
    $got = $this->asToken($portal)->postJson($claimUrl($offer['id']), ['quantity_milli' => 4000, 'op_id' => 'p-1'])->assertCreated()->json('data');
    expect($got['claim'])->toMatchArray(['status' => 'held', 'quantity_milli' => 4000])->and($got['offer'])->toMatchArray(['held_milli' => 4000, 'left_milli' => 6000]);
    ($this->tsGet)($portal, 'flash-offers')->assertForbidden();

    // Staff give a claim back; it returns to the offer.
    $staff = ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d1['id'], 'quantity_milli' => 3000])->assertCreated()->json('data');
    ($this->ts)($this->manager, "flash-claims/{$staff['id']}/release", ['base_version' => $staff['version']])->assertOk()->assertJsonPath('data.status', 'released');
    ($this->ts)($this->manager, "flash-claims/{$staff['id']}/release", ['base_version' => $staff['version']])->assertStatus(409);
    expect(($this->tsGet)($this->manager, 'flash-offers')->json('data.0.left_milli'))->toBe(6000);

    // Not ordered within flash_claim_hold_hours (24): the hourly job gives it back.
    $this->travelTo(CarbonImmutable::parse('2026-12-05 05:00:00', 'UTC'));
    $this->artisan('trade-schemes:expire-flash-claims')->assertSuccessful();
    $this->manager = orgToken($this->managerUser, $this->w->c1);
    $portal = orgToken($owner, $this->w->c1);
    expect(collect(($this->tsGet)($this->manager, "schemes/{$offer['id']}/flash-claims")->json('data'))->pluck('status')->sort()->values()->all())->toBe(['expired', 'released'])
        ->and(($this->tsGet)($this->manager, 'flash-offers')->json('data.0.left_milli'))->toBe(10000);

    // Rule off: no new offers, no claims.
    trustedOrgRule($this->w->c1, 'trade_schemes.flash_offers', false);
    ($this->ts)($this->manager, "schemes/{$offer['id']}/flash-claims", ['dealer_id' => $this->d1['id'], 'quantity_milli' => 1000])->assertUnprocessable()->assertJsonPath('code', 'flash_off');
    ($this->ts)($this->manager, 'schemes', [...$flash, 'starts_at' => '2026-12-05T06:00:00Z', 'ends_at' => '2026-12-05T10:00:00Z'])->assertUnprocessable()->assertJsonPath('code', 'flash_off');

    // Another company of the same partner and another partner's client: not found.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'trade_schemes.view', 'trade_schemes.edit'], 'Elsewhere')), $this->w->c2);
    ($this->tsGet)($c2, "schemes/{$offer['id']}/flash-claims", $this->w->c2)->assertNotFound();
    ($this->ts)($c2, "flash-claims/{$staff['id']}/release", ['base_version' => 2], $this->w->c2)->assertNotFound();
    expect(($this->tsGet)($c2, 'flash-offers', $this->w->c2)->assertOk()->json('data'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['dealer_network.view', 'dealer_sales.view', 'trade_schemes.view'], 'Other partner')), $this->w->c4);
    ($this->tsGet)($c4, 'flash-offers')->assertNotFound();

    // Module off at the group: refused, data kept.
    toggles()->disable($this->w->g1, 'trade_schemes', 'Test', confirm: true);
    ($this->tsGet)($this->manager, 'flash-offers')->assertForbidden();
    $this->asToken($portal)->getJson("/api/portal/trade-schemes/flash-offers?record={$link->id}")->assertForbidden();
});
