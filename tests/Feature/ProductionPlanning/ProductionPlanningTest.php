<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\ProductionPlanning\Events\PlanCancelled;
use Modules\ProductionPlanning\Events\PlanFirmed;

/*
 * MF-4a: production planning. Plans of orders on lines with their days
 * worked out from capacity (people × minutes × efficiency ÷ minutes per
 * piece), the learning curve, weekly days off, the calendar and the minutes
 * the plan before left; firm plans never pushed by planning; split, move,
 * cancel, done; late for shipping; material shortages with a requisition
 * through Procurement; plan against actual output; a branch rule;
 * permissions, module off, and company and partner isolation.
 *
 * Monday 23 Nov 2026. Line L-01: 20 people × 480 minutes × 60% = 5,760
 * standard minutes a day; a polo takes 12.5 minutes: 460 pieces a day.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'factory'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['inventory', 'accounting', 'crm', 'factory_erp', 'procurement', 'production_planning'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $c1 = $this->w->c1;
    $this->owner = orgToken(createMember($c1), $c1);
    setUpBooks($this, $this->owner, $c1, ['template' => 'factory'])->assertCreated();
    $keeper = orgToken(staffWithRoles($c1, makeRole($c1, ['inventory.view', 'inventory.manage'], 'Store keeper')), $c1);
    $inv = fn (string $path, array $data) => $this->asToken($keeper)->postJson("/api/organizations/{$c1->id}/inventory/{$path}", $data)->assertCreated()->json('data');
    $kg = $inv('units', ['code' => 'KG', 'name' => ['en' => 'Kilogram'], 'decimals' => 3]);
    $pcs = $inv('units', ['code' => 'PCS', 'name' => ['en' => 'Pieces'], 'decimals' => 0]);
    $this->store = $inv('warehouses', ['code' => 'MAIN', 'name' => ['en' => 'Main store'], 'unit_id' => $c1->id]);
    $this->fabric = $inv('items', ['sku' => 'FAB-JERSEY', 'name' => ['en' => 'Single jersey'], 'unit_id' => $kg['id'], 'kind' => 'stock']);
    $this->button = $inv('items', ['sku' => 'BTN-12L', 'name' => ['en' => 'Button 12L'], 'unit_id' => $pcs['id'], 'kind' => 'stock']);
    // 300 kg of fabric, 5,000 buttons in the store.
    $receipt = $inv('documents', ['type' => 'receipt', 'warehouse_id' => $this->store['id'], 'document_date' => '2026-11-20', 'lines' => [
        ['item_id' => $this->fabric['id'], 'quantity_milli' => 300000, 'unit_cost_minor' => 45000],
        ['item_id' => $this->button['id'], 'quantity_milli' => 5000000, 'unit_cost_minor' => 80],
    ]]);
    $this->asToken($keeper)->postJson("/api/organizations/{$c1->id}/inventory/documents/{$receipt['id']}/post", ['base_version' => $receipt['version']])->assertOk();

    $this->fac = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $c1)->id."/factory/{$path}";
    $buyer = $this->asToken($this->owner)->postJson(($this->fac)('buyers'), ['name' => 'Nordic Wear AB'])->assertCreated()->json('data');
    $garment = garmentSet($this, $this->owner, $c1);
    $style = $this->asToken($this->owner)->postJson(($this->fac)('styles'), ['buyer_id' => $buyer['id'], 'code' => 'NW-2611', 'name' => 'Basic polo',
        'attribute_set_id' => $garment, 'variant_values' => ['size' => ['M', 'L'], 'color' => ['Navy']]])->assertCreated()->json('data');
    $this->style = $style;
    // Fabric 2.400 kg a dozen +5%, 24 buttons a dozen; 12.5 minutes a piece.
    $this->asToken($this->owner)->putJson(($this->fac)("styles/{$style['id']}/bom"), ['base_version' => $style['version'], 'lines' => [
        ['item_id' => $this->fabric['id'], 'consumption_milli' => 2400, 'wastage_bp' => 500],
        ['item_id' => $this->button['id'], 'consumption_milli' => 24000, 'wastage_bp' => 0],
    ]])->assertOk();
    $version = $this->asToken($this->owner)->getJson(($this->fac)("styles/{$style['id']}"))->json('data.version');
    $this->asToken($this->owner)->putJson(($this->fac)("styles/{$style['id']}/operations"), ['base_version' => $version, 'lines' => [['name' => 'All', 'smv_milli' => 12500]]])->assertOk();
    $this->order = function (int $pieces, string $shipOn, bool $confirm = true, $unit = null) {
        $order = $this->asToken($this->owner)->postJson(($this->fac)('orders', $unit), ['style_id' => $this->style['id'], 'ship_on' => $shipOn,
            'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => $pieces]]])->assertCreated()->json('data');
        if ($confirm) {
            $this->asToken($this->owner)->postJson(($this->fac)("orders/{$order['id']}/confirm", $unit), ['base_version' => 1])->assertOk();
        }

        return $order;
    };
    $this->order1 = ($this->order)(1000, '2026-12-04');
    $this->order2 = ($this->order)(500, '2026-11-27');
    $this->line1 = $this->asToken($this->owner)->postJson(($this->fac)('lines'), ['code' => 'L-01', 'name' => 'Line 1', 'machines' => 20])->assertCreated()->json('data');
    $this->line2 = $this->asToken($this->owner)->postJson(($this->fac)('lines'), ['code' => 'L-02', 'name' => 'Line 2', 'machines' => 10])->assertCreated()->json('data');

    $this->plannerUser = staffWithRoles($c1, makeRole($c1, ['production_planning.view', 'production_planning.plan'], 'Planner'));
    $this->planner = orgToken($this->plannerUser, $c1);
    $this->head = orgToken(staffWithRoles($c1, makeRole($c1, ['production_planning.view', 'production_planning.manage'], 'Production head')), $c1);
    $this->viewer = orgToken(staffWithRoles($c1, makeRole($c1, ['production_planning.view'], 'Viewer')), $c1);

    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/production-planning/{$path}";
    $this->post = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->api)($path, $unit), $data);
    $this->patch = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->patchJson(($this->api)($path, $unit), $data);
    $this->get = fn (string $token, string $path, $unit = null) => $this->asToken($token)->getJson(($this->api)($path, $unit));
    $this->step = fn (string $token, array $plan, string $step, array $data = []) => ($this->post)($token, "plans/{$plan['id']}/{$step}", ['base_version' => $plan['version'], ...$data]);
    $this->plan = fn (array $order, array $line, int $quantity, array $extra = [], ?string $token = null) => ($this->post)($token ?? $this->planner, 'plans', [
        'order_id' => $order['id'], 'line_id' => $line['id'], 'quantity' => $quantity, ...$extra,
    ]);
    $this->days = fn (array $plan) => collect($plan['days'])->mapWithKeys(fn (array $day) => [$day['day'] => $day['target']])->all();

    ($this->post)($this->head, 'presets/garments/apply')->assertOk();
    $this->curves = collect(($this->get)($this->head, 'setup')->json('data.curves'))->keyBy('code');
    ($this->post)($this->head, 'capacities', ['line_id' => $this->line1['id'], 'effective_from' => '2026-11-01', 'operators' => 20, 'minutes_per_day' => 480, 'efficiency_bp' => 6000])->assertCreated();
});

it('works out start, end and daily targets from capacity, the learning curve, weekly days off and the minutes left by the plan before', function () {
    $a = ($this->plan)($this->order1, $this->line1, 1000, ['op_id' => 'pp-1'])->assertCreated()->json('data');
    expect($a)->toMatchArray(['number' => 'PP-2026-00001', 'status' => 'draft', 'smv_milli' => 12500, 'start_on' => '2026-11-23', 'end_on' => '2026-11-25',
        'sequence' => 1, 'ship_state' => 'ok', 'order_number' => $this->order1['number'], 'line_code' => 'L-01'])
        ->and(($this->days)($a))->toBe(['2026-11-23' => 460, '2026-11-24' => 460, '2026-11-25' => 80])
        ->and($a['can'])->toMatchArray(['edit' => true, 'firm' => true, 'done' => false]);
    expect(($this->plan)($this->order1, $this->line1, 1000, ['op_id' => 'pp-1'])->json('data.id'))->toBe($a['id']);

    // A new style: 50% on its first day, 65%, 80% …; it starts in what plan A left on Wednesday; Friday is the weekly day off.
    $b = ($this->plan)($this->order2, $this->line1, 500, ['curve_id' => $this->curves['new_style']['id']])->assertCreated()->json('data');
    expect(($this->days)($b))->toBe(['2026-11-25' => 190, '2026-11-26' => 299, '2026-11-28' => 11])
        ->and($b)->toMatchArray(['start_on' => '2026-11-25', 'end_on' => '2026-11-28', 'sequence' => 2, 'ship_state' => 'late', 'curve_steps' => [50, 65, 80, 90, 100]]);

    // No more than the order: 422 with what is left; an unconfirmed order cannot be planned; minutes typed win.
    ($this->plan)($this->order1, $this->line1, 1)->assertUnprocessable()->assertJsonPath('code', 'over_planned');
    $draft = ($this->order)(100, '2026-12-20', false);
    ($this->plan)($draft, $this->line1, 100)->assertUnprocessable()->assertJsonPath('code', 'order_not_open');
    ($this->plan)($this->order1, $this->line1, 0)->assertUnprocessable()->assertJsonValidationErrors('quantity');
    ($this->plan)($this->order1, $this->line1, 5, ['unit_id' => $this->w->c1->id])->assertUnprocessable();

    // The board: each day's capacity and load; Friday has none.
    $board = ($this->get)($this->viewer, 'board?from=2026-11-23&to=2026-11-29')->assertOk()->json();
    $l1 = collect(collect($board['data']['lines'])->firstWhere('code', 'L-01')['days'])->keyBy('day');
    expect($l1['2026-11-23'])->toBe(['day' => '2026-11-23', 'capacity_milli' => 5760000, 'used_milli' => 5760000, 'load_bp' => 10000])
        ->and($l1['2026-11-25']['used_milli'])->toBe(5760000)
        ->and($l1['2026-11-27'])->toMatchArray(['capacity_milli' => 0, 'load_bp' => null])
        ->and($l1['2026-11-28']['used_milli'])->toBe(171875)
        ->and(collect($board['data']['plans'])->pluck('number')->all())->toBe(['PP-2026-00001', 'PP-2026-00002'])
        ->and($board['meta'])->toMatchArray(['from' => '2026-11-23', 'to' => '2026-11-29', 'today' => '2026-11-23']);
    // Line 2 has no capacity row: one person per machine, the factory's shift and target efficiency.
    expect(collect(collect($board['data']['lines'])->firstWhere('code', 'L-02')['days'])->first()['capacity_milli'])->toBe(2880000);

    expect(($this->get)($this->viewer, 'orders/unplanned')->json('data'))->toBe([])
        ->and(collect(($this->get)($this->viewer, 'late')->json('data'))->pluck('id')->all())->toBe([$b['id']])
        ->and(AuditLog::query()->where('action', 'production_planning.plan_created')->count())->toBe(2);
});

it('moves draft plans when the line changes, and never lets planning push a firm plan later', function () {
    $a = ($this->plan)($this->order1, $this->line1, 800)->json('data');
    $b = ($this->plan)($this->order2, $this->line1, 500)->json('data');
    expect($b['start_on'])->toBe('2026-11-24');
    $b = ($this->step)($this->planner, $b, 'firm')->assertOk()->json('data');
    expect($b)->toMatchArray(['status' => 'firm', 'earliest_on' => '2026-11-24'])->and($b['can'])->toMatchArray(['edit' => false, 'unfirm' => true]);

    // More pieces on A, or a plan in front of B: B would start later, so refused, nothing changed.
    $a = ($this->get)($this->planner, "plans/{$a['id']}")->json('data');
    ($this->patch)($this->planner, "plans/{$a['id']}", ['base_version' => $a['version'], 'quantity' => 1000])->assertStatus(409)
        ->assertJsonPath('code', 'firm_would_move')->assertJsonPath('plan', 'PP-2026-00002');
    ($this->plan)($this->order1, $this->line1, 200)->assertStatus(409)->assertJsonPath('code', 'firm_would_move');
    expect(($this->get)($this->planner, "plans/{$a['id']}")->json('data.quantity'))->toBe(800);
    // After B, from the next Monday: fine.
    $c = ($this->plan)($this->order1, $this->line1, 200, ['earliest_on' => '2026-11-30'])->assertCreated()->json('data');
    expect($c)->toMatchArray(['start_on' => '2026-11-30', 'sequence' => 3]);
    ($this->patch)($this->planner, "plans/{$b['id']}", ['base_version' => $b['version'], 'quantity' => 400])->assertStatus(409)->assertJsonPath('code', 'wrong_status');

    // Unfirmed, B moves with A.
    $b = ($this->step)($this->planner, $b, 'unfirm')->assertOk()->json('data');
    ($this->step)($this->planner, $c, 'cancel', ['reason' => 'Order split'])->assertOk();
    $a = ($this->patch)($this->planner, "plans/{$a['id']}", ['base_version' => $a['version'], 'quantity' => 1000])->assertOk()->json('data');
    expect(($this->get)($this->planner, "plans/{$b['id']}")->json('data.start_on'))->toBe('2026-11-25');

    // A closed day for the whole factory and overtime on Friday for line 1 (the line's own day wins).
    $closed = ($this->post)($this->head, 'calendar-days', ['day' => '2026-11-24', 'kind' => 'closed', 'note' => 'Strike'])->assertCreated()->json('data');
    expect($closed)->toMatchArray(['unit_id' => $this->w->c1->id, 'line_id' => null, 'kind' => 'closed', 'minutes' => null]);
    $a = ($this->get)($this->planner, "plans/{$a['id']}")->json('data');
    expect(($this->days)($a))->toBe(['2026-11-23' => 460, '2026-11-25' => 460, '2026-11-26' => 80]);
    ($this->post)($this->head, 'calendar-days', ['line_id' => $this->line1['id'], 'day' => '2026-11-27', 'kind' => 'overtime', 'minutes' => 240])->assertCreated();
    $board = collect(collect(($this->get)($this->viewer, 'board?from=2026-11-27&to=2026-11-27')->json('data.lines'))->firstWhere('code', 'L-01')['days']);
    expect($board[0]['capacity_milli'])->toBe(2880000);
    ($this->post)($this->head, 'calendar-days', ['day' => '2026-11-24', 'kind' => 'short', 'minutes' => 300])->assertUnprocessable()->assertJsonPath('code', 'day_taken');
    ($this->post)($this->head, 'calendar-days', ['day' => '2026-11-26', 'kind' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('minutes');
    ($this->post)($this->head, 'capacities', ['line_id' => $this->line1['id'], 'effective_from' => '2026-11-01', 'operators' => 10, 'minutes_per_day' => 480, 'efficiency_bp' => 6000])
        ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    // Gone again: the plans move back.
    $this->asToken($this->head)->deleteJson(($this->api)("calendar-days/{$closed['id']}"), ['base_version' => $closed['version']])->assertNoContent();
    expect(($this->get)($this->planner, "plans/{$a['id']}")->json('data.end_on'))->toBe('2026-11-25');

    // Setup is for the head, planning for the planner.
    ($this->post)($this->planner, 'calendar-days', ['day' => '2026-11-30', 'kind' => 'closed'])->assertForbidden();
    ($this->plan)($this->order2, $this->line2, 1, [], $this->head)->assertForbidden();
    expect(AuditLog::query()->where('action', 'production_planning.calendar_day_removed')->count())->toBe(1);
});

it('splits a plan onto another line, firms, finishes and cancels it, with events', function () {
    Event::fake([PlanFirmed::class, PlanCancelled::class]);
    $a = ($this->plan)($this->order1, $this->line1, 1000)->json('data');
    $a = ($this->step)($this->planner, $a, 'split', ['quantity' => 600, 'line_id' => $this->line2['id']])->assertOk()->json('data');
    expect($a['quantity'])->toBe(600)->and(($this->days)($a))->toBe(['2026-11-23' => 460, '2026-11-24' => 140]);
    $rest = collect(($this->get)($this->viewer, "plans?line_id={$this->line2['id']}")->json('data'))->first();
    $rest = ($this->get)($this->viewer, "plans/{$rest['id']}")->json('data');
    // 10 people: 230 a day.
    expect($rest)->toMatchArray(['number' => 'PP-2026-00002', 'quantity' => 400, 'status' => 'draft'])->and(($this->days)($rest))->toBe(['2026-11-23' => 230, '2026-11-24' => 170]);
    // A plan keeps at least one piece less than it has.
    ($this->step)($this->planner, $a, 'split', ['quantity' => 600])->assertUnprocessable()->assertJsonPath('code', 'over_planned');
    ($this->step)($this->planner, [...$a, 'version' => $a['version'] - 1], 'split', ['quantity' => 100])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    ($this->step)($this->planner, $rest, 'done')->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    ($this->step)($this->planner, $rest, 'fly')->assertNotFound()->assertJsonPath('code', 'unknown_step');
    ($this->step)($this->planner, $rest, 'cancel')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $cancelled = ($this->step)($this->planner, $rest, 'cancel', ['reason' => 'Moved to subcontract'])->assertOk()->json('data');
    expect($cancelled)->toMatchArray(['status' => 'cancelled', 'days' => [], 'cancel_reason' => 'Moved to subcontract']);
    Event::assertDispatched(PlanCancelled::class, fn ($event) => $event->planId === $rest['id'] && $event->orderId === $this->order1['id']);
    expect(collect(($this->get)($this->viewer, 'orders/unplanned')->json('data'))->firstWhere('id', $this->order1['id']))->toMatchArray(['planned' => 600, 'open' => 400]);

    $a = ($this->get)($this->planner, "plans/{$a['id']}")->json('data');
    $a = ($this->step)($this->planner, $a, 'firm')->assertOk()->json('data');
    Event::assertDispatched(PlanFirmed::class, fn ($event) => $event->planId === $a['id'] && $event->lineId === $this->line1['id']);
    $done = ($this->step)($this->planner, $a, 'done')->assertOk()->json('data');
    // Days after today are given back.
    expect($done['status'])->toBe('done')->and(($this->days)($done))->toBe(['2026-11-23' => 460]);
});

it('lists material shortages of planned orders and raises one requisition per order through purchasing', function () {
    ($this->plan)($this->order1, $this->line1, 1000)->assertCreated();
    ($this->plan)($this->order2, $this->line1, 500)->assertCreated();

    // 1,000 polos need 210 kg of fabric, 500 need 105; 300 kg in the store go to the order that starts first.
    $mrp = ($this->get)($this->viewer, 'mrp')->assertOk()->json('data');
    expect($mrp['procurement'])->toBeTrue()->and(collect($mrp['orders'])->pluck('order_id')->all())->toBe([$this->order1['id'], $this->order2['id']]);
    $first = collect($mrp['orders'][0]['lines'])->keyBy('item_sku');
    $second = collect($mrp['orders'][1]['lines'])->keyBy('item_sku');
    expect($first['FAB-JERSEY'])->toMatchArray(['need_milli' => 210000, 'covered_milli' => 210000, 'short_milli' => 0])
        ->and($second['FAB-JERSEY'])->toMatchArray(['need_milli' => 105000, 'covered_milli' => 90000, 'short_milli' => 15000])
        ->and($second['BTN-12L']['short_milli'])->toBe(0)
        ->and($mrp['orders'][1])->toMatchArray(['first_start' => '2026-11-25', 'needed_by' => '2026-11-18', 'overdue' => true, 'short' => true, 'requisition' => null])
        ->and($mrp['items'])->toBe([['item_id' => $this->fabric['id'], 'item_sku' => 'FAB-JERSEY', 'item_name' => 'Single jersey',
            'on_hand_milli' => 300000, 'ordered_milli' => 0, 'requested_milli' => 0, 'short_milli' => 15000]]);

    // 10 kg already on an approved purchase order.
    $po = (string) Str::ulid();
    DB::table('pro_orders')->insert(['id' => $po, 'organization_id' => $this->w->c1->id, 'unit_id' => $this->w->c1->id, 'number' => 'PO-2026-00001', 'status' => 'approved',
        'party_id' => (string) Str::ulid(), 'warehouse_id' => $this->store['id'], 'currency_code' => 'BDT', 'order_date' => '2026-11-20', 'total_minor' => 460000,
        'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('pro_order_lines')->insert(['id' => (string) Str::ulid(), 'organization_id' => $this->w->c1->id, 'order_id' => $po, 'line_no' => 1,
        'item_id' => $this->fabric['id'], 'quantity_milli' => 10000, 'unit_price_minor' => 46000]);
    expect(($this->get)($this->viewer, 'mrp')->json('data.items.0'))->toMatchArray(['ordered_milli' => 10000, 'short_milli' => 5000]);

    // The shortage on a requisition, once; then it counts as coming.
    ($this->post)($this->viewer, "orders/{$this->order2['id']}/requisition")->assertForbidden();
    ($this->post)($this->planner, "orders/{$this->order1['id']}/requisition")->assertUnprocessable()->assertJsonPath('code', 'nothing_short');
    $requisition = ($this->post)($this->planner, "orders/{$this->order2['id']}/requisition")->assertCreated()->json('data');
    expect(($this->post)($this->planner, "orders/{$this->order2['id']}/requisition")->json('data.id'))->toBe($requisition['id']);
    $row = DB::table('pro_requisitions')->where('id', $requisition['id'])->first();
    expect($row)->toMatchObject(['source_module' => 'production_planning', 'source_type' => 'order', 'source_id' => $this->order2['id'], 'needed_by' => '2026-11-23'])
        ->and(DB::table('pro_requisition_lines')->where('requisition_id', $requisition['id'])->pluck('quantity_milli', 'item_id')->all())->toBe([$this->fabric['id'] => 5000]);
    $mrp = ($this->get)($this->viewer, 'mrp')->json('data');
    expect($mrp['orders'][1]['requisition']['id'])->toBe($requisition['id'])->and($mrp['items'])->toBe([])
        ->and(AuditLog::query()->where('action', 'production_planning.requisition_raised')->count())->toBe(1);

    // Purchasing off: only the store counts, no requisition.
    toggles()->disable($this->w->g1, 'procurement', 'Test', confirm: true);
    $mrp = ($this->get)($this->viewer, 'mrp')->assertOk()->json('data');
    expect($mrp['procurement'])->toBeFalse()->and($mrp['items'][0]['short_milli'])->toBe(15000)->and($mrp['orders'][1]['requisition'])->toBeNull();
    ($this->post)($this->planner, "orders/{$this->order2['id']}/requisition")->assertStatus(409)->assertJsonPath('code', 'procurement_off');
    expect(($this->get)($this->viewer, 'lookups')->json('data.procurement'))->toBeFalse();
});

it('compares a plan\'s daily target with what its line made', function () {
    $a = ($this->plan)($this->order1, $this->line1, 1000)->json('data');
    $this->asToken($this->owner)->postJson(($this->fac)("orders/{$this->order1['id']}/cuttings"), ['lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 1000]]])->assertCreated();
    foreach ([[9, 180], [10, 120]] as [$hour, $good]) {
        $this->asToken($this->owner)->postJson(($this->fac)('outputs'), ['line_id' => $this->line1['id'], 'order_id' => $this->order1['id'], 'hour' => $hour,
            'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'good' => $good]]])->assertCreated();
    }
    $result = ($this->get)($this->viewer, "plans/{$a['id']}/vs-actual")->assertOk()->json('data');
    expect($result['days'])->toBe([
        ['day' => '2026-11-23', 'target' => 460, 'actual' => 300, 'target_total' => 460, 'actual_total' => 300],
        ['day' => '2026-11-24', 'target' => 460, 'actual' => 0, 'target_total' => 920, 'actual_total' => 300],
        ['day' => '2026-11-25', 'target' => 80, 'actual' => 0, 'target_total' => 1000, 'actual_total' => 300],
    ])->and($result['plan']['number'])->toBe('PP-2026-00001');
});

it('keeps curves from presets, takes a weekly day off set at a branch, and checks the curve and steps given', function () {
    expect($this->curves->keys()->all())->toBe(['new_style', 'repeat_style', 'full_speed']);
    expect(($this->post)($this->head, 'presets/garments/apply')->json('data'))->toBe(['curves' => 0])
        ->and(($this->post)($this->head, 'presets/furniture/apply')->json('data'))->toBe(['curves' => 1]);
    ($this->post)($this->head, 'presets/../x/apply')->assertNotFound();
    ($this->post)($this->head, 'curves', ['code' => 'new_style', 'name' => ['en' => 'Again'], 'steps' => [100]])->assertUnprocessable()->assertJsonValidationErrors('code');
    ($this->post)($this->head, 'curves', ['code' => 'fast', 'name' => ['en' => 'Fast'], 'steps' => [101]])->assertUnprocessable()->assertJsonValidationErrors('steps.0');
    $off = ($this->patch)($this->head, "curves/{$this->curves['repeat_style']['id']}", ['base_version' => 1, 'is_active' => false])->assertOk()->json('data');
    expect($off['is_active'])->toBeFalse();
    ($this->plan)($this->order1, $this->line1, 10, ['curve_id' => $off['id']])->assertUnprocessable()->assertJsonPath('code', 'inactive');
    // A plan keeps its steps when the curve changes later.
    $a = ($this->plan)($this->order1, $this->line1, 10, ['curve_id' => $this->curves['new_style']['id']])->json('data');
    ($this->patch)($this->head, "curves/{$this->curves['new_style']['id']}", ['base_version' => 1, 'steps' => [10, 100]])->assertOk();
    expect(($this->get)($this->viewer, "plans/{$a['id']}")->json('data.curve_steps'))->toBe([50, 65, 80, 90, 100]);

    // The branch's factory rests on Saturday, not Friday.
    trustedOrgRule($this->w->b1, 'production_planning.week_off_days', [6]);
    $line = $this->asToken($this->owner)->postJson(($this->fac)('lines', $this->w->b1), ['code' => 'B-01', 'name' => 'Branch line', 'machines' => 20])->assertCreated()->json('data');
    ($this->post)($this->head, 'capacities', ['line_id' => $line['id'], 'effective_from' => '2026-11-01', 'operators' => 20, 'minutes_per_day' => 480, 'efficiency_bp' => 6000])->assertCreated();
    $b = ($this->plan)($this->order2, ['id' => $line['id']], 500, ['earliest_on' => '2026-11-26'])->assertCreated()->json('data');
    expect(($this->days)($b))->toBe(['2026-11-26' => 460, '2026-11-27' => 40])->and($b['unit_id'])->toBe($this->w->b1->id)
        ->and(ruleFor('production_planning.week_off_days', $this->w->c1))->toBe([5])
        ->and(($this->get)($this->viewer, 'lookups', $this->w->b1)->json('data.rules.week_off_days'))->toBe([6]);
});

it('keeps planning to its permissions, the module being on, and the company and partner it belongs to', function () {
    $a = ($this->plan)($this->order1, $this->line1, 100)->json('data');
    $branchLine = $this->asToken($this->owner)->postJson(($this->fac)('lines', $this->w->b1), ['code' => 'B-01', 'name' => 'Branch line', 'machines' => 5])->assertCreated()->json('data');
    $branch = ($this->plan)($this->order2, ['id' => $branchLine['id']], 50)->assertCreated()->json('data');

    // No planning permission: refused; a viewer cannot plan.
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['crm.view'], 'Not planning')), $this->w->c1);
    ($this->get)($hr, 'board')->assertForbidden();
    ($this->plan)($this->order1, $this->line1, 1, [], $this->viewer)->assertForbidden();
    ($this->step)($this->viewer, $a, 'firm')->assertForbidden();

    // A branch reader sees the branch's plan and line, not the head office's.
    $reader = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['production_planning.view'], 'Branch viewer')), $this->w->b1);
    expect(collect(($this->get)($reader, 'plans', $this->w->b1)->assertOk()->json('data'))->pluck('id')->all())->toBe([$branch['id']])
        ->and(collect(($this->get)($reader, 'board', $this->w->b1)->json('data.lines'))->pluck('code')->all())->toBe(['B-01']);
    ($this->get)($reader, "plans/{$a['id']}", $this->w->b1)->assertNotFound();

    // Another company of the same partner, and another partner's client: not found; their lines and orders neither.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['production_planning.view', 'production_planning.plan', 'production_planning.manage'], 'Elsewhere')), $this->w->c2);
    ($this->get)($c2, "plans/{$a['id']}")->assertNotFound();
    ($this->get)($c2, "plans/{$a['id']}", $this->w->c2)->assertNotFound();
    ($this->plan)($this->order1, $this->line1, 1, [], $c2)->assertNotFound();
    ($this->post)($c2, 'plans', ['order_id' => $this->order1['id'], 'line_id' => $this->line1['id'], 'quantity' => 1], $this->w->c2)->assertNotFound()->assertJsonPath('code', 'line_not_found');
    ($this->post)($c2, 'capacities', ['line_id' => $this->line1['id'], 'effective_from' => '2026-11-01', 'operators' => 1, 'minutes_per_day' => 480, 'efficiency_bp' => 6000], $this->w->c2)->assertNotFound();
    ($this->post)($c2, "orders/{$this->order2['id']}/requisition", [], $this->w->c2)->assertNotFound();
    expect(($this->get)($c2, 'board', $this->w->c2)->json('data.lines'))->toBe([])
        ->and(($this->get)($c2, 'mrp', $this->w->c2)->json('data.orders'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['production_planning.view'], 'Other partner')), $this->w->c4);
    ($this->get)($c4, 'plans')->assertNotFound();
    expect(($this->get)($c4, 'plans', $this->w->c4)->assertOk()->json('data'))->toBe([])
        ->and(($this->get)($c4, 'setup', $this->w->c4)->json('data.curves'))->toBe([]);

    // Module off at the group: refused; data kept.
    toggles()->disable($this->w->g1, 'production_planning', 'Test', confirm: true);
    ($this->get)($this->planner, 'plans')->assertForbidden();
    ($this->plan)($this->order1, $this->line1, 1)->assertForbidden();
    toggles()->enable($this->w->g1, 'production_planning', 'Test');
    expect(($this->get)($this->planner, 'plans')->assertOk()->json('data'))->toHaveCount(2);
});
