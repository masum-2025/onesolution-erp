<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Modules\Accounting\Services\Customers;
use Modules\DealerSales\Events\CollectionBounced;
use Modules\DealerSales\Events\CollectionReceived;
use Modules\DealerSales\Models\DealerCollection;

/*
 * DL-3a-1: money collected from dealers. Cash, a wallet or a bank deposit
 * clears at once; a cheque is received, deposited, then cleared (never by
 * its collector) or bounced. Cleared money goes to the dealer's posted
 * invoices oldest due first (a receipt each), the rest waits on account
 * and is applied when the books post an invoice; a bounce voids the
 * receipts and may charge the fee rule. Same op_id once; methods by rule;
 * the slip on the private disk behind a signed link; permissions,
 * territories, module off, and company and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    $c1 = $this->w->c1;
    foreach ([$c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'distribution'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['crm', 'accounting', 'inventory', 'dealer_network', 'dealer_sales'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    orgRule($c1, 'dealer_network.require_kyc_before_approval', false);
    orgRule($c1, 'dealer_sales.mfs_providers', ['bkash', 'nagad']);
    $this->owner = orgToken(createMember($c1), $c1);
    setUpBooks($this, $this->owner, $c1, ['template' => 'retail'])->assertCreated();

    $network = ['dealer_network.view', 'dealer_network.view_all'];
    $this->manager = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage', 'dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deliver', 'inventory.view', 'inventory.manage'], 'Sales head')), $c1);
    $this->approver = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_network.approve', 'dealer_sales.view', 'dealer_sales.approve'], 'Approver')), $c1);
    $this->officerUser = staffWithRoles($c1, makeRole($c1, ['dealer_network.view', 'dealer_sales.view', 'dealer_sales.collect'], 'Sales officer'));
    $this->officer = orgToken($this->officerUser, $c1);
    $this->clerk = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_sales.view', 'dealer_sales.collect', 'dealer_sales.clear'], 'Credit clerk')), $c1);
    $this->viewer = orgToken(staffWithRoles($c1, makeRole($c1, [...$network, 'dealer_sales.view'], 'Viewer')), $c1);

    $this->url = fn (string $module, string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/{$module}/{$path}";
    $this->post = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->url)('dealer-sales', $path, $unit), $data);
    $this->get = fn (string $token, string $path, $unit = null) => $this->asToken($token)->getJson(($this->url)('dealer-sales', $path, $unit));
    $this->dn = fn (string $path, array $data = []) => $this->asToken($this->manager)->postJson(($this->url)('dealer-network', $path), $data);

    // Two territories: the officer looks after T-MIRPUR only.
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

    // Stock, a price list (soap: dealer price 90.00) and generous credit.
    $inv = fn (string $path, array $data) => $this->asToken($this->manager)->postJson(($this->url)('inventory', $path), $data)->assertCreated()->json('data');
    $pcs = $inv('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->depot = $inv('warehouses', ['code' => 'DEPOT', 'name' => ['en' => 'Mirpur depot'], 'unit_id' => $c1->id]);
    $this->soap = $inv('items', ['sku' => 'SOAP-100', 'name' => ['en' => 'Soap 100 g'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    $receipt = $inv('documents', ['type' => 'receipt', 'warehouse_id' => $this->depot['id'], 'document_date' => '2026-11-20', 'lines' => [
        ['item_id' => $this->soap['id'], 'quantity_milli' => 100000, 'unit_cost_minor' => 6000],
    ]]);
    $this->asToken($this->manager)->postJson(($this->url)('inventory', "documents/{$receipt['id']}/post"), ['base_version' => $receipt['version']])->assertOk();
    $list = ($this->post)($this->manager, 'price-lists', ['name' => ['en' => 'Trade'], 'starts_on' => '2026-11-01',
        'lines' => [['item_id' => $this->soap['id'], 'list_price_minor' => 10000, 'dealer_price_minor' => 9000, 'retail_price_minor' => 11000]]])->assertCreated()->json('data');
    $sent = ($this->post)($this->manager, "price-lists/{$list['id']}/submit", ['base_version' => $list['version']])->assertOk()->json('data');
    ($this->post)($this->approver, "price-lists/{$list['id']}/approve", ['base_version' => $sent['version']])->assertOk();
    $asked = ($this->post)($this->manager, "dealers/{$this->d1['id']}/credit-requests", ['kind' => 'terms', 'new_limit_minor' => 100000000, 'reason' => 'Review'])->json('data.request');
    if ($asked['status'] === 'pending') {
        ($this->post)($this->approver, "credit-requests/{$asked['id']}/approve", ['base_version' => $asked['version']])->assertOk();
    }

    // A delivered order for 10 soaps: a draft invoice of 900.00 in Accounting.
    $this->deliver = function (int $pieces): string {
        $order = ($this->post)($this->manager, 'orders', ['dealer_id' => $this->d1['id'], 'warehouse_id' => $this->depot['id'], 'lines' => [['item_id' => $this->soap['id'], 'quantity_milli' => $pieces * 1000]]])->assertCreated()->json('data');
        $order = ($this->post)($this->manager, "orders/{$order['id']}/submit", ['base_version' => $order['version']])->assertOk()->json('data');
        $done = ($this->post)($this->manager, "orders/{$order['id']}/deliveries", ['base_version' => $order['version']])->assertCreated()->json('data');

        return $done['deliveries'][0]['invoice']['id'];
    };
    // The accountant posts a draft invoice.
    $this->accountant = orgToken(staffWithRoles($c1, makeRole($c1, ['accounting.view', 'accounting.sell'], 'Sales accountant')), $c1);
    $this->postInvoice = function (string $id): void {
        $doc = $this->asToken($this->accountant)->getJson(($this->url)('accounting', "documents/{$id}"))->assertOk()->json('data');
        $this->asToken($this->accountant)->postJson(($this->url)('accounting', "documents/{$id}/submit"), ['base_version' => $doc['version']])->assertOk();
    };
    $this->balance = fn (string $id) => app(Customers::class)->invoices($this->w->c1, [$id])[$id]['balance_minor'];
    $this->collect = fn (string $token, array $data) => ($this->post)($token, 'collections', ['dealer_id' => $this->d1['id'], 'collected_on' => '2026-12-03', ...$data]);
});

it('clears cash and wallet money at once, applies it to posted invoices, and keeps the rest on account until the books post one', function () {
    Event::fake([CollectionReceived::class]);
    $invoice = ($this->deliver)(10);

    // Validation: a cheque needs its bank, number and date; a wallet its provider and transaction; no future day; no unknown fields.
    ($this->collect)($this->officer, ['method' => 'cheque', 'amount_minor' => 1000])->assertUnprocessable()->assertJsonValidationErrors(['bank_name', 'cheque_no', 'cheque_date']);
    ($this->collect)($this->officer, ['method' => 'mfs', 'amount_minor' => 1000])->assertUnprocessable()->assertJsonValidationErrors(['mfs_provider', 'reference']);
    ($this->collect)($this->officer, ['method' => 'mfs', 'amount_minor' => 1000, 'mfs_provider' => 'upay', 'reference' => 'TX1'])->assertUnprocessable()->assertJsonValidationErrors('mfs_provider');
    ($this->collect)($this->officer, ['method' => 'cash', 'amount_minor' => 1000, 'collected_on' => '2026-12-04'])->assertUnprocessable()->assertJsonValidationErrors('collected_on');
    ($this->collect)($this->officer, ['method' => 'cash', 'amount_minor' => 1000, 'status' => 'cleared'])->assertUnprocessable()->assertJsonValidationErrors('status');

    // The invoice is still a draft: 500.00 cash waits on account (same op_id once).
    $cash = ($this->collect)($this->officer, ['method' => 'cash', 'amount_minor' => 50000, 'op_id' => 'sr-1:c-1'])->assertCreated()->json('data');
    expect($cash)->toMatchArray(['number' => 'COL-2026-0001', 'status' => 'cleared', 'applied_minor' => 0, 'on_account_minor' => 50000, 'currency' => 'BDT', 'dealer_name' => 'Rahim Traders']);
    expect(($this->collect)($this->officer, ['method' => 'cash', 'amount_minor' => 50000, 'op_id' => 'sr-1:c-1'])->assertOk()->json('data.id'))->toBe($cash['id']);
    Event::assertDispatchedTimes(CollectionReceived::class, 1);

    // The accountant posts the invoice: the waiting cash goes to it.
    ($this->postInvoice)($invoice);
    $cash = ($this->get)($this->officer, "collections/{$cash['id']}")->assertOk()->json('data');
    expect($cash)->toMatchArray(['applied_minor' => 50000, 'on_account_minor' => 0])
        ->and($cash['allocations'][0])->toMatchArray(['invoice_id' => $invoice, 'amount_minor' => 50000, 'receipt_status' => 'posted', 'voided' => false])
        ->and(($this->balance)($invoice))->toBe(40000);

    // A wallet payment of 600.00: 400.00 to the invoice, 200.00 on account.
    $wallet = ($this->collect)($this->officer, ['method' => 'mfs', 'amount_minor' => 60000, 'mfs_provider' => 'bkash', 'reference' => 'BK-77'])->assertCreated()->json('data');
    expect($wallet)->toMatchArray(['status' => 'cleared', 'applied_minor' => 40000, 'on_account_minor' => 20000])
        ->and(($this->balance)($invoice))->toBe(0);
    $later = ($this->deliver)(5);
    ($this->postInvoice)($later);
    expect(($this->get)($this->officer, "collections/{$wallet['id']}")->json('data.on_account_minor'))->toBe(0)
        ->and(($this->balance)($later))->toBe(25000);

    // A way of paying switched off by rule.
    orgRule($this->w->c1, 'dealer_sales.collection_methods', ['cash', 'cheque']);
    ($this->collect)($this->officer, ['method' => 'bank_deposit', 'amount_minor' => 1000, 'reference' => 'SLIP-1', 'bank_name' => 'City Bank'])
        ->assertUnprocessable()->assertJsonPath('code', 'method_off');
    expect(($this->get)($this->viewer, 'collections?method=mfs')->json('meta.total'))->toBe(1);
});

it('takes a cheque through deposit and clearing by someone else, and voids its receipts with a fee when it bounces', function () {
    Event::fake([CollectionReceived::class, CollectionBounced::class]);
    $invoice = ($this->deliver)(10);
    ($this->postInvoice)($invoice);
    trustedOrgRule($this->w->c1, 'dealer_sales.cheque_bounce_fee', ['amount' => 50000, 'currency' => 'BDT']);

    $cheque = ($this->collect)($this->officer, ['method' => 'cheque', 'amount_minor' => 30000, 'bank_name' => 'Sonali Bank', 'cheque_no' => 'CHQ-001', 'cheque_date' => '2026-12-05'])
        ->assertCreated()->json('data');
    expect($cheque)->toMatchArray(['status' => 'received', 'applied_minor' => 0, 'on_account_minor' => 0, 'mine' => true])
        ->and($cheque['can'])->toMatchArray(['deposit' => false, 'clear' => false]);
    Event::assertNotDispatched(CollectionReceived::class);

    // The collector has no clear permission; a clerk deposits; steps check the version and the status.
    ($this->post)($this->officer, "collections/{$cheque['id']}/deposit", ['base_version' => 1])->assertForbidden();
    ($this->post)($this->clerk, "collections/{$cheque['id']}/fly", ['base_version' => 1])->assertNotFound();
    ($this->post)($this->clerk, "collections/{$cheque['id']}/bounce", ['base_version' => 1, 'note' => 'x'])->assertConflict()->assertJsonPath('code', 'wrong_status');
    ($this->post)($this->clerk, "collections/{$cheque['id']}/deposit", ['base_version' => 1, 'on' => '2026-12-02'])->assertUnprocessable()->assertJsonValidationErrors('on');
    $deposited = ($this->post)($this->clerk, "collections/{$cheque['id']}/deposit", ['base_version' => 1])->assertOk()->json('data');
    expect($deposited)->toMatchArray(['status' => 'deposited', 'deposited_on' => '2026-12-03', 'version' => 2]);
    ($this->post)($this->clerk, "collections/{$cheque['id']}/clear", ['base_version' => 1])->assertConflict()->assertJsonPath('code', 'version_conflict');

    $cleared = ($this->post)($this->clerk, "collections/{$cheque['id']}/clear", ['base_version' => 2])->assertOk()->json('data');
    expect($cleared)->toMatchArray(['status' => 'cleared', 'applied_minor' => 30000])->and(($this->balance)($invoice))->toBe(60000);
    Event::assertDispatchedTimes(CollectionReceived::class, 1);

    // Bounced: a reason, the receipt voided (the invoice owed again), a draft fee invoice.
    ($this->post)($this->clerk, "collections/{$cheque['id']}/bounce", ['base_version' => 3])->assertUnprocessable()->assertJsonValidationErrors('note');
    $bounced = ($this->post)($this->clerk, "collections/{$cheque['id']}/bounce", ['base_version' => 3, 'note' => 'Insufficient funds'])->assertOk()->json('data');
    expect($bounced)->toMatchArray(['status' => 'bounced', 'applied_minor' => 0, 'bounced_on' => '2026-12-03'])
        ->and($bounced['allocations'][0])->toMatchArray(['voided' => true, 'receipt_status' => 'void'])
        ->and(collect($bounced['events'])->pluck('to')->all())->toBe(['received', 'deposited', 'cleared', 'bounced'])
        ->and(($this->balance)($invoice))->toBe(90000);
    $fee = app(Customers::class)->invoices($this->w->c1, [$bounced['bounce_fee_invoice_id']])[$bounced['bounce_fee_invoice_id']];
    expect($fee)->toMatchArray(['status' => 'draft', 'total_minor' => 50000]);
    Event::assertDispatchedTimes(CollectionBounced::class, 1);

    // The collector never clears; a cheque entered by mistake is cancelled with a reason.
    $own = ($this->collect)($this->clerk, ['method' => 'cheque', 'amount_minor' => 1000, 'bank_name' => 'Sonali Bank', 'cheque_no' => 'CHQ-002', 'cheque_date' => '2026-12-03'])->assertCreated()->json('data');
    ($this->post)($this->clerk, "collections/{$own['id']}/clear", ['base_version' => 1])->assertForbidden()->assertJsonPath('code', 'own_collection');
    $cancelled = ($this->post)($this->clerk, "collections/{$own['id']}/cancel", ['base_version' => 1, 'note' => 'Wrong dealer'])->assertOk()->json('data');
    expect($cancelled['status'])->toBe('cancelled');

    // Amounts never change and nothing is removed; every step is audited.
    $row = DealerCollection::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->whereKey($cheque['id'])->first();
    expect(fn () => $row->forceFill(['amount_minor' => 1])->save())->toThrow(LogicException::class)
        ->and(fn () => $row->delete())->toThrow(LogicException::class);
    expect(AuditLog::query()->where('action', 'like', 'dealer_sales.collection_%')->pluck('action')->all())
        ->toContain('dealer_sales.collection_received', 'dealer_sales.collection_deposited', 'dealer_sales.collection_cleared', 'dealer_sales.collection_bounced', 'dealer_sales.collection_cancelled');
});

it('keeps the slip private behind a short signed link, checked by type and size', function () {
    $cash = ($this->collect)($this->officer, ['method' => 'bank_deposit', 'amount_minor' => 1000, 'reference' => 'SLIP-9', 'bank_name' => 'City Bank'])->assertCreated()->json('data');
    $url = ($this->url)('dealer-sales', "collections/{$cash['id']}/slip");
    $this->asToken($this->officer)->post($url, ['file' => UploadedFile::fake()->create('slip.svg', 10, 'image/svg+xml')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->asToken($this->viewer)->post($url, ['file' => UploadedFile::fake()->image('slip.jpg')], ['Accept' => 'application/json'])->assertForbidden();
    $saved = $this->asToken($this->officer)->post($url, ['file' => UploadedFile::fake()->image('slip.jpg')], ['Accept' => 'application/json'])->assertOk()->json('data');
    expect($saved['has_slip'])->toBeTrue()->and($saved['slip_url'])->toStartWith('/files/dealer-sales/');

    $this->get($saved['slip_url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $saved['slip_url']))->assertForbidden();
    expect(AuditLog::query()->where('action', 'dealer_sales.collection_slip_opened')->exists())->toBeTrue();
});

it('keeps collections to the territories, the permissions, the module, the company and the partner', function () {
    $mine = ($this->collect)($this->officer, ['method' => 'cash', 'amount_minor' => 1000])->assertCreated()->json('data');
    // Another territory's dealer: the officer cannot collect for it or see its money.
    ($this->post)($this->officer, 'collections', ['dealer_id' => $this->d2['id'], 'method' => 'cash', 'amount_minor' => 1000, 'collected_on' => '2026-12-03'])->assertNotFound();
    $theirs = ($this->post)($this->clerk, 'collections', ['dealer_id' => $this->d2['id'], 'method' => 'cash', 'amount_minor' => 2000, 'collected_on' => '2026-12-03'])->assertCreated()->json('data');
    ($this->get)($this->officer, "collections/{$theirs['id']}")->assertNotFound();
    expect(collect(($this->get)($this->officer, 'collections')->json('data'))->pluck('id')->all())->toBe([$mine['id']])
        ->and(($this->get)($this->viewer, 'collections')->json('meta.total'))->toBe(2);

    // Read only: no collecting without the permission.
    ($this->collect)($this->viewer, ['method' => 'cash', 'amount_minor' => 1000])->assertForbidden();

    // Another company of the same group, and another partner's company, never see them.
    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->getJson(($this->url)('dealer-sales', "collections/{$mine['id']}", $this->w->c2))->assertNotFound();
    $c4 = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($c4)->getJson(($this->url)('dealer-sales', "collections/{$mine['id']}", $this->w->c4))->assertNotFound();

    // Dealer sales off: 403, the records kept.
    toggles()->disable($this->w->g1, 'dealer_sales', 'Test');
    ($this->get)($this->viewer, 'collections')->assertForbidden();
    expect(DealerCollection::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $this->w->c1->id)->count())->toBe(2);
});
