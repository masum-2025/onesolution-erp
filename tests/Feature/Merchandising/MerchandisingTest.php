<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Modules\Merchandising\Events\MaterialsBooked;
use Modules\Merchandising\Events\OrderAmended;
use Modules\Merchandising\Events\QuotationAccepted;

/*
 * MF-2a: a buyer's inquiry -> quotation revisions -> accepted -> the factory
 * order (FactoryErp, through its BuyerOrders) -> amendments -> TNA plan ->
 * materials booked as a requisition (Procurement); the approval rules with
 * a branch override; separation of duties; permissions, module off, and
 * company and partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-19 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['inventory', 'accounting', 'crm', 'factory_erp', 'procurement', 'merchandising'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $c1 = $this->w->c1;
    $this->ownerUser = createMember($c1);
    $this->owner = orgToken($this->ownerUser, $c1);
    setUpBooks($this, $this->owner, $c1)->assertCreated();
    $keeper = orgToken(staffWithRoles($c1, makeRole($c1, ['inventory.view', 'inventory.manage'], 'Store keeper')), $c1);
    $inv = fn (string $path, array $data) => $this->asToken($keeper)->postJson("/api/organizations/{$c1->id}/inventory/{$path}", $data)->assertCreated()->json('data');
    $kg = $inv('units', ['code' => 'KG', 'name' => ['en' => 'Kilogram'], 'decimals' => 3]);
    $this->fabric = $inv('items', ['sku' => 'FAB-JERSEY', 'name' => ['en' => 'Single jersey'], 'unit_id' => $kg['id'], 'kind' => 'stock']);

    $fac = fn (string $path) => "/api/organizations/{$c1->id}/factory/{$path}";
    $this->fac = $fac;
    $this->buyer = $this->asToken($this->owner)->postJson($fac('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $this->otherBuyer = $this->asToken($this->owner)->postJson($fac('buyers'), ['name' => 'Baltic Kids'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->owner, $c1);
    $style = fn (array $buyer, string $code) => $this->asToken($this->owner)->postJson($fac('styles'), ['buyer_id' => $buyer['id'], 'code' => $code, 'name' => 'Basic polo',
        'attribute_set_id' => $garment, 'variant_values' => ['size' => ['M', 'L'], 'color' => ['Navy']]])->assertCreated()->json('data');
    $this->style = $style($this->buyer, 'NW-2611');
    $this->otherStyle = $style($this->otherBuyer, 'BK-1');

    $this->merchUser = staffWithRoles($c1, makeRole($c1, ['merchandising.view', 'merchandising.manage'], 'Merchandiser'));
    $this->merch = orgToken($this->merchUser, $c1);
    $this->head = orgToken(staffWithRoles($c1, makeRole($c1, ['merchandising.view', 'merchandising.approve'], 'Head')), $c1);
    $this->floorUser = staffWithRoles($c1, makeRole($c1, ['merchandising.view', 'merchandising.tna'], 'Store'));
    $this->floor = orgToken($this->floorUser, $c1);

    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/merchandising/{$path}";
    $this->post = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->api)($path, $unit), $data);
    $this->step = fn (string $token, string $kind, array $record, string $step, array $data = []) => ($this->post)($token, "{$kind}/{$record['id']}/{$step}", ['base_version' => $record['version'], ...$data]);
    $this->inquiry = fn (array $extra = [], ?string $token = null) => ($this->post)($token ?? $this->merch, 'inquiries', [
        'buyer_id' => $this->buyer['id'], 'style_id' => $this->style['id'], 'title' => 'Polo for spring', 'season' => 'SS27', 'quantity' => 1200,
        'currency_code' => 'USD', 'target_price_minor' => 450, 'target_ship_on' => '2027-01-20', ...$extra,
    ])->assertCreated()->json('data');
    $this->quote = fn (array $inquiry, array $data = ['unit_price_minor' => 480]) => collect(($this->post)($this->merch, "inquiries/{$inquiry['id']}/quotations", $data)
        ->assertCreated()->json('data.quotations'))->first();
});

it('runs an inquiry through two quotation revisions, the order, an amendment, the TNA plan and the material booking', function () {
    Event::fake([QuotationAccepted::class, OrderAmended::class, MaterialsBooked::class]);

    // Written once; the same op id again returns it.
    $inquiry = ($this->inquiry)(['op_id' => 'phone-1']);
    expect($inquiry)->toMatchArray(['number' => 'INQ-2026-00001', 'status' => 'open', 'buyer' => 'Nordic Wear AB', 'merchandiser_id' => $this->merchUser->id])
        ->and($inquiry['style']['code'])->toBe('NW-2611')->and($inquiry['can']['quote'])->toBeTrue();
    expect(($this->inquiry)(['op_id' => 'phone-1'])['id'])->toBe($inquiry['id']);

    // Revision 1: the rule's first delivery term and validity; no approval needed, so sent from the draft.
    $first = ($this->quote)($inquiry);
    expect($first)->toMatchArray(['number' => 'QT-2026-00001', 'revision' => 1, 'status' => 'draft', 'incoterm' => 'FOB', 'currency_code' => 'USD',
        'quantity' => 1200, 'total_minor' => 576000, 'valid_until' => '2026-12-19'])
        ->and($first['can'])->toMatchArray(['submit' => false, 'send' => true]);
    ($this->post)($this->merch, "inquiries/{$inquiry['id']}/quotations", ['unit_price_minor' => 470])->assertStatus(409)->assertJsonPath('code', 'open_quotation');
    $first = ($this->step)($this->merch, 'quotations', $first, 'send')->assertOk()->json('data');
    expect($first['status'])->toBe('sent');
    $this->asToken($this->merch)->patchJson(($this->api)("quotations/{$first['id']}"), ['base_version' => $first['version'], 'unit_price_minor' => 1])->assertStatus(409);

    // The buyer counters: revision 2 at a lower price keeps the rest; revision 1 is superseded.
    $second = ($this->step)($this->merch, 'quotations', $first, 'revise', ['unit_price_minor' => 455, 'payment_terms' => 'LC at sight'])->assertCreated()->json('data');
    expect($second)->toMatchArray(['number' => 'QT-2026-00001', 'revision' => 2, 'status' => 'draft', 'unit_price_minor' => 455, 'incoterm' => 'FOB', 'payment_terms' => 'LC at sight']);
    $second = ($this->step)($this->merch, 'quotations', $second, 'send')->assertOk()->json('data');
    $second = ($this->step)($this->merch, 'quotations', $second, 'accept')->assertOk()->json('data');
    Event::assertDispatched(QuotationAccepted::class, fn ($event) => $event->quotationId === $second['id']);
    $inquiry = $this->asToken($this->merch)->getJson(($this->api)("inquiries/{$inquiry['id']}"))->assertOk()->json('data');
    expect($inquiry['status'])->toBe('won')->and(collect($inquiry['quotations'])->pluck('status', 'revision')->all())->toBe([2 => 'accepted', 1 => 'superseded'])
        ->and($inquiry['quotations'][0]['can']['convert'])->toBeTrue();

    // Made into the factory order with the garments TNA; retried, the same order.
    ($this->post)($this->merch, 'tna-templates/presets/garments/apply')->assertOk()->assertJsonPath('data.templates', 1);
    $template = collect($this->asToken($this->merch)->getJson(($this->api)('tna-templates'))->json('data'))->firstWhere('code', 'GARMENT');
    $convert = ['po_number' => 'NW-PO-77', 'tna_template_id' => $template['id'], 'op_id' => 'convert-1', 'lines' => [
        ['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 700], ['variant' => ['size' => 'L', 'color' => 'Navy'], 'quantity' => 500],
    ]];
    $order = ($this->post)($this->merch, "quotations/{$second['id']}/convert", $convert)->assertCreated()->json('data');
    expect($order)->toMatchArray(['status' => 'draft', 'currency' => 'USD', 'unit_price_minor' => 455, 'ship_on' => '2027-01-20', 'pieces' => 1200, 'po_number' => 'NW-PO-77', 'style_code' => 'NW-2611']);
    expect(($this->post)($this->merch, "quotations/{$second['id']}/convert", $convert)->json('data.id'))->toBe($order['id']);

    $full = $this->asToken($this->merch)->getJson(($this->api)("orders/{$order['id']}"))->assertOk()->json('data');
    $tasks = collect($full['tna']['tasks'])->keyBy('code');
    expect($full['buyer'])->toBe('Nordic Wear AB')->and($tasks)->toHaveCount(11)
        ->and($tasks['lab_dip']['planned_on'])->toBe('2026-11-26')->and($tasks['pp_sample']['planned_on'])->toBe('2026-12-16')
        ->and($tasks['ex_factory']['planned_on'])->toBe('2027-01-20')->and($full['can'])->toMatchArray(['amend' => true, 'plan' => false, 'book' => true]);

    // The store marks the lab dip done (not a date ahead); it cannot change the owner.
    $labDip = $tasks['lab_dip'];
    $this->asToken($this->floor)->patchJson(($this->api)("tna-tasks/{$labDip['id']}"), ['base_version' => 1, 'actual_on' => '2026-11-20'])
        ->assertUnprocessable()->assertJsonValidationErrors('actual_on');
    $this->asToken($this->floor)->patchJson(($this->api)("tna-tasks/{$labDip['id']}"), ['base_version' => 1, 'owner_id' => $this->floorUser->id])
        ->assertForbidden()->assertJsonPath('code', 'merchandiser_only');
    $done = $this->asToken($this->floor)->patchJson(($this->api)("tna-tasks/{$labDip['id']}"), ['base_version' => 1, 'actual_on' => '2026-11-19', 'note' => 'Shade B'])
        ->assertOk()->json('data');
    expect($done)->toMatchArray(['state' => 'done', 'actual_on' => '2026-11-19']);

    // The buyer moves the ship date and adds pieces: applied at once (no approval rule); open milestones move, done ones stay.
    ($this->post)($this->merch, "orders/{$order['id']}/amendments", ['base_version' => $order['version'] + 5, 'reason' => 'Buyer delay', 'ship_on' => '2027-01-30'])
        ->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    ($this->post)($this->merch, "orders/{$order['id']}/amendments", ['base_version' => $order['version'], 'reason' => 'Same', 'ship_on' => '2027-01-20'])
        ->assertUnprocessable()->assertJsonPath('code', 'nothing_changed');
    $amended = ($this->post)($this->merch, "orders/{$order['id']}/amendments", ['base_version' => $order['version'], 'reason' => 'Buyer moved the vessel', 'ship_on' => '2027-01-30',
        'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 800], ['variant' => ['size' => 'L', 'color' => 'Navy'], 'quantity' => 500]]])
        ->assertCreated()->json('data');
    expect($amended)->toMatchArray(['ship_on' => '2027-01-30', 'pieces' => 1300])
        ->and($amended['amendments'][0])->toMatchArray(['sequence' => 1, 'status' => 'applied', 'reason' => 'Buyer moved the vessel',
            'changes' => ['ship_on' => ['old' => '2027-01-20', 'new' => '2027-01-30'], 'lines' => ['old' => 1200, 'new' => 1300]]]);
    $tasks = collect($amended['tna']['tasks'])->keyBy('code');
    expect($tasks['pp_sample']['planned_on'])->toBe('2026-12-26')->and($tasks['lab_dip']['planned_on'])->toBe('2026-11-26')
        ->and($amended['tna']['ship_on'])->toBe('2027-01-30');
    Event::assertDispatched(OrderAmended::class);

    // Materials: the style's bill of materials, booked once as a requisition.
    ($this->post)($this->merch, "orders/{$order['id']}/book-materials")->assertUnprocessable()->assertJsonPath('code', 'no_materials');
    $this->asToken($this->owner)->putJson(($this->fac)("styles/{$this->style['id']}/bom"), ['base_version' => $this->style['version'],
        'lines' => [['item_id' => $this->fabric['id'], 'consumption_milli' => 2400, 'wastage_bp' => 0]]])->assertOk();
    $booked = ($this->post)($this->merch, "orders/{$order['id']}/book-materials", ['needed_by' => '2026-12-01'])->assertCreated()->json('data');
    expect($booked['booking'])->toMatchArray(['requisition_number' => 'PR-2026-00001', 'requisition_status' => 'submitted',
        'lines' => [['item_id' => $this->fabric['id'], 'quantity_milli' => 260000, 'ordered_milli' => 0]]])
        ->and($booked['can']['book'])->toBeFalse();
    expect(($this->post)($this->merch, "orders/{$order['id']}/book-materials")->json('data.booking.id'))->toBe($booked['booking']['id']);
    Event::assertDispatchedTimes(MaterialsBooked::class, 1);

    expect(AuditLog::query()->where('action', 'like', 'merchandising.%')->pluck('action')->countBy()->all())->toMatchArray([
        'merchandising.inquiry_created' => 1, 'merchandising.quotation_created' => 2, 'merchandising.quotation_sent' => 2,
        'merchandising.quotation_accepted' => 1, 'merchandising.order_made' => 1, 'merchandising.tna_created' => 1, 'merchandising.tna_task_updated' => 1,
        'merchandising.amendment_requested' => 1, 'merchandising.amendment_applied' => 1, 'merchandising.tna_shifted' => 1, 'merchandising.materials_booked' => 1,
    ]);
});

it('refuses bad input with messages per field or a code saying what to do', function () {
    ($this->post)($this->merch, 'inquiries', ['buyer_id' => $this->buyer['id'], 'title' => 'X', 'quantity' => 0, 'colour' => 'red'])
        ->assertUnprocessable()->assertJsonValidationErrors(['title', 'quantity', 'colour']);
    $person = $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/crm/contacts", ['name' => 'Karim', 'phone' => '01711-000001'])->assertCreated()->json('data');
    ($this->post)($this->merch, 'inquiries', ['buyer_id' => $person['id'], 'title' => 'Tee', 'quantity' => 10])->assertUnprocessable()->assertJsonPath('code', 'not_a_buyer');
    ($this->post)($this->merch, 'inquiries', ['buyer_id' => $this->buyer['id'], 'style_id' => $this->otherStyle['id'], 'title' => 'Tee', 'quantity' => 10])
        ->assertUnprocessable()->assertJsonPath('code', 'style_of_other_buyer');
    ($this->post)($this->merch, 'inquiries', ['buyer_id' => $this->buyer['id'], 'title' => 'Tee', 'quantity' => 10, 'merchandiser_id' => (string) str()->ulid()])
        ->assertUnprocessable()->assertJsonValidationErrors('merchandiser_id');

    $inquiry = ($this->inquiry)();
    ($this->post)($this->merch, "inquiries/{$inquiry['id']}/quotations", ['unit_price_minor' => 480, 'incoterm' => 'DAP'])
        ->assertUnprocessable()->assertJsonPath('code', 'incoterm_not_allowed');
    ($this->post)($this->merch, "inquiries/{$inquiry['id']}/quotations", [])->assertUnprocessable()->assertJsonValidationErrors('unit_price_minor');
    ($this->step)($this->merch, 'inquiries', $inquiry, 'lose')->assertUnprocessable()->assertJsonValidationErrors('reason');
    ($this->step)($this->merch, 'inquiries', $inquiry, 'archive')->assertNotFound()->assertJsonPath('code', 'unknown_step');
    $lost = ($this->step)($this->merch, 'inquiries', $inquiry, 'lose', ['reason' => 'Price too high'])->assertOk()->json('data');
    expect($lost)->toMatchArray(['status' => 'lost', 'lost_reason' => 'Price too high'])->and($lost['can']['quote'])->toBeFalse();
    ($this->post)($this->merch, "inquiries/{$inquiry['id']}/quotations", ['unit_price_minor' => 480])->assertStatus(409)->assertJsonPath('code', 'wrong_status');

    // An expired price cannot be accepted; the order needs a style and a ship date.
    $open = ($this->inquiry)(['style_id' => null, 'target_ship_on' => null]);
    $quote = ($this->step)($this->merch, 'quotations', ($this->quote)($open, ['unit_price_minor' => 480, 'valid_until' => '2026-11-25']), 'send')->json('data');
    $this->travelTo(CarbonImmutable::parse('2026-11-26 04:00:00', 'UTC'));
    $this->merch = orgToken($this->merchUser, $this->w->c1);
    ($this->step)($this->merch, 'quotations', $quote, 'accept')->assertUnprocessable()->assertJsonPath('code', 'quote_expired');
    $quote = ($this->step)($this->merch, 'quotations', $quote, 'revise', ['valid_until' => '2026-12-31'])->json('data');
    $quote = ($this->step)($this->merch, 'quotations', ($this->step)($this->merch, 'quotations', $quote, 'send')->json('data'), 'accept')->assertOk()->json('data');
    $lines = ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 10]]];
    ($this->post)($this->merch, "quotations/{$quote['id']}/convert", $lines)->assertUnprocessable()->assertJsonPath('code', 'style_needed');
    ($this->post)($this->merch, "quotations/{$quote['id']}/convert", ['style_id' => $this->style['id'], ...$lines])->assertUnprocessable()->assertJsonPath('code', 'no_ship_date');
    ($this->post)($this->merch, "quotations/{$quote['id']}/convert", ['style_id' => $this->style['id'], 'ship_on' => '2027-02-01', 'lines' => [['variant' => ['size' => 'XL', 'color' => 'Navy'], 'quantity' => 10]]])
        ->assertUnprocessable();
    // No TNA template given and no default: the order is made without a plan; making one then needs a template.
    $order = ($this->post)($this->merch, "quotations/{$quote['id']}/convert", ['style_id' => $this->style['id'], 'ship_on' => '2027-02-01', ...$lines])->assertCreated()->json('data');
    ($this->post)($this->merch, "orders/{$order['id']}/tna")->assertUnprocessable()->assertJsonPath('code', 'template_needed');
});

it('holds quotations and amendments for someone else where the rules say so, a branch overriding its company', function () {
    trustedOrgRule($this->w->b1, 'merchandising.quote_approval', true);
    trustedOrgRule($this->w->c1, 'merchandising.amendment_approval', true);
    expect(ruleFor('merchandising.quote_approval', $this->w->c1))->toBeFalse();

    // At the head office: sent straight away. At the branch: checked first.
    $office = ($this->quote)(($this->inquiry)());
    expect($office['can']['send'])->toBeTrue();
    $branch = ($this->quote)(($this->inquiry)(['unit_id' => $this->w->b1->id]));
    expect($branch['can'])->toMatchArray(['send' => false, 'submit' => true]);
    ($this->step)($this->merch, 'quotations', $branch, 'send')->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    $branch = ($this->step)($this->merch, 'quotations', $branch, 'submit')->assertOk()->json('data');
    expect($branch['status'])->toBe('submitted');
    ($this->step)($this->merch, 'quotations', $branch, 'approve')->assertForbidden();
    ($this->step)($this->head, 'quotations', $branch, 'return')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $branch = ($this->step)($this->head, 'quotations', $branch, 'return', ['reason' => 'Margin too thin'])->assertOk()->json('data');
    expect($branch)->toMatchArray(['status' => 'draft', 'return_reason' => 'Margin too thin']);
    $this->asToken($this->merch)->patchJson(($this->api)("quotations/{$branch['id']}"), ['base_version' => $branch['version'], 'unit_price_minor' => 520])->assertOk();
    $branch = ($this->step)($this->merch, 'quotations', $this->asToken($this->merch)->getJson(($this->api)("inquiries/{$branch['inquiry_id']}"))->json('data.quotations.0'), 'submit')->json('data');
    $branch = ($this->step)($this->head, 'quotations', $branch, 'approve')->assertOk()->json('data');
    expect($branch)->toMatchArray(['status' => 'approved', 'unit_price_minor' => 520]);
    expect(($this->step)($this->merch, 'quotations', $branch, 'send')->assertOk()->json('data.status'))->toBe('sent');

    // An amendment waits; the head applies it (or the merchandiser would be refused).
    $office = ($this->step)($this->merch, 'quotations', ($this->step)($this->merch, 'quotations', $office, 'send')->json('data'), 'accept')->json('data');
    $order = ($this->post)($this->merch, "quotations/{$office['id']}/convert", ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100]]])->assertCreated()->json('data');
    $waiting = ($this->post)($this->merch, "orders/{$order['id']}/amendments", ['base_version' => $order['version'], 'reason' => 'New price', 'unit_price_minor' => 470])
        ->assertCreated()->json('data');
    expect($waiting['unit_price_minor'])->toBe(480)->and($waiting['amendments'][0]['status'])->toBe('pending');
    $amendment = $waiting['amendments'][0];
    ($this->step)($this->merch, 'amendments', $amendment, 'approve')->assertForbidden();
    expect($this->asToken($this->head)->getJson(($this->api)("orders/{$order['id']}"))->json('data.amendments.0.can.approve'))->toBeTrue();
    $applied = ($this->step)($this->head, 'amendments', $amendment, 'approve')->assertOk()->json('data');
    expect($applied['unit_price_minor'])->toBe(470)->and($applied['amendments'][0]['status'])->toBe('applied');

    // Nobody decides on their own, where a company lets one person hold both sides.
    trustedOrgRule($this->w->c1, 'access.separation_of_duties', []);
    $both = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['merchandising.view', 'merchandising.manage', 'merchandising.approve'], 'Both')), $this->w->c1);
    $own = ($this->post)($both, "orders/{$order['id']}/amendments", ['base_version' => $applied['version'], 'reason' => 'Mine', 'po_number' => 'X-1'])->json('data.amendments.0');
    expect($own['can']['approve'])->toBeFalse();
    ($this->step)($both, 'amendments', $own, 'approve')->assertForbidden()->assertJsonPath('code', 'own_record');
});

it('counts milestones late or due soon, for the bell and for one owner, and re-plans to the factory ship date', function () {
    ($this->post)($this->merch, 'tna-templates/presets/generic/apply')->assertOk();
    trustedOrgRule($this->w->c1, 'merchandising.default_tna_template', 'generic');
    $quote = ($this->step)($this->merch, 'quotations', ($this->step)($this->merch, 'quotations', ($this->quote)(($this->inquiry)()), 'send')->json('data'), 'accept')->json('data');
    $order = ($this->post)($this->merch, "quotations/{$quote['id']}/convert", ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 100]]])->json('data');
    $plan = $this->asToken($this->merch)->getJson(($this->api)("orders/{$order['id']}"))->json('data.tna');
    expect($plan['tasks'])->toHaveCount(6)->and($plan['tasks'][0])->toMatchArray(['code' => 'material_booking', 'planned_on' => '2026-11-22', 'state' => 'due']);
    $booking = $plan['tasks'][0];
    $this->asToken($this->merch)->patchJson(($this->api)("tna-tasks/{$booking['id']}"), ['base_version' => 1, 'owner_id' => $this->floorUser->id])->assertOk();

    // Three days on: material booking is late (warning 3 days); the store sees it as theirs.
    $this->travelTo(CarbonImmutable::parse('2026-11-23 04:00:00', 'UTC'));
    [$this->merch, $this->floor, $this->owner] = [orgToken($this->merchUser, $this->w->c1), orgToken($this->floorUser, $this->w->c1), orgToken($this->ownerUser, $this->w->c1)];
    $due = $this->asToken($this->floor)->getJson(($this->api)('tna/due'))->assertOk()->json('data');
    expect($due)->toHaveCount(1)->and($due[0])->toMatchArray(['code' => 'material_booking', 'state' => 'late', 'owner_id' => $this->floorUser->id, 'factory_order_id' => $order['id']]);
    expect($this->asToken($this->merch)->getJson(($this->api)('tna/due?mine=1'))->json('data'))->toBe([]);
    $bell = collect($this->asToken($this->floor)->getJson('/api/attention')->assertOk()->json('data'))->keyBy('key');
    expect($bell['merchandising.tna_late']['count'])->toBe(1)->and($bell['merchandising.tna_mine']['count'])->toBe(1);
    $orders = collect($this->asToken($this->merch)->getJson(($this->api)('orders'))->assertOk()->json('data'));
    expect($orders->firstWhere('id', $order['id'])['tna'])->toMatchArray(['late' => 1, 'waiting' => 5]);

    // The factory moves the ship date itself: re-plan moves what is not done.
    $this->asToken($this->owner)->patchJson(($this->fac)("orders/{$order['id']}"), ['base_version' => $order['version'], 'ship_on' => '2027-02-20'])->assertOk();
    $replanned = ($this->post)($this->merch, "orders/{$order['id']}/tna/replan", ['base_version' => $plan['version']])->assertOk()->json('data.tna');
    expect($replanned['ship_on'])->toBe('2027-02-20')->and(collect($replanned['tasks'])->firstWhere('code', 'delivery')['planned_on'])->toBe('2027-02-20');
    ($this->post)($this->merch, "orders/{$order['id']}/tna/replan", ['base_version' => $plan['version']])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    ($this->post)($this->merch, "orders/{$order['id']}/tna")->assertStatus(409)->assertJsonPath('code', 'tna_exists');
});

it('keeps TNA templates unique per company, switched off rather than used, and presets added once', function () {
    $template = ($this->post)($this->merch, 'tna-templates', ['code' => 'sofa', 'name' => ['en' => 'Sofa', 'bn' => 'সোফা'], 'tasks' => [
        ['code' => 'frame', 'name' => ['en' => 'Frame done'], 'anchor' => 'ship_on', 'offset_days' => -10],
        ['code' => 'frame', 'name' => ['en' => 'Again'], 'anchor' => 'ship_on', 'offset_days' => -5],
    ]])->assertUnprocessable()->assertJsonValidationErrors('tasks');
    $template = ($this->post)($this->merch, 'tna-templates', ['code' => 'sofa', 'name' => ['en' => 'Sofa', 'bn' => 'সোফা'], 'tasks' => [
        ['code' => 'frame', 'name' => ['en' => 'Frame done'], 'anchor' => 'ship_on', 'offset_days' => -10, 'is_critical' => true],
    ]])->assertCreated()->json('data');
    expect($template)->toMatchArray(['code' => 'SOFA', 'name' => 'Sofa', 'is_active' => true])->and($template['tasks'][0])->toMatchArray(['code' => 'frame', 'offset_days' => -10]);
    ($this->post)($this->merch, 'tna-templates', ['code' => 'SOFA', 'name' => ['en' => 'Sofa 2'], 'tasks' => [['code' => 'a', 'name' => ['en' => 'Aa'], 'anchor' => 'order_on', 'offset_days' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    ($this->post)($this->head, 'tna-templates', ['code' => 'X', 'name' => ['en' => 'Xx'], 'tasks' => [['code' => 'a', 'name' => ['en' => 'Aa'], 'anchor' => 'order_on', 'offset_days' => 1]]])->assertForbidden();
    $off = $this->asToken($this->merch)->patchJson(($this->api)("tna-templates/{$template['id']}"), ['base_version' => 1, 'is_active' => false])->assertOk()->json('data');
    expect($off['is_active'])->toBeFalse();

    expect(collect($this->asToken($this->head)->getJson(($this->api)('tna-templates/presets'))->assertOk()->json('data'))->pluck('key')->all())->toBe(['furniture', 'garments', 'generic']);
    ($this->post)($this->merch, 'tna-templates/presets/furniture/apply')->assertOk()->assertJsonPath('data.templates', 1);
    ($this->post)($this->merch, 'tna-templates/presets/furniture/apply')->assertOk()->assertJsonPath('data.templates', 0);
    ($this->post)($this->merch, 'tna-templates/presets/..%2Fsecret/apply')->assertNotFound();

    // A switched-off template is not offered and cannot plan an order.
    $quote = ($this->step)($this->merch, 'quotations', ($this->step)($this->merch, 'quotations', ($this->quote)(($this->inquiry)()), 'send')->json('data'), 'accept')->json('data');
    ($this->post)($this->merch, "quotations/{$quote['id']}/convert", ['tna_template_id' => $template['id'], 'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 10]]])
        ->assertUnprocessable()->assertJsonPath('code', 'template_inactive');
    expect(collect($this->asToken($this->merch)->getJson(($this->api)('lookups'))->assertOk()->json('data.tna_templates'))->pluck('code')->all())->toBe(['FURNITURE']);
});

it('says when materials cannot be booked because purchasing is off', function () {
    $quote = ($this->step)($this->merch, 'quotations', ($this->step)($this->merch, 'quotations', ($this->quote)(($this->inquiry)()), 'send')->json('data'), 'accept')->json('data');
    $order = ($this->post)($this->merch, "quotations/{$quote['id']}/convert", ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 10]]])->json('data');
    toggles()->disable($this->w->g1, 'procurement', 'Test', confirm: true);
    $full = $this->asToken($this->merch)->getJson(($this->api)("orders/{$order['id']}"))->assertOk()->json('data');
    expect($full['can']['book'])->toBeFalse();
    ($this->post)($this->merch, "orders/{$order['id']}/book-materials")->assertUnprocessable()->assertJsonPath('code', 'procurement_off');
});

it('keeps merchandising to its permissions, the module being on, and the company and partner it belongs to', function () {
    $office = ($this->inquiry)();
    $branch = ($this->inquiry)(['unit_id' => $this->w->b1->id]);

    // No merchandising permission: refused; a viewer or the store cannot write.
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['crm.view'], 'Not merchandising')), $this->w->c1);
    $this->asToken($hr)->getJson(($this->api)('inquiries'))->assertForbidden();
    ($this->post)($this->floor, 'inquiries', ['buyer_id' => $this->buyer['id'], 'title' => 'Tee', 'quantity' => 10])->assertForbidden();
    ($this->post)($this->head, "inquiries/{$office['id']}/quotations", ['unit_price_minor' => 10])->assertForbidden();

    // A branch reader sees the branch's inquiry, not the head office's.
    $reader = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['merchandising.view'], 'Branch viewer')), $this->w->b1);
    expect(collect($this->asToken($reader)->getJson(($this->api)('inquiries', $this->w->b1))->assertOk()->json('data'))->pluck('id')->all())->toBe([$branch['id']]);
    $this->asToken($reader)->getJson(($this->api)("inquiries/{$office['id']}", $this->w->b1))->assertNotFound();

    // Another company of the same partner, and another partner's client: not found; their orders neither.
    $quote = ($this->step)($this->merch, 'quotations', ($this->step)($this->merch, 'quotations', ($this->quote)($office), 'send')->json('data'), 'accept')->json('data');
    $order = ($this->post)($this->merch, "quotations/{$quote['id']}/convert", ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 10]]])->json('data');
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['merchandising.view', 'merchandising.manage'], 'Elsewhere')), $this->w->c2);
    $this->asToken($c2)->getJson(($this->api)("inquiries/{$office['id']}"))->assertNotFound();
    $this->asToken($c2)->getJson(($this->api)("inquiries/{$office['id']}", $this->w->c2))->assertNotFound();
    $this->asToken($c2)->getJson(($this->api)("orders/{$order['id']}", $this->w->c2))->assertNotFound();
    ($this->post)($c2, "orders/{$order['id']}/amendments", ['base_version' => 1, 'reason' => 'Mine now', 'po_number' => 'X'], $this->w->c2)->assertNotFound();
    ($this->post)($c2, 'inquiries', ['buyer_id' => $this->buyer['id'], 'title' => 'Tee', 'quantity' => 10], $this->w->c2)->assertUnprocessable()->assertJsonPath('code', 'not_a_buyer');
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['merchandising.view'], 'Other partner')), $this->w->c4);
    $this->asToken($c4)->getJson(($this->api)('inquiries'))->assertNotFound();
    expect($this->asToken($c4)->getJson(($this->api)('inquiries', $this->w->c4))->assertOk()->json('data'))->toBe([])
        ->and($this->asToken($c4)->getJson(($this->api)('orders', $this->w->c4))->assertOk()->json('data'))->toBe([]);

    // Module off at the group: refused, and gone from the bell; data kept.
    toggles()->disable($this->w->g1, 'merchandising', 'Test', confirm: true);
    $this->asToken($this->merch)->getJson(($this->api)('inquiries'))->assertForbidden();
    $this->asToken($this->merch)->getJson(($this->api)("orders/{$order['id']}"))->assertForbidden();
    toggles()->enable($this->w->g1, 'merchandising', 'Test');
    expect($this->asToken($this->merch)->getJson(($this->api)('inquiries'))->assertOk()->json('data'))->toHaveCount(2);
});

it('gives the forms the buyers, a buyer\'s styles, the people and the terms, only of the company asked about', function () {
    $look = $this->asToken($this->floor)->getJson(($this->api)('lookups?buyer_id='.$this->buyer['id']))->assertOk()->json('data');
    expect(collect($look['buyers'])->pluck('name')->sort()->values()->all())->toBe(['Baltic Kids', 'Nordic Wear AB'])
        ->and(collect($look['styles'])->pluck('code')->all())->toBe(['NW-2611'])
        ->and($look['styles'][0]['variant_values'])->toBe([['code' => 'size', 'values' => ['M', 'L']], ['code' => 'color', 'values' => ['Navy']]])
        ->and(collect($look['people'])->pluck('id')->all())->toContain($this->merchUser->id, $this->floorUser->id)
        ->and($look)->toMatchArray(['incoterms' => ['FOB', 'CIF', 'CFR', 'EXW', 'DDP'], 'currency_code' => 'BDT', 'quote_validity_days' => 30, 'quote_approval' => false, 'today' => '2026-11-19']);
    expect($this->asToken($this->floor)->getJson(($this->api)('lookups'))->json('data.styles'))->toBe([]);

    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['merchandising.view'], 'Other partner')), $this->w->c4);
    $this->asToken($c4)->getJson(($this->api)('lookups'))->assertNotFound();
    $other = $this->asToken($c4)->getJson(($this->api)('lookups?buyer_id='.$this->buyer['id'], $this->w->c4))->assertOk()->json('data');
    expect($other['buyers'])->toBe([])->and($other['styles'])->toBe([])->and(collect($other['people'])->pluck('id')->all())->not->toContain($this->merchUser->id);
});
