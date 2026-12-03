<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Carbon\CarbonImmutable;
use Modules\DealerNetwork\Portal\DealerSubjects;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Services\Accruals;

/*
 * DL-4a-1: trade schemes part 1. Schemes (slab discount, free goods,
 * cash-back, combo) made, sent and approved by someone else; given when
 * Dealer sales prices an order (highest slab reached, most generous first,
 * stacking and the discount cap by rule); trade budgets with what the
 * schemes cost accrued on delivery, and the budget check (warn / block);
 * territory scope, the portal, permissions, module off, rule hierarchy and
 * company and partner isolation.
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
    $this->manager = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage', ...$sales, 'inventory.view', 'inventory.manage', 'trade_schemes.view', 'trade_schemes.edit', 'trade_schemes.budget'], 'Trade marketing')), $c1);
    $this->approver = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.approve', 'dealer_sales.view', 'dealer_sales.approve', 'trade_schemes.view', 'trade_schemes.approve'], 'Sales head')), $c1);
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

    // Another company of the same partner, and another partner's client: not found; their lists empty.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'trade_schemes.view', 'trade_schemes.edit', 'trade_schemes.approve'], 'Elsewhere')), $this->w->c2);
    ($this->tsGet)($c2, "schemes/{$scheme['id']}")->assertNotFound();
    ($this->tsGet)($c2, "schemes/{$scheme['id']}", $this->w->c2)->assertNotFound();
    ($this->ts)($c2, "schemes/{$scheme['id']}/end", ['base_version' => $scheme['version']], $this->w->c2)->assertNotFound();
    expect(($this->tsGet)($c2, 'schemes', $this->w->c2)->assertOk()->json('data'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['dealer_network.view', 'dealer_sales.view', 'trade_schemes.view'], 'Other partner')), $this->w->c4);
    ($this->tsGet)($c4, 'schemes')->assertNotFound();
    expect(($this->tsGet)($c4, 'schemes', $this->w->c4)->assertOk()->json('data'))->toBe([]);

    // Module off at the group: the API is refused and orders get no scheme; data kept.
    toggles()->disable($this->w->g1, 'trade_schemes', 'Test', confirm: true);
    ($this->tsGet)($this->manager, 'schemes')->assertForbidden();
    expect(($this->paid)(($this->order)($this->d1, [[$this->soap, 20]]), $this->soap)['unit_price_minor'])->toBe(9000);
    toggles()->enable($this->w->g1, 'trade_schemes', 'Test');
    expect(($this->tsGet)($this->manager, 'schemes')->assertOk()->json('meta.total'))->toBe(1);
});
