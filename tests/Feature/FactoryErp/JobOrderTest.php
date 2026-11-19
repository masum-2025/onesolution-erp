<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\FactoryErp\Events\JobBilled;
use Modules\FactoryErp\Events\JobReceived;
use Modules\FactoryErp\Events\JobSent;

/*
 * MF-6 part 2: job work (subcontract). Job orders for a stage nothing else
 * reports into, pieces out with a gate pass (at most what waits there and is
 * not out with any vendor), back as good and rejects (written as the stage's
 * pieces), voids, closing, cancelling, the vendor's draft bill once (rejects
 * deducted by rule, per piece or per dozen); permission, module off, company
 * and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 06:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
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
    $this->sub = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.subcontract'], 'Subcontract clerk')), $this->w->c1);
    $this->floor = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.produce'], 'Floor')), $this->w->c1);
    $this->accountant = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['factory_erp.view', 'factory_erp.subcontract', 'accounting.view', 'accounting.buy', 'accounting.sell'], 'Accountant')), $this->w->c1);
    $party = fn (array $data) => ($this->as)($this->accountant)->postJson("/api/organizations/{$this->w->c1->id}/accounting/parties", $data)->assertCreated()->json('data.id');
    $this->printer = $party(['name' => 'Rupa Print House', 'is_vendor' => true]);
    $this->washer = $party(['name' => 'Blue Wash Ltd', 'is_vendor' => true]);
    $this->customer = $party(['name' => 'Walk-in buyer', 'is_customer' => true, 'is_vendor' => false]);

    $buyer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->token, $this->w->c1);
    $template = ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'KNIT', 'name' => ['en' => 'Knit'], 'stages' => [
        ['code' => 'cut', 'name' => ['en' => 'Cutting'], 'counts_as' => 'cut'],
        ['code' => 'sew', 'name' => ['en' => 'Sewing'], 'counts_as' => 'sew'],
        ['code' => 'print', 'name' => ['en' => 'Printing']],
        ['code' => 'pack', 'name' => ['en' => 'Packing'], 'counts_as' => 'pack'],
    ]])->assertCreated()->json('data');
    $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-2611', 'name' => 'Polo', 'attribute_set_id' => $garment,
        'stage_template_id' => $template['id'], 'variant_values' => ['size' => ['M', 'XL'], 'color' => ['Navy', 'Red']]])->assertCreated()->json('data');
    $this->order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'unit_price_minor' => 425, 'lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100], ['variant' => ['size' => 'XL', 'color' => 'Red'], 'quantity' => 40],
    ]])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fac)("orders/{$this->order['id']}/confirm"), ['base_version' => 1])->assertOk();
    ($this->as)($this->floor)->postJson(($this->fac)("orders/{$this->order['id']}/cuttings"), ['lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100], ['variant' => ['size' => 'XL', 'color' => 'Red'], 'quantity' => 40],
    ]])->assertCreated();
    $line = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'l-01', 'name' => 'Line 1', 'machines' => 32])->assertCreated()->json('data');
    // 100 M Navy sewn: all wait at printing.
    ($this->as)($this->floor)->postJson(($this->fac)('outputs'), ['line_id' => $line['id'], 'order_id' => $this->order['id'], 'hour' => 9,
        'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'good' => 100]]])->assertCreated();
    $this->stages = collect(($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->json('data.stages'))->keyBy('code');
    $this->make = fn (array $data = [], ?string $token = null) => ($this->as)($token ?? $this->sub)->postJson(($this->fac)('job-orders'), [
        'order_id' => $this->order['id'], 'stage_id' => $this->stages['print']['id'], 'vendor_party_id' => $this->printer,
        'rate_minor' => 1200, 'rate_per' => 'dozen', 'due_on' => '2026-11-05', ...$data,
    ]);
    $this->job = fn (string $id, string $path, array $data, ?string $token = null) => ($this->as)($token ?? $this->sub)->postJson(($this->fac)("job-orders/{$id}/{$path}"), $data);
    $this->m = fn (string $field, int $n, array $extra = []) => ['variant' => ['size' => 'M', 'color' => 'Navy'], $field => $n, ...$extra];
});

it('gives pieces to a vendor and takes them back: at most what waits and is not out, written as the stage, closed when all are back, billed once', function () {
    Event::fake([JobSent::class, JobReceived::class, JobBilled::class]);
    ($this->make)(['stage_id' => $this->stages['sew']['id']])->assertUnprocessable()->assertJsonPath('code', 'stage_counts_elsewhere');
    ($this->make)(['vendor_party_id' => $this->customer])->assertUnprocessable()->assertJsonPath('code', 'not_a_vendor');
    ($this->make)(['rate_per' => 'hour'])->assertUnprocessable();
    ($this->make)(['currency' => 'USD'])->assertUnprocessable();

    $job = ($this->make)(['note' => 'Chest print'])->assertCreated()->json('data');
    expect($job)->toMatchArray(['number' => 'JO-2026-00001', 'status' => 'open', 'currency' => 'BDT', 'due_soon' => false, 'overdue' => false,
        'vendor' => ['id' => $this->printer, 'name' => 'Rupa Print House', 'phone' => null, 'code' => $job['vendor']['code']], 'stage' => ['id' => $this->stages['print']['id'], 'code' => 'print', 'name' => 'Printing']])
        ->and(collect($job['cells'])->pluck('waiting', 'variant_key')->all())->toBe(['M|Navy' => 100]);
    orgRule($this->w->c1, 'factory_erp.job_overdue_warn_days', 3);
    expect(($this->as)($this->sub)->getJson(($this->fac)('job-orders'))->assertOk()->json('data.0.due_soon'))->toBeTrue();

    // Out: 60 with a gate pass, once per tap.
    $sent = ($this->job)($job['id'], 'send', ['lines' => [($this->m)('quantity', 60)], 'op_id' => 'send-1'])->assertCreated()->json('data');
    expect($sent['totals'])->toBe(['sent' => 60, 'good' => 0, 'rejects' => 0, 'out' => 60])
        ->and($sent['moves'][0])->toMatchArray(['kind' => 'send', 'quantity' => 60, 'gate_pass_no' => 'JO-2026-00001/1']);
    ($this->job)($job['id'], 'send', ['lines' => [($this->m)('quantity', 60)], 'op_id' => 'send-1'])->assertOk();
    Event::assertDispatchedTimes(JobSent::class, 1);
    ($this->job)($job['id'], 'send', ['lines' => [($this->m)('quantity', 41)]])->assertUnprocessable()->assertJsonPath('code', 'over_job_send')->assertJsonPath('left', 40);
    ($this->job)($job['id'], 'send', ['lines' => [($this->m)('good', 1)]])->assertUnprocessable();

    // Another vendor takes the other 40: nothing left to send.
    $wash = ($this->make)(['vendor_party_id' => $this->washer, 'rate_minor' => 50, 'rate_per' => 'piece'])->assertCreated()->json('data');
    expect($wash['number'])->toBe('JO-2026-00002')->and(collect($wash['cells'])->pluck('waiting', 'variant_key')->all())->toBe(['M|Navy' => 40]);
    ($this->job)($wash['id'], 'send', ['lines' => [($this->m)('quantity', 40)]])->assertCreated();
    ($this->job)($job['id'], 'send', ['lines' => [($this->m)('quantity', 1)]])->assertUnprocessable()->assertJsonPath('left', 0);

    // Back: 50 good + 2 rejects, as printing's pieces.
    $back = ($this->job)($job['id'], 'receive', ['lines' => [($this->m)('good', 50, ['rejects' => 2])]])->assertCreated()->json('data');
    expect($back['totals'])->toBe(['sent' => 60, 'good' => 50, 'rejects' => 2, 'out' => 8]);
    $print = fn () => collect(($this->as)()->getJson(($this->fac)("orders/{$this->order['id']}/stages"))->json('data.stages'))->keyBy('code')['print']['totals'];
    expect($print())->toMatchArray(['in' => 100, 'good' => 50, 'rejects' => 2, 'wip' => 48]);
    ($this->job)($job['id'], 'receive', ['lines' => [($this->m)('good', 9)]])->assertUnprocessable()->assertJsonPath('code', 'over_job_receive')->assertJsonPath('left', 8);
    ($this->job)($job['id'], 'receive', ['lines' => [($this->m)('quantity', 1)]])->assertUnprocessable();

    // Not closed while pieces are out; a sending with pieces back cannot be voided.
    ($this->job)($job['id'], 'close', ['base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'job_pieces_out');
    ($this->job)($job['id'], "moves/{$sent['moves'][0]['id']}/void", ['base_version' => 1, 'reason' => 'Wrong'])->assertStatus(409)->assertJsonPath('code', 'job_pieces_back');
    ($this->job)($job['id'], 'bill', ['base_version' => 1], $this->accountant)->assertStatus(409)->assertJsonPath('code', 'job_not_billable');
    ($this->job)($job['id'], 'receive', ['lines' => [($this->m)('good', 8)]])->assertCreated();
    // Rates change while open (audited).
    $job = ($this->as)($this->sub)->patchJson(($this->fac)("job-orders/{$job['id']}"), ['base_version' => 1, 'rate_minor' => 1260])->assertOk()->json('data');
    ($this->as)($this->sub)->patchJson(($this->fac)("job-orders/{$job['id']}"), ['base_version' => 2, 'vendor_party_id' => $this->washer])->assertUnprocessable();
    $closed = ($this->job)($job['id'], 'close', ['base_version' => 2])->assertOk()->json('data');
    expect($closed['status'])->toBe('closed');
    ($this->job)($job['id'], 'send', ['lines' => [($this->m)('quantity', 1)]])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    ($this->as)($this->sub)->patchJson(($this->fac)("job-orders/{$job['id']}"), ['base_version' => 3, 'rate_minor' => 1])->assertStatus(409)->assertJsonPath('code', 'wrong_status');

    // The bill: only with accounting.buy; 58 good (rejects not paid) × 12.60 a dozen = 60.90; once.
    ($this->job)($job['id'], 'bill', ['base_version' => 3])->assertForbidden();
    $billed = ($this->job)($job['id'], 'bill', ['base_version' => 3], $this->accountant)->assertOk()->json('data');
    expect($billed)->toMatchArray(['billed_minor' => 6090, 'version' => 4])->and($billed['bill_id'])->not->toBeNull();
    ($this->job)($job['id'], 'bill', ['base_version' => 4], $this->accountant)->assertStatus(409)->assertJsonPath('code', 'job_not_billable');
    $bill = ($this->as)($this->accountant)->getJson("/api/organizations/{$this->w->c1->id}/accounting/documents/{$billed['bill_id']}")->assertOk()->json('data');
    expect($bill)->toMatchArray(['type' => 'bill', 'status' => 'draft', 'total_minor' => 6090, 'party_id' => $this->printer, 'reference' => 'JO-2026-00001']);
    Event::assertDispatched(JobBilled::class, fn (JobBilled $event) => $event->amountMinor === 6090);

    // Second vendor: a wrong "back" is voided with its stage entry; rejects paid where the company pays them.
    $row = ($this->job)($wash['id'], 'receive', ['lines' => [($this->m)('good', 40)]])->assertCreated()->json('data.moves.1');
    expect($print()['good'])->toBe(98);
    ($this->job)($wash['id'], "moves/{$row['id']}/void", ['base_version' => 1, 'reason' => 'Counted twice'])->assertOk();
    expect($print()['good'])->toBe(58);
    ($this->job)($wash['id'], 'receive', ['lines' => [($this->m)('good', 39, ['rejects' => 1])]])->assertCreated();
    ($this->job)($wash['id'], 'close', ['base_version' => 1])->assertOk();
    orgRule($this->w->c1, 'factory_erp.job_reject_deduct', false);
    expect(($this->job)($wash['id'], 'bill', ['base_version' => 2], $this->accountant)->assertOk()->json('data.billed_minor'))->toBe(2000);
});

it('cancels a job order with nothing sent, and lists by status and order', function () {
    $job = ($this->make)()->assertCreated()->json('data');
    $used = ($this->make)()->assertCreated()->json('data');
    $sent = ($this->job)($used['id'], 'send', ['lines' => [($this->m)('quantity', 5)]])->assertCreated()->json('data');
    ($this->job)($used['id'], 'cancel', ['base_version' => 1, 'reason' => 'Vendor busy'])->assertStatus(409)->assertJsonPath('code', 'job_order_in_use');
    ($this->job)($used['id'], "moves/{$sent['moves'][0]['id']}/void", ['base_version' => 1, 'reason' => 'Not sent'])->assertOk();
    ($this->job)($used['id'], 'cancel', ['base_version' => 1, 'reason' => 'Vendor busy'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->job)($job['id'], 'cancel', ['base_version' => 1])->assertUnprocessable();

    $list = ($this->as)($this->sub)->getJson(($this->fac)('job-orders?status=open'))->assertOk()->json();
    expect(collect($list['data'])->pluck('id')->all())->toBe([$job['id']])
        ->and(collect($list['meta']['orders'])->firstWhere('id', $this->order['id'])['stages'])->toBe([['id' => $this->stages['print']['id'], 'code' => 'print', 'name' => 'Printing'], ['id' => $this->stages['pack']['id'], 'code' => 'pack', 'name' => 'Packing']])
        ->and(collect($list['meta']['vendors'])->pluck('name')->all())->toBe(['Rupa Print House']);
    expect(collect(($this->as)($this->sub)->getJson(($this->fac)('job-vendors?q=wash'))->assertOk()->json('data'))->pluck('name')->all())->toBe(['Blue Wash Ltd']);
});

it('keeps job work to its permission, the module being on, and its company and partner', function () {
    $job = ($this->make)()->assertCreated()->json('data');
    // The floor reads and writes the stages, not job work (rates are money).
    ($this->as)($this->floor)->getJson(($this->fac)('job-orders'))->assertForbidden();
    ($this->make)([], $this->floor)->assertForbidden();
    ($this->as)($this->floor)->getJson(($this->fac)("job-orders/{$job['id']}"))->assertForbidden();
    ($this->job)($job['id'], 'send', ['lines' => [($this->m)('quantity', 1)]], $this->floor)->assertForbidden();

    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['factory_erp.view', 'factory_erp.subcontract'], 'Elsewhere')), $this->w->c2);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['factory_erp.view', 'factory_erp.subcontract'], 'Other partner')), $this->w->c4);
    foreach ([[$c2, $this->w->c2], [$c4, $this->w->c4]] as [$token, $unit]) {
        ($this->as)($token)->getJson(($this->fac)("job-orders/{$job['id']}", $unit))->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)("job-orders/{$job['id']}/send", $unit), ['lines' => [($this->m)('quantity', 1)]])->assertNotFound();
        ($this->as)($token)->postJson(($this->fac)('job-orders', $unit), ['order_id' => $this->order['id'], 'stage_id' => $this->stages['print']['id'], 'vendor_party_id' => $this->printer,
            'rate_minor' => 1, 'rate_per' => 'piece', 'due_on' => '2026-11-05'])->assertNotFound();
        expect(($this->as)($token)->getJson(($this->fac)('job-orders', $unit))->assertOk()->json('data'))->toBe([]);
    }
    ($this->as)($c2)->getJson(($this->fac)("job-orders/{$job['id']}"))->assertNotFound();

    toggles()->disable($this->w->g1, 'factory_erp', 'Test', confirm: true);
    ($this->as)($this->sub)->getJson(($this->fac)('job-orders'))->assertForbidden();
    toggles()->enable($this->w->g1, 'factory_erp', 'Test');
    expect(($this->as)($this->sub)->getJson(($this->fac)('job-orders'))->json('data'))->toHaveCount(1);
});
