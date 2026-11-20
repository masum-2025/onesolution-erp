<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Procurement\Models\Order as PurchaseOrder;
use Modules\Procurement\Services\Procurements;

/*
 * MF-9 part 1: back-to-back L/Cs against a buyer's L/C (limit as a share of
 * its amount: warn or block), accepted and paid by the bank, the purchase
 * orders they pay for (Procurement's or typed); amendments of master and
 * BTB L/Cs by maker-checker (or at once where the company says so);
 * permits (UD, UP) with scans behind signed links; who may do what, the
 * module off, other companies and partners.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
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
    setUpBooks($this, $this->token, $this->w->c1, ['template' => 'factory'])->assertCreated();

    $this->commercial = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.commercial'], 'Commercial')), $this->w->c1);
    $this->merchandiser = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.merchandise'], 'Merchandiser')), $this->w->c1);
    $this->manager = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.manage'], 'Factory manager')), $this->w->c1);
    $accountant = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['accounting.view', 'accounting.buy', 'accounting.sell'], 'Accountant')), $this->w->c1);
    $party = fn (array $data) => ($this->as)($accountant)->postJson("/api/organizations/{$this->w->c1->id}/accounting/parties", $data)->assertCreated()->json('data.id');
    $this->mill = $party(['name' => 'Square Textiles Ltd', 'is_vendor' => true]);
    $this->trims = $party(['name' => 'Dhaka Trims', 'is_vendor' => true]);
    $this->customer = $party(['name' => 'Walk-in buyer', 'is_customer' => true, 'is_vendor' => false]);

    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB', 'email' => 'orders@nordic.example'])->assertCreated()->json('data');
    // 100,000.00 USD; BTB L/Cs up to 75% = 75,000.00.
    $this->lc = ($this->as)()->postJson(($this->fac)('lcs'), [
        'buyer_id' => $buyer['id'], 'number' => 'LC-0042/26', 'issued_on' => '2026-10-20', 'issuing_bank' => 'SEB, Stockholm', 'currency' => 'USD', 'amount_minor' => 10000000,
        'tolerance_bp' => 500, 'latest_ship_on' => '2026-12-31', 'expires_on' => '2027-01-15', 'payment_days' => 60, 'order_ids' => [],
    ])->assertCreated()->json('data');
    $this->open = fn (array $data = [], ?string $token = null) => ($this->as)($token ?? $this->commercial)->postJson(($this->fac)('btb-lcs'), [
        'lc_id' => $this->lc['id'], 'supplier_id' => $this->mill, 'currency' => 'USD', 'number' => 'BTB-001', 'opened_on' => '2026-11-01', 'bank' => 'Dutch-Bangla Bank',
        'amount_minor' => 5000000, 'purpose' => 'fabric', 'usance_days' => 120, 'expires_on' => '2027-02-28', ...$data,
    ]);
    $this->step = fn (string $id, string $step, array $data = [], ?string $token = null) => ($this->as)($token ?? $this->commercial)
        ->postJson(($this->fac)("btb-lcs/{$id}/{$step}"), $data);
});

it('opens BTB L/Cs inside the buyer\'s L/C limit, warns or blocks over it', function () {
    $btb = ($this->open)()->assertCreated();
    expect($btb->json('data'))->toMatchArray(['number' => 'BTB-001', 'status' => 'open', 'amount_minor' => 5000000, 'currency' => 'USD', 'purchase_orders' => []]);
    expect($btb->json('meta.position'))->toMatchArray(['percent' => 75, 'limit_minor' => 7500000, 'used_minor' => 5000000, 'left_minor' => 2500000]);
    expect(AuditLog::query()->where('action', 'factory_erp.btb_lc_opened')->exists())->toBeTrue();

    // 50,000 + 30,000 = 80,000 > 75,000: a tick, then it goes.
    ($this->open)(['number' => 'BTB-002', 'amount_minor' => 3000000])->assertUnprocessable()->assertJsonPath('code', 'btb_over_limit')->assertJsonPath('limit_minor', 7500000);
    ($this->open)(['number' => 'BTB-002', 'amount_minor' => 3000000, 'accept_over_limit' => true])->assertCreated();
    expect(AuditLog::query()->where('action', 'factory_erp.btb_lc_opened')->latest('id')->first()->new_values['over_limit'])->toBeTrue();
    // A company that blocks it.
    orgRule($this->w->c1, 'factory_erp.btb_over_limit', 'block');
    ($this->open)(['number' => 'BTB-003', 'amount_minor' => 100, 'accept_over_limit' => true])->assertUnprocessable()->assertJsonPath('code', 'btb_over_limit_blocked');
    // The limit is a rule: 90% leaves room.
    orgRule($this->w->c1, 'factory_erp.btb_limit_percent', 90);
    ($this->open)(['number' => 'BTB-003', 'amount_minor' => 100])->assertCreated();

    ($this->open)(['number' => 'BTB-003'])->assertUnprocessable()->assertJsonValidationErrors('number');
    ($this->open)(['number' => 'BTB-004', 'currency' => 'EUR'])->assertUnprocessable()->assertJsonPath('code', 'btb_currency');
    ($this->open)(['number' => 'BTB-004', 'supplier_id' => $this->customer])->assertUnprocessable()->assertJsonPath('code', 'not_a_btb_supplier');
    ($this->open)(['number' => 'BTB-004', 'expires_on' => '2026-10-01'])->assertUnprocessable()->assertJsonValidationErrors('expires_on');
    ($this->open)(['number' => 'BTB-004', 'purpose' => 'lunch'])->assertUnprocessable()->assertJsonValidationErrors('purpose');
    ($this->open)(['number' => 'BTB-004', 'organization_id' => $this->w->c2->id])->assertUnprocessable();
    // Not against a closed buyer's L/C.
    ($this->as)()->patchJson(($this->fac)("lcs/{$this->lc['id']}"), ['status' => 'closed', 'base_version' => 1])->assertOk();
    ($this->open)(['number' => 'BTB-004', 'amount_minor' => 100])->assertStatus(409)->assertJsonPath('code', 'master_lc_not_open');

    $list = ($this->as)($this->commercial)->getJson(($this->fac)('btb-lcs'))->assertOk();
    expect($list->json('data'))->toHaveCount(3);
    expect($list->json("meta.suppliers.{$this->mill}"))->toBe('Square Textiles Ltd');
});

it('is accepted with its maturity, paid, closed, or cancelled, and rings the bell before it is due', function () {
    $btb = ($this->open)(['usance_days' => 10])->assertCreated()->json('data');
    $other = ($this->open)(['number' => 'BTB-002', 'amount_minor' => 2000000, 'expires_on' => '2027-06-30'])->assertCreated()->json('data');
    ($this->step)($btb['id'], 'pay', ['paid_on' => '2026-11-10', 'paid_minor' => 100, 'base_version' => 1])->assertStatus(409);
    ($this->step)($btb['id'], 'accept', ['accepted_on' => '2026-11-05', 'accepted_minor' => 5000001, 'base_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('accepted_minor');
    $accepted = ($this->step)($btb['id'], 'accept', ['accepted_on' => '2026-11-05', 'accepted_minor' => 4800000, 'base_version' => 1])->assertOk()->json('data');
    // 10 days after acceptance.
    expect($accepted)->toMatchArray(['status' => 'accepted', 'accepted_minor' => 4800000, 'maturity_on' => '2026-11-15']);
    ($this->step)($btb['id'], 'cancel', ['base_version' => 2])->assertStatus(409);

    $bell = fn () => collect(($this->as)($this->commercial)->getJson('/api/attention')->assertOk()->json('data'))->pluck('key')->all();
    expect($bell())->not->toContain('factory_erp.btb_maturing');
    $this->travelTo(CarbonImmutable::parse('2026-11-10 04:00:00', 'UTC'));
    // Sign-ins do not last that long: a fresh one.
    $this->commercial = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.commercial'], 'Commercial 2')), $this->w->c1);
    expect($bell())->toContain('factory_erp.btb_maturing');

    ($this->step)($btb['id'], 'pay', ['paid_on' => '2026-11-01', 'paid_minor' => 4800000, 'base_version' => 2])->assertUnprocessable()->assertJsonValidationErrors('paid_on');
    ($this->step)($btb['id'], 'pay', ['paid_on' => '2026-11-15', 'paid_minor' => 4800001, 'base_version' => 2])->assertUnprocessable()->assertJsonValidationErrors('paid_minor');
    ($this->step)($btb['id'], 'pay', ['paid_on' => '2026-11-15', 'paid_minor' => 4800000, 'base_version' => 2])->assertOk()->assertJsonPath('data.status', 'paid');
    expect($bell())->not->toContain('factory_erp.btb_maturing');
    ($this->step)($btb['id'], 'close', ['base_version' => 3])->assertOk()->assertJsonPath('data.status', 'closed');
    ($this->step)($btb['id'], 'close', ['base_version' => 3])->assertStatus(409);

    // Cancelled while open: no longer counts against the limit (a closed one still does).
    $cancelled = ($this->step)($other['id'], 'cancel', ['base_version' => 1, 'reason' => 'Supplier changed'])->assertOk();
    expect($cancelled->json('data.status'))->toBe('cancelled');
    expect($cancelled->json('meta.position.used_minor'))->toBe(5000000);
    expect(AuditLog::query()->whereIn('action', ['factory_erp.btb_lc_accepted', 'factory_erp.btb_lc_paid', 'factory_erp.btb_lc_closed', 'factory_erp.btb_lc_cancelled'])->count())->toBe(4);
});

it('pays for Procurement\'s purchase orders of its supplier, or typed ones when Procurement is off', function () {
    $po = function (string $party, string $number, string $status = 'approved') {
        return app(Procurements::class)->query(PurchaseOrder::class, $this->w->c1)->create([
            'organization_id' => $this->w->c1->id, 'unit_id' => $this->w->c1->id, 'number' => $number, 'status' => $status, 'party_id' => $party,
            'warehouse_id' => (string) str()->ulid(), 'currency_code' => 'USD', 'order_date' => '2026-10-30', 'total_minor' => 4000000,
        ])->getKey();
    };
    $ours = $po($this->mill, 'PO-2026-0001');
    $theirs = $po($this->trims, 'PO-2026-0002');
    $draft = $po($this->mill, 'PO-2026-0003', 'draft');

    // Procurement off: only typed references.
    ($this->open)(['purchase_orders' => [['po_id' => $ours]]])->assertUnprocessable()->assertJsonPath('code', 'procurement_off');
    $typed = ($this->open)(['purchase_orders' => [['reference' => 'PO-OLD-17']]])->assertCreated()->json('data');
    expect($typed['purchase_orders'])->toBe([['po_id' => null, 'reference' => 'PO-OLD-17']]);

    toggles()->enable($this->w->g1, 'procurement', 'Test setup');
    $options = ($this->as)($this->commercial)->getJson(($this->fac)("btb-lcs/options?supplier_id={$this->mill}"))->assertOk()->json('data');
    expect($options['procurement_on'])->toBeTrue();
    expect(collect($options['purchase_orders'])->pluck('number')->all())->toBe(['PO-2026-0001']);

    ($this->open)(['number' => 'BTB-002', 'amount_minor' => 100, 'purchase_orders' => [['po_id' => $theirs]]])->assertUnprocessable()->assertJsonPath('code', 'btb_purchase_order');
    ($this->open)(['number' => 'BTB-002', 'amount_minor' => 100, 'purchase_orders' => [['po_id' => $draft]]])->assertUnprocessable()->assertJsonPath('code', 'btb_purchase_order');
    $linked = ($this->open)(['number' => 'BTB-002', 'amount_minor' => 100, 'purchase_orders' => [['po_id' => $ours]]])->assertCreated()->json('data');
    expect($linked['purchase_orders'])->toBe([['po_id' => $ours, 'reference' => 'PO-2026-0001']]);
    // One PO under one BTB L/C.
    ($this->open)(['number' => 'BTB-003', 'amount_minor' => 100, 'purchase_orders' => [['po_id' => $ours]]])->assertUnprocessable()->assertJsonPath('code', 'btb_purchase_order');
    // Cancelling frees it.
    ($this->step)($linked['id'], 'cancel', ['base_version' => 1])->assertOk();
    ($this->open)(['number' => 'BTB-003', 'amount_minor' => 100, 'purchase_orders' => [['po_id' => $ours]]])->assertCreated();
});

it('changes the terms of an L/C in use only by an amendment another person approves', function () {
    $btb = ($this->open)()->assertCreated()->json('data');
    // The buyer's L/C is in use (a BTB L/C against it): no direct change of its amount.
    ($this->as)()->patchJson(($this->fac)("lcs/{$this->lc['id']}"), ['amount_minor' => 12000000, 'base_version' => 1])->assertStatus(409)
        ->assertJsonPath('code', 'lc_needs_amendment')->assertJsonPath('fields', ['amount_minor']);
    // Its note still changes.
    ($this->as)()->patchJson(($this->fac)("lcs/{$this->lc['id']}"), ['note' => 'Original with the bank', 'base_version' => 1])->assertOk();
    ($this->as)($this->commercial)->patchJson(($this->fac)("btb-lcs/{$btb['id']}"), ['amount_minor' => 6000000, 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'lc_needs_amendment');

    $amend = fn (array $changes, ?string $reason = 'Buyer raised the order', ?string $path = null) => ($this->as)($this->commercial)
        ->postJson(($this->fac)($path ?? "lcs/{$this->lc['id']}/amendments"), ['changes' => $changes, 'reason' => $reason]);
    $amend(['amount_minor' => 10000000])->assertUnprocessable()->assertJsonPath('code', 'amendment_no_change');
    $amend(['usance_days' => 90])->assertUnprocessable()->assertJsonValidationErrors('changes');
    $amend(['latest_ship_on' => '2027-02-01'])->assertUnprocessable()->assertJsonValidationErrors('changes.latest_ship_on');
    $asked = $amend(['amount_minor' => 12000000, 'expires_on' => '2027-02-15'])->assertCreated()->json('data');
    expect($asked)->toMatchArray(['status' => 'pending', 'number' => 1, 'lc_kind' => 'master',
        'changes' => ['amount_minor' => ['old' => 10000000, 'new' => 12000000], 'expires_on' => ['old' => '2027-01-15', 'new' => '2027-02-15']]]);
    $amend(['tolerance_bp' => 0])->assertStatus(409)->assertJsonPath('code', 'amendment_pending');
    expect(($this->as)()->getJson(($this->fac)("lcs/{$this->lc['id']}"))->json('data.amount_minor'))->toBe(10000000);

    // Waiting in the bell for managers; the asker cannot approve, the commercial desk cannot either.
    expect(collect(($this->as)($this->manager)->getJson('/api/attention')->json('data'))->pluck('key')->all())->toContain('factory_erp.lc_amendments_waiting');
    ($this->as)($this->commercial)->postJson(($this->fac)("lc-amendments/{$asked['id']}/approve"), ['base_version' => 1])->assertForbidden();
    $owner = createMember($this->w->c1);
    $self = orgToken($owner, $this->w->c1);
    $mine = ($this->as)($self)->postJson(($this->fac)("btb-lcs/{$btb['id']}/amendments"), ['changes' => ['usance_days' => 90], 'reason' => 'Supplier agreed'])->assertCreated()->json('data');
    ($this->as)($self)->postJson(($this->fac)("lc-amendments/{$mine['id']}/approve"), ['base_version' => 1])->assertForbidden()->assertJsonPath('code', 'own_amendment');
    ($this->as)($self)->postJson(($this->fac)("lc-amendments/{$mine['id']}/cancel"), ['base_version' => 1])->assertOk()->assertJsonPath('data.status', 'cancelled');

    ($this->as)($this->manager)->postJson(($this->fac)("lc-amendments/{$asked['id']}/reject"), ['base_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('note');
    $approved = ($this->as)($this->manager)->postJson(($this->fac)("lc-amendments/{$asked['id']}/approve"), ['base_version' => 1, 'note' => 'Bank advice seen'])->assertOk()->json('data');
    expect($approved['status'])->toBe('approved');
    $lc = ($this->as)()->getJson(($this->fac)("lcs/{$this->lc['id']}"))->assertOk();
    expect($lc->json('data'))->toMatchArray(['amount_minor' => 12000000, 'expires_on' => '2027-02-15']);
    // 75% of 120,000.00.
    expect($lc->json('meta.btb_position.limit_minor'))->toBe(9000000);
    expect($lc->json('meta.amendments.0.status'))->toBe('approved');
    expect(AuditLog::query()->where('action', 'factory_erp.lc_amendment_approved')->first()->new_values['same_person'])->toBeFalse();

    // A BTB amendment above the limit needs the tick too; then applied on approval.
    $amend(['amount_minor' => 9500000], 'More fabric', "btb-lcs/{$btb['id']}/amendments")->assertUnprocessable()->assertJsonPath('code', 'btb_over_limit');
    $more = ($this->as)($this->commercial)->postJson(($this->fac)("btb-lcs/{$btb['id']}/amendments"), ['changes' => ['amount_minor' => 9500000], 'reason' => 'More fabric', 'accept_over_limit' => true])->assertCreated()->json('data');
    ($this->as)($this->manager)->postJson(($this->fac)("lc-amendments/{$more['id']}/approve"), ['base_version' => 1])->assertOk();
    expect(($this->as)()->getJson(($this->fac)("btb-lcs/{$btb['id']}"))->json('data'))->toMatchArray(['amount_minor' => 9500000, 'version' => 2]);
});

it('applies amendments at once where the company asks for no approval, and refuses stale ones', function () {
    $btb = ($this->open)()->assertCreated()->json('data');
    $asked = ($this->as)($this->commercial)->postJson(($this->fac)("btb-lcs/{$btb['id']}/amendments"), ['changes' => ['expires_on' => '2027-03-31'], 'reason' => 'Late fabric'])->assertCreated()->json('data');

    orgRule($this->w->c1, 'factory_erp.lc_amend_needs_approval', false);
    // The waiting one was asked under the old rule: still decided by a manager, and stale once the terms moved.
    ($this->as)($this->commercial)->patchJson(($this->fac)("btb-lcs/{$btb['id']}"), ['expires_on' => '2027-04-30', 'base_version' => 1])->assertOk();
    ($this->as)($this->manager)->postJson(($this->fac)("lc-amendments/{$asked['id']}/approve"), ['base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'amendment_stale');
    ($this->as)($this->manager)->postJson(($this->fac)("lc-amendments/{$asked['id']}/reject"), ['base_version' => 1, 'note' => 'Changed directly'])->assertOk();

    $now = ($this->as)($this->commercial)->postJson(($this->fac)("lcs/{$this->lc['id']}/amendments"), ['changes' => ['payment_days' => 90], 'reason' => 'Buyer asked'])->assertCreated()->json('data');
    expect($now['status'])->toBe('approved');
    expect(($this->as)()->getJson(($this->fac)("lcs/{$this->lc['id']}"))->json('data.payment_days'))->toBe(90);
    expect(AuditLog::query()->where('action', 'factory_erp.lc_amendment_approved')->first()->new_values['same_person'])->toBeTrue();
});

it('keeps the country\'s permits with scans behind short-lived links', function () {
    $add = fn (array $data, ?string $token = null) => ($this->as)($token ?? $this->commercial)->post(($this->fac)("lcs/{$this->lc['id']}/permits"), $data, ['Accept' => 'application/json']);
    // The generic company keeps "other" papers only; Bangladesh keeps UD and UP.
    $add(['type' => 'ud', 'number' => 'UD-1', 'issued_on' => '2026-11-01'])->assertUnprocessable()->assertJsonValidationErrors('type');
    orgRule($this->w->c1, 'factory_erp.export_permit_types', ['ud', 'up', 'other']);
    $add(['type' => 'ud', 'number' => 'UD-1', 'issued_on' => '2026-11-01', 'file' => UploadedFile::fake()->create('ud.html', 10, 'text/html')])->assertUnprocessable()->assertJsonValidationErrors('file');
    $add(['type' => 'ud', 'number' => 'UD-1', 'issued_on' => '2026-11-01', 'file' => UploadedFile::fake()->create('ud.pdf', 6000, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('file');
    $permit = $add(['type' => 'ud', 'number' => 'BGMEA/UD/2026/4471', 'issued_on' => '2026-11-01', 'value_minor' => 7500000,
        'file' => UploadedFile::fake()->create('ud.pdf', 40, 'application/pdf')])->assertCreated()->json('data');
    expect($permit)->toMatchArray(['type' => 'ud', 'has_file' => true, 'value_minor' => 7500000]);
    $add(['type' => 'ud', 'number' => 'BGMEA/UD/2026/4471', 'issued_on' => '2026-11-01'])->assertUnprocessable()->assertJsonValidationErrors('number');
    $add(['type' => 'up', 'number' => 'UP-9', 'issued_on' => '2026-11-01'], $this->merchandiser)->assertForbidden();

    $meta = ($this->as)($this->merchandiser)->getJson(($this->fac)("lcs/{$this->lc['id']}"))->assertOk()->json('meta');
    expect($meta['permit_types'])->toBe(['ud', 'up', 'other']);
    expect($meta['permits'][0]['number'])->toBe('BGMEA/UD/2026/4471');
    $url = ($this->as)($this->merchandiser)->getJson(($this->fac)("lcs/{$this->lc['id']}/permits/{$permit['id']}/link"))->assertOk()->json('data.url');
    $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
    expect(AuditLog::query()->where('action', 'factory_erp.lc_permit_opened')->exists())->toBeTrue();

    ($this->as)($this->commercial)->deleteJson(($this->fac)("lcs/{$this->lc['id']}/permits/{$permit['id']}"))->assertOk();
    expect(($this->as)()->getJson(($this->fac)("lcs/{$this->lc['id']}"))->json('meta.permits'))->toBe([]);
});

it('keeps commercial work to its permission, the module being on, and its company and partner', function () {
    $btb = ($this->open)()->assertCreated()->json('data');
    // Merchandisers read, and write only where the company lets them.
    ($this->as)($this->merchandiser)->getJson(($this->fac)("btb-lcs/{$btb['id']}"))->assertOk()->assertJsonPath('meta.can.commercial', false);
    ($this->open)(['number' => 'BTB-002', 'amount_minor' => 100], $this->merchandiser)->assertForbidden();
    ($this->step)($btb['id'], 'accept', ['accepted_on' => '2026-11-05', 'accepted_minor' => 100, 'base_version' => 1], $this->merchandiser)->assertForbidden();
    orgRule($this->w->c1, 'factory_erp.commercial_needs_own_permission', false);
    ($this->open)(['number' => 'BTB-002', 'amount_minor' => 100], $this->merchandiser)->assertCreated();
    // The commercial desk keeps buyers' L/Cs too.
    ($this->as)($this->commercial)->patchJson(($this->fac)("lcs/{$this->lc['id']}"), ['note' => 'Seen', 'base_version' => 1])->assertOk();
    $viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view'], 'Viewer')), $this->w->c1);
    ($this->open)(['number' => 'BTB-003', 'amount_minor' => 100], $viewer)->assertForbidden();

    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.commercial', 'factory_erp.manage'], 'Elsewhere')), $this->w->c2);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.commercial', 'factory_erp.manage'], 'Other partner')), $this->w->c4);
    $asked = ($this->as)($this->commercial)->postJson(($this->fac)("btb-lcs/{$btb['id']}/amendments"), ['changes' => ['usance_days' => 90], 'reason' => 'Supplier agreed'])->assertCreated()->json('data');
    foreach ([[$c2, $this->w->c2], [$c4, $this->w->c4]] as [$token, $unit]) {
        ($this->as)($token)->getJson(($this->fac)("btb-lcs/{$btb['id']}", $unit))->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("btb-lcs/{$btb['id']}/accept", $unit), ['accepted_on' => '2026-11-05', 'accepted_minor' => 100, 'base_version' => 1])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("lc-amendments/{$asked['id']}/approve", $unit), ['base_version' => 1])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('btb-lcs', $unit), ['lc_id' => $this->lc['id'], 'supplier_id' => $this->mill, 'currency' => 'USD', 'number' => 'X-1',
            'opened_on' => '2026-11-01', 'bank' => 'Any bank', 'amount_minor' => 100, 'purpose' => 'fabric', 'expires_on' => '2027-01-01'])->assertNotFound();
        expect(($this->as)($token)->getJson(($this->fac)('btb-lcs', $unit))->assertOk()->json('data'))->toBe([]);
        expect(($this->as)($token)->getJson(($this->fac)('lc-amendments', $unit))->assertOk()->json('data'))->toBe([]);
    }

    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)($this->commercial)->getJson(($this->fac)('btb-lcs'))->assertForbidden();
    ($this->open)(['number' => 'BTB-009', 'amount_minor' => 100])->assertForbidden();
});
