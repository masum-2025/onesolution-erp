<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Portal\DealerSubjects;
use Modules\DealerSales\Events\DealerCreditChanged;
use Modules\DealerSales\Events\PriceListActivated;
use Modules\DealerSales\Models\Deposit;

/*
 * DL-1a: dealer sales part 1. Price lists made as drafts, approved by
 * someone else, never changed once active (a copy replaces them); the most
 * specific list wins (dealer → territory, nearest first, with tier first →
 * tier → everyone) with the price waterfall and dealer margin; credit limit
 * and days raised only with approval, lowered and held at once; the credit
 * check (block / warn / off by rule) against what the dealer owes in
 * Accounting; security deposits append-only; territory scope, the dealer
 * portal, permissions, module off, rule hierarchy and company and partner
 * isolation.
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
    $this->managerUser = staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage', 'dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deposits'], 'Sales head'));
    $this->manager = orgToken($this->managerUser, $c1);
    $this->pricer = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_sales.view', 'dealer_sales.edit'], 'Pricing officer')), $c1);
    $this->approverUser = staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.approve', 'dealer_sales.view', 'dealer_sales.approve'], 'Approver'));
    $this->approver = orgToken($this->approverUser, $c1);
    $this->officerUser = staffWithRoles($c1, makeRole($c1, ['dealer_network.view', 'dealer_network.edit', 'dealer_sales.view', 'dealer_sales.edit'], 'Territory officer'));
    $this->officer = orgToken($this->officerUser, $c1);

    $this->url = fn (string $module, string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/{$module}/{$path}";
    $this->api = fn (string $path, $unit = null) => ($this->url)('dealer-sales', $path, $unit);
    $this->post = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->api)($path, $unit), $data);
    $this->patch = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->patchJson(($this->api)($path, $unit), $data);
    $this->get = fn (string $token, string $path, $unit = null) => $this->asToken($token)->getJson(($this->api)($path, $unit));
    $this->dn = fn (string $path, array $data = []) => $this->asToken($this->manager)->postJson(($this->url)('dealer-network', $path), $data);

    // The network: Z → R → A → T-MIRPUR / T-PALLABI; the officer looks after T-MIRPUR only.
    ($this->dn)('presets/distribution/apply')->assertOk();
    $setup = $this->asToken($this->manager)->getJson(($this->url)('dealer-network', 'setup'))->json('data');
    $levels = collect($setup['levels'])->keyBy('code');
    $this->tiers = collect($setup['tiers'])->keyBy('code');
    $territory = fn (string $level, string $code, ?array $parent) => ($this->dn)('territories', [
        'level_id' => $levels[$level]['id'], 'parent_id' => $parent['id'] ?? null, 'code' => $code, 'name' => ['en' => "{$code} name"],
    ])->assertCreated()->json('data');
    $zone = $territory('zone', 'Z', null);
    $region = $territory('region', 'R', $zone);
    $this->area = $territory('area', 'A', $region);
    $this->t1 = $territory('territory', 'T-MIRPUR', $this->area);
    $this->t2 = $territory('territory', 'T-PALLABI', $this->area);
    ($this->dn)('assignments', ['user_id' => $this->officerUser->id, 'territory_id' => $this->t1['id']])->assertCreated();
    $dealer = function (string $name, array $territory, string $tier, array $data = []) {
        $made = ($this->dn)('dealers', ['territory_id' => $territory['id'], 'tier_id' => $this->tiers[$tier]['id'], 'name' => $name, ...$data])->assertCreated()->json('data');
        $sent = ($this->dn)("dealers/{$made['id']}/submit", ['base_version' => $made['version']])->assertOk()->json('data');

        return $this->asToken($this->approver)->postJson(($this->url)('dealer-network', "dealers/{$made['id']}/approve"), ['base_version' => $sent['version']])->assertOk()->json('data');
    };
    $this->d1 = $dealer('Rahim Traders', $this->t1, 'distributor', ['phone' => '01712345678']);
    $this->d2 = $dealer('Pallabi Agency', $this->t2, 'dealer');

    // Items in Inventory.
    $keeper = orgToken(staffWithRoles($c1, makeRole($c1, ['inventory.view', 'inventory.manage'], 'Store keeper')), $c1);
    $pcs = $this->asToken($keeper)->postJson(($this->url)('inventory', 'units'), ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0])->assertCreated()->json('data');
    $item = fn (string $sku, string $name) => $this->asToken($keeper)->postJson(($this->url)('inventory', 'items'), ['sku' => $sku, 'name' => ['en' => $name], 'unit_id' => $pcs['id'], 'kind' => 'stock'])->assertCreated()->json('data');
    $this->soap = $item('SOAP-100', 'Soap 100 g');
    $this->oil = $item('OIL-1L', 'Soybean oil 1 L');

    $this->line = fn (array $item, int $list, int $dealer, ?int $retail = null) => ['item_id' => $item['id'], 'list_price_minor' => $list, 'dealer_price_minor' => $dealer, 'retail_price_minor' => $retail];
    $this->list = fn (array $data = [], ?string $token = null) => ($this->post)($token ?? $this->pricer, 'price-lists', [
        'name' => ['en' => 'Trade prices', 'bn' => 'ট্রেড দাম'], 'starts_on' => '2026-11-01', 'lines' => [($this->line)($this->soap, 10000, 9000, 11000)], ...$data,
    ]);
    $this->step = fn (string $token, array $list, string $step, array $data = []) => ($this->post)($token, "price-lists/{$list['id']}/{$step}", ['base_version' => $list['version'], ...$data]);
    $this->active = function (array $data = []) {
        $sent = ($this->step)($this->pricer, ($this->list)($data)->assertCreated()->json('data'), 'submit')->assertOk()->json('data');

        return ($this->step)($this->approver, $sent, 'approve')->assertOk()->json('data');
    };
    $this->change = fn (string $token, array $dealer, array $data) => ($this->post)($token, "dealers/{$dealer['id']}/credit-requests", ['reason' => 'Monthly review', ...$data]);
});

it('makes a price list as a draft, has it approved by someone else, and replaces it only by an approved copy', function () {
    Event::fake([PriceListActivated::class]);
    // Prices must make sense; each item once, only the company's items; a dealer list names nobody else; no unknown fields.
    ($this->list)(['lines' => [($this->line)($this->soap, 9000, 10000)]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.dealer_price_minor');
    ($this->list)(['lines' => [($this->line)($this->soap, 10000, 9000, 8000)]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.retail_price_minor');
    ($this->list)(['lines' => [($this->line)($this->soap, 1, 1), ($this->line)($this->soap, 2, 2)]])->assertUnprocessable()->assertJsonValidationErrors('lines.1.item_id');
    ($this->list)(['lines' => [['item_id' => str_repeat('A', 26), 'list_price_minor' => 1, 'dealer_price_minor' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.item_id');
    ($this->list)(['lines' => [[...($this->line)($this->soap, 1, 1), 'cost_minor' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0');
    ($this->list)(['dealer_id' => $this->d1['id'], 'tier_id' => $this->tiers['dealer']['id']])->assertUnprocessable()->assertJsonValidationErrors('tier_id');
    ($this->list)(['ends_on' => '2026-10-01'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    ($this->list)(['discount_pct' => 5])->assertUnprocessable()->assertJsonValidationErrors('discount_pct');

    $draft = ($this->list)(['op_id' => 'tab-1:pl-1'])->assertCreated()->json('data');
    expect($draft)->toMatchArray(['number' => 'PL-2026-0001', 'status' => 'draft', 'currency' => 'BDT', 'for' => 'all', 'version' => 1])
        ->and($draft['lines'][0])->toMatchArray(['sku' => 'SOAP-100', 'item_name' => 'Soap 100 g', 'dealer_price_minor' => 9000])
        ->and($draft['can'])->toMatchArray(['edit' => true, 'submit' => true, 'approve' => false]);
    expect(($this->list)(['op_id' => 'tab-1:pl-1'])->assertOk()->json('data.id'))->toBe($draft['id']);

    // An empty list cannot be sent; the pricer cannot approve; the one who made or sent it cannot either.
    $empty = ($this->list)(['lines' => []])->json('data');
    ($this->step)($this->pricer, $empty, 'submit')->assertUnprocessable()->assertJsonPath('code', 'no_lines');
    $sent = ($this->step)($this->pricer, $draft, 'submit')->assertOk()->json('data');
    ($this->step)($this->pricer, $sent, 'approve')->assertForbidden();
    $own = ($this->step)($this->manager, ($this->list)([], $this->manager)->json('data'), 'submit')->json('data');
    ($this->step)($this->manager, $own, 'approve')->assertForbidden()->assertJsonPath('code', 'own_approval');

    // Sent back with a reason, changed (a draft again), sent and approved.
    ($this->step)($this->approver, $sent, 'reject')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $back = ($this->step)($this->approver, $sent, 'reject', ['reason' => 'Soap price too low'])->assertOk()->json('data');
    expect($back)->toMatchArray(['status' => 'rejected', 'status_reason' => 'Soap price too low']);
    $fixed = ($this->patch)($this->pricer, "price-lists/{$draft['id']}", ['base_version' => $back['version'], 'lines' => [($this->line)($this->soap, 10000, 9200, 11000), ($this->line)($this->oil, 20000, 18000)]])->assertOk()->json('data');
    expect($fixed)->toMatchArray(['status' => 'draft'])->and($fixed['lines'])->toHaveCount(2);
    ($this->patch)($this->pricer, "price-lists/{$draft['id']}", ['base_version' => $back['version'], 'note' => 'late'])->assertConflict()->assertJsonPath('code', 'version_conflict');
    $active = ($this->step)($this->approver, ($this->step)($this->pricer, $fixed, 'submit')->json('data'), 'approve')->assertOk()->json('data');
    expect($active)->toMatchArray(['status' => 'active', 'approved_by' => $this->approverUser->name]);
    Event::assertDispatched(PriceListActivated::class, fn ($event) => $event->priceListId === $draft['id'] && $event->replacedId === null);

    // Active: not changed; a copy is changed and, once approved, archives it.
    ($this->patch)($this->pricer, "price-lists/{$draft['id']}", ['base_version' => $active['version'], 'note' => 'x'])->assertConflict()->assertJsonPath('code', 'wrong_status');
    ($this->step)($this->pricer, $active, 'archive')->assertForbidden();
    $copy = ($this->step)($this->pricer, $active, 'copy')->assertCreated()->json('data');
    expect($copy)->toMatchArray(['number' => 'PL-2026-0004', 'status' => 'draft', 'replaces_id' => $draft['id'], 'starts_on' => '2026-11-26'])->and($copy['lines'])->toHaveCount(2);
    $copy = ($this->patch)($this->pricer, "price-lists/{$copy['id']}", ['base_version' => 1, 'lines' => [($this->line)($this->soap, 10500, 9500, 11500)]])->json('data');
    ($this->step)($this->approver, ($this->step)($this->pricer, $copy, 'submit')->json('data'), 'approve')->assertOk();
    expect(($this->get)($this->pricer, "price-lists/{$draft['id']}")->json('data.status'))->toBe('archived')
        ->and(collect(($this->get)($this->pricer, 'price-lists?status=active')->json('data'))->pluck('id')->all())->toBe([$copy['id']]);
    Event::assertDispatched(PriceListActivated::class, fn ($event) => $event->priceListId === $copy['id'] && $event->replacedId === $draft['id']);

    expect(AuditLog::query()->where('action', 'dealer_sales.price_list_approve')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'dealer_sales.price_list_archive')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'dealer_sales.price_list_updated')->first()->new_values['lines'])->toHaveCount(2);
});

it('prices each dealer from the most specific list running today, with the price waterfall and margin', function () {
    ($this->active)(['lines' => [($this->line)($this->soap, 10000, 9000, 11000), ($this->line)($this->oil, 20000, 18000)]]);
    ($this->active)(['tier_id' => $this->tiers['distributor']['id'], 'lines' => [($this->line)($this->soap, 10000, 8800, 11000)]]);
    ($this->active)(['territory_id' => $this->area['id'], 'lines' => [($this->line)($this->soap, 10000, 8700, 11000)]]);
    ($this->active)(['territory_id' => $this->t1['id'], 'tier_id' => $this->tiers['distributor']['id'], 'lines' => [($this->line)($this->soap, 10000, 8600, 11000)]]);
    ($this->active)(['territory_id' => $this->t1['id'], 'lines' => [($this->line)($this->soap, 10000, 8650, 11000)]]);
    ($this->active)(['dealer_id' => $this->d1['id'], 'starts_on' => '2026-12-01', 'lines' => [($this->line)($this->soap, 10000, 8000, 11000)]]);
    ($this->active)(['dealer_id' => $this->d1['id'], 'starts_on' => '2026-10-01', 'ends_on' => '2026-11-25', 'lines' => [($this->line)($this->soap, 10000, 8100, 11000)]]);
    // A draft never prices.
    ($this->list)(['dealer_id' => $this->d1['id'], 'lines' => [($this->line)($this->soap, 10000, 1, 11000)]])->assertCreated();

    $prices = fn (array $dealer, string $query = '') => collect(($this->get)($this->manager, "dealers/{$dealer['id']}/prices{$query}")->assertOk()->json('data'))->keyBy('sku');
    $d1 = $prices($this->d1);
    // T-MIRPUR with the distributor tier beats T-MIRPUR alone, the area, the tier and everyone; oil only in the list for everyone.
    expect($d1['SOAP-100'])->toMatchArray([
        'price_list_number' => 'PL-2026-0004', 'list_price_minor' => 10000, 'trade_discount_minor' => 1400, 'trade_discount_bp' => 1400,
        'dealer_price_minor' => 8600, 'scheme_discount_minor' => 0, 'net_price_minor' => 8600, 'retail_price_minor' => 11000,
        'margin_minor' => 2400, 'margin_bp' => 2181,
    ])->and($d1['OIL-1L'])->toMatchArray(['price_list_number' => 'PL-2026-0001', 'net_price_minor' => 18000, 'margin_minor' => null]);
    // Pallabi (dealer tier, T-PALLABI): the area list.
    expect($prices($this->d2)['SOAP-100']['dealer_price_minor'])->toBe(8700)
        // From 1 December the dealer's own list.
        ->and($prices($this->d1, '?on=2026-12-01')['SOAP-100']['dealer_price_minor'])->toBe(8000)
        ->and($prices($this->d1, "?item_id={$this->oil['id']}")->keys()->all())->toBe(['OIL-1L']);
});

it('raises credit only with approval, lowers and holds at once, and checks orders against what the dealer owes', function () {
    Event::fake([DealerCreditChanged::class]);
    $credit = fn (array $dealer, ?string $token = null) => ($this->get)($token ?? $this->manager, "dealers/{$dealer['id']}/credit")->assertOk()->json('data');
    expect($credit($this->d1)['credit'])->toMatchArray(['currency' => 'BDT', 'limit_minor' => 0, 'credit_days' => 30, 'credit_days_source' => 'rule', 'on_hold' => false, 'check_mode' => 'warn']);

    // Raising: waits; one open change per dealer; the officer cannot approve; nobody approves their own.
    ($this->change)($this->officer, $this->d1, ['kind' => 'terms'])->assertUnprocessable()->assertJsonValidationErrors('new_limit_minor');
    ($this->change)($this->officer, $this->d1, ['kind' => 'hold', 'new_limit_minor' => 5])->assertUnprocessable()->assertJsonValidationErrors('new_limit_minor');
    $asked = ($this->change)($this->officer, $this->d1, ['kind' => 'terms', 'new_limit_minor' => 50000000, 'new_credit_days' => 45, 'op_id' => 'tab-1:cr-1'])->assertCreated()->json('data');
    expect($asked['request'])->toMatchArray(['status' => 'pending', 'old_limit_minor' => 0, 'new_limit_minor' => 50000000, 'old_credit_days' => 30, 'new_credit_days' => 45])
        ->and($asked['credit']['limit_minor'])->toBe(0);
    expect(($this->change)($this->officer, $this->d1, ['kind' => 'terms', 'new_limit_minor' => 1, 'op_id' => 'tab-1:cr-1'])->assertOk()->json('data.request.id'))->toBe($asked['request']['id']);
    ($this->change)($this->manager, $this->d1, ['kind' => 'hold'])->assertConflict()->assertJsonPath('code', 'already_pending');
    $request = $asked['request'];
    ($this->post)($this->officer, "credit-requests/{$request['id']}/approve", ['base_version' => 1])->assertForbidden();
    ($this->post)($this->manager, "credit-requests/{$request['id']}/cancel", ['base_version' => 1])->assertForbidden()->assertJsonPath('code', 'not_yours');
    expect(collect(($this->get)($this->approver, 'credit-requests?status=pending')->json('data'))->pluck('dealer_name')->all())->toBe(['Rahim Traders']);
    ($this->post)($this->approver, "credit-requests/{$request['id']}/approve", ['base_version' => 1])->assertOk()->assertJsonPath('data.status', 'approved');
    expect($credit($this->d1)['credit'])->toMatchArray(['limit_minor' => 50000000, 'credit_days' => 45, 'credit_days_source' => 'dealer']);
    Event::assertDispatchedTimes(DealerCreditChanged::class, 1);

    // Own request by someone who may approve: still someone else.
    $mine = ($this->change)($this->manager, $this->d2, ['kind' => 'terms', 'new_limit_minor' => 100000])->json('data.request');
    ($this->post)($this->manager, "credit-requests/{$mine['id']}/approve", ['base_version' => 1])->assertForbidden()->assertJsonPath('code', 'own_approval');
    ($this->post)($this->approver, "credit-requests/{$mine['id']}/reject", ['base_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('reason');
    ($this->post)($this->approver, "credit-requests/{$mine['id']}/reject", ['base_version' => 1, 'reason' => 'Pays late'])->assertOk()->assertJsonPath('data.decision_note', 'Pays late');

    // Lowering takes effect at once; the same values are no change.
    $lower = ($this->change)($this->officer, $this->d1, ['kind' => 'terms', 'new_limit_minor' => 40000000])->assertCreated()->json('data');
    expect($lower['request']['status'])->toBe('approved')->and($lower['credit']['limit_minor'])->toBe(40000000);
    ($this->change)($this->officer, $this->d1, ['kind' => 'terms', 'new_limit_minor' => 40000000, 'new_credit_days' => 45])->assertUnprocessable()->assertJsonPath('code', 'no_change');

    // The check: limit 400,000.00 less what the dealer owes (an invoice of 300,000.00).
    $party = Dealer::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->whereKey($this->d1['id'])->value('acc_party_id');
    $clerk = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['accounting.view', 'accounting.sell'], 'Clerk')), $this->w->c1);
    $this->asToken($clerk)->postJson(($this->url)('accounting', 'documents'), [
        'type' => 'invoice', 'party_id' => $party, 'issue_date' => '2026-11-26', 'submit' => true,
        'lines' => [['description' => 'Soap', 'quantity' => '1', 'unit_price_minor' => 30000000, 'account_id' => accountId($this->w->c1, '4100')]],
    ])->assertCreated();
    $check = fn (int $amount) => ($this->get)($this->officer, "dealers/{$this->d1['id']}/credit-check?amount_minor={$amount}")->assertOk()->json('data');
    expect($check(5000000))->toMatchArray(['owed_minor' => 30000000, 'available_minor' => 10000000, 'result' => 'ok', 'short_minor' => 0])
        ->and($check(15000000))->toMatchArray(['result' => 'warn', 'because' => 'over_limit', 'short_minor' => 5000000]);
    trustedOrgRule($this->w->c1, 'dealer_sales.credit_check', 'block');
    expect($check(15000000))->toMatchArray(['result' => 'block', 'check_mode' => 'block']);
    trustedOrgRule($this->w->c1, 'dealer_sales.credit_check', 'off');
    expect($check(15000000)['result'])->toBe('ok');

    // A hold stops credit at once, even with the check off; lifting it waits for approval.
    $held = ($this->change)($this->officer, $this->d1, ['kind' => 'hold', 'reason' => 'Cheque bounced'])->assertCreated()->json('data');
    expect($held['request']['status'])->toBe('approved')->and($held['credit'])->toMatchArray(['on_hold' => true, 'hold_reason' => 'Cheque bounced']);
    expect($check(1))->toMatchArray(['result' => 'block', 'because' => 'on_hold']);
    ($this->change)($this->officer, $this->d1, ['kind' => 'hold'])->assertConflict()->assertJsonPath('code', 'already_on_hold');
    $release = ($this->change)($this->officer, $this->d1, ['kind' => 'release', 'reason' => 'Paid in cash'])->json('data.request');
    expect($release['status'])->toBe('pending');
    ($this->post)($this->officer, "credit-requests/{$release['id']}/cancel", ['base_version' => 1])->assertOk()->assertJsonPath('data.status', 'cancelled');
    $release = ($this->change)($this->officer, $this->d1, ['kind' => 'release', 'reason' => 'Paid in cash'])->json('data.request');
    ($this->post)($this->approver, "credit-requests/{$release['id']}/approve", ['base_version' => 1])->assertOk();
    expect($credit($this->d1)['credit']['on_hold'])->toBeFalse()
        ->and(($this->change)($this->officer, $this->d1, ['kind' => 'release'])->assertConflict()->json('code'))->toBe('not_on_hold')
        ->and(AuditLog::query()->where('action', 'dealer_sales.credit_changed')->count())->toBe(4);
});

it('keeps security deposits as entries that are only added, never more out than in', function () {
    $deposit = fn (array $data, ?string $token = null) => ($this->post)($token ?? $this->manager, "dealers/{$this->d1['id']}/deposits", ['entry_on' => '2026-11-26', ...$data]);
    $deposit(['kind' => 'received', 'amount_minor' => 10000000])->assertUnprocessable()->assertJsonValidationErrors('method');
    $deposit(['kind' => 'received', 'amount_minor' => 0, 'method' => 'bank'])->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    $deposit(['kind' => 'received', 'amount_minor' => 1, 'method' => 'bank', 'entry_on' => '2026-11-27'])->assertUnprocessable()->assertJsonValidationErrors('entry_on');
    $deposit(['kind' => 'received', 'amount_minor' => 1, 'method' => 'bank'], $this->pricer)->assertForbidden();

    $in = $deposit(['kind' => 'received', 'amount_minor' => 10000000, 'method' => 'bank', 'reference' => 'DBBL-778', 'op_id' => 'tab-1:dp-1'])->assertCreated()->json('data');
    expect($in['balance_minor'])->toBe(10000000)
        ->and($deposit(['kind' => 'received', 'amount_minor' => 10000000, 'method' => 'bank', 'op_id' => 'tab-1:dp-1'])->assertOk()->json('data.balance_minor'))->toBe(10000000);
    $deposit(['kind' => 'refunded', 'amount_minor' => 15000000, 'method' => 'bank'])->assertUnprocessable()->assertJsonPath('code', 'deposit_short');
    $out = $deposit(['kind' => 'refunded', 'amount_minor' => 4000000, 'method' => 'cheque'])->assertCreated()->json('data');
    expect($out['balance_minor'])->toBe(6000000)->and($out['entries'][0])->toMatchArray(['kind' => 'refunded', 'amount_minor' => -4000000, 'recorded_by' => $this->managerUser->name]);

    // Undoing the money received would leave less than nothing; undoing the refund is fine, once.
    $received = collect($out['entries'])->firstWhere('kind', 'received');
    $refund = collect($out['entries'])->firstWhere('kind', 'refunded');
    ($this->post)($this->manager, "dealers/{$this->d1['id']}/deposits/{$received['id']}/reverse", ['reason' => 'Wrong dealer'])->assertUnprocessable()->assertJsonPath('code', 'deposit_short');
    ($this->post)($this->manager, "dealers/{$this->d1['id']}/deposits/{$refund['id']}/reverse")->assertUnprocessable()->assertJsonValidationErrors('reason');
    $undone = ($this->post)($this->manager, "dealers/{$this->d1['id']}/deposits/{$refund['id']}/reverse", ['reason' => 'Cheque not given'])->assertCreated()->json('data');
    expect($undone['balance_minor'])->toBe(10000000)->and(collect($undone['entries'])->firstWhere('id', $refund['id'])['is_reversed'])->toBeTrue();
    ($this->post)($this->manager, "dealers/{$this->d1['id']}/deposits/{$refund['id']}/reverse", ['reason' => 'Again'])->assertConflict()->assertJsonPath('code', 'already_reversed');
    ($this->post)($this->manager, "dealers/{$this->d2['id']}/deposits/{$refund['id']}/reverse", ['reason' => 'Other dealer'])->assertNotFound();

    // Never changed or removed in the database either.
    $entry = Deposit::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->whereKey($received['id'])->first();
    expect(fn () => $entry->forceFill(['amount_minor' => 1])->save())->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(AuditLog::query()->where('action', 'like', 'dealer_sales.deposit_%')->count())->toBe(3);
});

it('keeps dealer sales to territories, the dealer portal to its own dealer, permissions, the module, rules by unit, and the company and partner', function () {
    ($this->change)($this->manager, $this->d2, ['kind' => 'terms', 'new_limit_minor' => 100000]);
    ($this->change)($this->manager, $this->d1, ['kind' => 'terms', 'new_limit_minor' => 200000]);
    // The officer (T-MIRPUR only) never reaches Pallabi.
    ($this->get)($this->officer, "dealers/{$this->d2['id']}/credit")->assertNotFound()->assertJsonPath('code', 'dealer_not_found');
    ($this->change)($this->officer, $this->d2, ['kind' => 'hold'])->assertNotFound();
    ($this->get)($this->officer, "dealers/{$this->d2['id']}/prices")->assertNotFound();
    ($this->list)(['dealer_id' => $this->d2['id']], $this->officer)->assertNotFound();
    expect(collect(($this->get)($this->officer, 'credit-requests')->json('data'))->pluck('dealer_id')->all())->toBe([$this->d1['id']])
        ->and(($this->get)($this->officer, 'credit-requests')->json('meta.total'))->toBe(1)
        ->and(($this->get)($this->manager, 'credit-requests')->json('meta.total'))->toBe(2);

    // Rules by unit: the company sets 60 days; a branch dealer follows the branch's 15.
    orgRule($this->w->c1, 'dealer_sales.default_credit_days', 60);
    $branchDealer = $this->asToken($this->manager)->postJson(($this->url)('dealer-network', 'dealers'), ['unit_id' => $this->w->b1->id, 'territory_id' => $this->t1['id'], 'tier_id' => $this->tiers['retailer']['id'], 'parent_dealer_id' => $this->d1['id'], 'name' => 'Corner Shop'])->assertCreated()->json('data');
    orgRule($this->w->b1, 'dealer_sales.default_credit_days', 15);
    expect(($this->get)($this->manager, "dealers/{$this->d2['id']}/credit")->json('data.credit.credit_days'))->toBe(60)
        ->and(($this->get)($this->manager, "dealers/{$branchDealer['id']}/credit")->json('data.credit.credit_days'))->toBe(15)
        ->and(($this->get)($this->manager, 'lookups', $this->w->b1)->json('data'))->toMatchArray(['default_credit_days' => 15, 'credit_check' => 'warn', 'currency' => 'BDT']);

    // Dealer portal: Rahim's owner sees Rahim's prices, credit and deposit, without staff names; nothing of Pallabi.
    ($this->active)();
    ($this->post)($this->manager, "dealers/{$this->d1['id']}/deposits", ['kind' => 'received', 'amount_minor' => 500000, 'method' => 'cash', 'entry_on' => '2026-11-26'])->assertCreated();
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
    $mine = $this->asToken($portal)->getJson("/api/portal/dealer-sales?record={$link->id}")->assertOk()->json('data');
    expect($mine['dealer']['name'])->toBe('Rahim Traders')
        ->and($mine['credit'])->toBe(['currency' => 'BDT', 'limit_minor' => 0, 'owed_minor' => 0, 'available_minor' => 0, 'credit_days' => 60, 'on_hold' => false, 'hold_reason' => null])
        ->and($mine['deposit']['balance_minor'])->toBe(500000)
        ->and($mine['deposit']['entries'][0]['recorded_by'])->toBeNull()
        ->and($mine['prices'][0])->toMatchArray(['sku' => 'SOAP-100', 'net_price_minor' => 9000]);
    $this->asToken($portal)->getJson('/api/portal/dealer-sales?record='.str_repeat('A', 26))->assertNotFound();
    $this->asToken($portal)->getJson(($this->api)("dealers/{$this->d1['id']}/credit"))->assertForbidden();
    $this->asToken($this->manager)->getJson("/api/portal/dealer-sales?record={$link->id}")->assertNotFound();

    // No dealer sales permission: refused.
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_network.view_all'], 'Network only')), $this->w->c1);
    ($this->get)($hr, 'price-lists')->assertForbidden();
    ($this->get)($hr, "dealers/{$this->d1['id']}/credit")->assertForbidden();
    ($this->list)([], $hr)->assertForbidden();

    // Another company of the same partner, and another partner's client: not found; their lists stay empty.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deposits'], 'Elsewhere')), $this->w->c2);
    ($this->get)($c2, "dealers/{$this->d1['id']}/credit")->assertNotFound();
    ($this->get)($c2, "dealers/{$this->d1['id']}/credit", $this->w->c2)->assertNotFound();
    ($this->change)($c2, $this->d1, ['kind' => 'hold'])->assertNotFound();
    ($this->post)($c2, "dealers/{$this->d1['id']}/deposits", ['kind' => 'received', 'amount_minor' => 1, 'method' => 'cash', 'entry_on' => '2026-11-26'], $this->w->c2)->assertNotFound();
    $request = ($this->get)($this->manager, 'credit-requests')->json('data.0');
    ($this->post)($c2, "credit-requests/{$request['id']}/approve", ['base_version' => 1], $this->w->c2)->assertNotFound();
    ($this->post)($c2, 'price-lists', ['name' => ['en' => 'Stolen'], 'starts_on' => '2026-11-01', 'dealer_id' => $this->d1['id']], $this->w->c2)->assertNotFound()->assertJsonPath('code', 'dealer_not_found');
    expect(($this->get)($c2, 'price-lists', $this->w->c2)->json('data'))->toBe([])
        ->and(($this->get)($c2, 'credit-requests', $this->w->c2)->json('data'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view'], 'Other partner')), $this->w->c4);
    ($this->get)($c4, 'price-lists')->assertNotFound();
    expect(($this->get)($c4, 'price-lists', $this->w->c4)->assertOk()->json('data'))->toBe([]);

    // Module off at the group: refused; data kept.
    toggles()->disable($this->w->g1, 'dealer_sales', 'Test', confirm: true);
    ($this->get)($this->manager, 'price-lists')->assertForbidden();
    ($this->change)($this->manager, $this->d1, ['kind' => 'hold'])->assertForbidden();
    $this->asToken($portal)->getJson("/api/portal/dealer-sales?record={$link->id}")->assertForbidden();
    toggles()->enable($this->w->g1, 'dealer_sales', 'Test');
    expect(($this->get)($this->manager, 'price-lists')->assertOk()->json('meta.total'))->toBe(1);
});

it('finds items to put on a price list for someone who may change lists, and links the dealer portal page', function () {
    // DL-1b: the screens' item search (by SKU or name, the company's active items only).
    expect(collect(($this->get)($this->pricer, 'items?q=soap')->assertOk()->json('data'))->pluck('sku')->all())->toBe(['SOAP-100'])
        ->and(collect(($this->get)($this->pricer, 'items?q=soybean')->json('data'))->pluck('sku')->all())->toBe(['OIL-1L'])
        ->and(($this->get)($this->pricer, 'items')->json('data'))->toHaveCount(2)
        ->and(array_keys(($this->get)($this->pricer, 'items?q=soap')->json('data.0')))->toBe(['id', 'sku', 'name', 'sale_price_minor']);
    // Reading alone is not enough; another company sees none of these items.
    ($this->get)($this->approver, 'items')->assertForbidden();
    $other = orgToken(createMember($this->w->c2), $this->w->c2);
    setUpBooks($this, $other, $this->w->c2, ['template' => 'retail'])->assertCreated();
    expect(($this->get)($other, 'items?q=soap', $this->w->c2)->assertOk()->json('data'))->toBe([]);
    // Module off: 403.
    toggles()->disable($this->w->g1, 'dealer_sales', 'Test', confirm: true);
    ($this->get)($this->pricer, 'items')->assertForbidden();

    // The dealer opens its prices and credit from its record in the portal.
    $pages = collect(app(ModuleRegistry::class)->get('dealer_sales')->portalPages);
    expect($pages->pluck('route')->all())->toBe(['/portal/dealer-sales/{record}'])
        ->and($pages->first()['subject'])->toBe(DealerSubjects::KEY);
});
