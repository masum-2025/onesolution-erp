<?php

use Carbon\CarbonImmutable;

/*
 * A "make and pack" factory (plastic, food, any product without a cutting stage) writes what its work
 * centres made against the order itself; a product cut before it is made still needs its lays first.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 06:00:00', 'UTC'));
    $this->w = tenancyWorld();
    $this->w->c1->forceFill(['sector_key' => 'factory'])->save();
    foreach (['inventory', 'accounting', 'crm', 'factory_erp'] as $module) {
        toggles()->enable($this->w->g1, $module, 'Test setup');
    }
    $this->token = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->as = fn () => $this->asToken($this->token);
    $this->fac = fn (string $path) => "/api/organizations/{$this->w->c1->id}/factory/{$path}";

    $customer = ($this->as)()->postJson(($this->fac)('buyers'), ['name' => 'Rangdhanu Paints Ltd'])->assertCreated()->json('data');
    $this->order = function (array $stages) use ($customer) {
        $template = ($this->as)()->postJson(($this->fac)('stage-templates'), ['code' => 'T'.mt_rand(100, 999), 'name' => ['en' => 'Stages'], 'stages' => $stages])->assertCreated()->json('data');
        $style = ($this->as)()->postJson(($this->fac)('styles'), ['buyer_id' => $customer['id'], 'code' => 'PB-'.mt_rand(100, 999), 'name' => 'Paint bucket 20 L',
            'stage_template_id' => $template['id']])->assertCreated()->json('data');
        $order = ($this->as)()->postJson(($this->fac)('orders'), ['style_id' => $style['id'], 'ship_on' => '2026-12-15', 'unit_price_minor' => 9500, 'lines' => [['quantity' => 300]]])
            ->assertCreated()->json('data');
        $order = ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/confirm"), ['base_version' => $order['version']])->assertOk()->json('data');

        return ($this->as)()->postJson(($this->fac)("orders/{$order['id']}/start"), ['base_version' => $order['version']])->assertOk()->json('data');
    };
    $this->line = ($this->as)()->postJson(($this->fac)('lines'), ['code' => 'IM-01', 'name' => 'Injection machine 1'])->assertCreated()->json('data');
    $this->made = fn (array $order, int $good) => ($this->as)()->postJson(($this->fac)('outputs'), ['line_id' => $this->line['id'], 'order_id' => $order['id'], 'hour' => 9,
        'lines' => [['good' => $good]]]);
});

it('writes what a make-and-pack product made up to the order, without lays', function () {
    $order = ($this->order)([
        ['code' => 'make', 'name' => ['en' => 'Moulding'], 'counts_as' => 'sew', 'is_qc_point' => true],
        ['code' => 'pack', 'name' => ['en' => 'Packing'], 'counts_as' => 'receive'],
    ]);

    ($this->made)($order, 250)->assertCreated();
    ($this->made)($order, 50)->assertCreated();
    ($this->made)($order, 1)->assertUnprocessable();
});

it('still asks a product with a cutting stage for its lays first', function () {
    $order = ($this->order)([
        ['code' => 'cut', 'name' => ['en' => 'Cutting'], 'counts_as' => 'cut'],
        ['code' => 'make', 'name' => ['en' => 'Assembly'], 'counts_as' => 'sew'],
    ]);

    ($this->made)($order, 1)->assertUnprocessable();
});
