<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules (Rules::get('online_orders.*')).
*/

use Modules\OnlineOrders\Dashboard\ReturnsAttention;
use Modules\OnlineOrders\Payments\OrderCollectable;

$rule = fn (string $key, string $type, mixed $default, array $levels, int $order, string $category, array $extra = []) => [
    'key' => "online_orders.{$key}",
    'type' => $type,
    'default' => $default,
    'label' => "online_orders::rules.{$key}.label",
    'description' => "online_orders::rules.{$key}.description",
    'overridable_levels' => $levels,
    'category' => $category,
    'sort_order' => $order,
    ...$extra,
];
$company = ['platform', 'partner', 'plan', 'group', 'company'];
$branch = [...$company, 'branch'];

return [
    'key' => 'online_orders',
    'name' => 'online_orders::module.name',
    'description' => 'online_orders::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Items, prices and stock are Inventory's; CRM (customers) and Accounting (books) are used when on.
    'requires' => ['inventory'],
    'sectors' => ['retail', 'distribution', 'vehicle_dealer', 'pharmacy', 'factory', 'garments', 'general'],
    'plans' => ['*'],
    'permissions' => [
        // See the orders of a branch and below.
        'online_orders.view',
        // Take orders, change drafts, confirm, pack, ship, mark delivered, take payments, cancel before shipping.
        'online_orders.manage',
        // Cancel an order already shipped (it came back), take a delivered order back, give a discount above the limit.
        'online_orders.supervise',
        // SC-5b: add and change the company's courier accounts (their API keys).
        'online_orders.couriers',
        // SC-6: see what each courier owes (cash collected at the door) and record its payouts.
        'online_orders.courier_payouts',
        // SC-7: see the parcels a courier is bringing back and take them back into the warehouse.
        'online_orders.receive_returns',
    ],
    'rules' => [
        // Order numbers: the prefix, the year and a running number (OO-2026-000001).
        $rule('number_prefix', 'string', 'OO', $company, 10, 'numbering', ['schema' => ['pattern' => '^[A-Za-z0-9]{1,6}$']]),
        $rule('prices_include_tax', 'boolean', true, $company, 20, 'tax', ['country_specific' => true]),
        // Whether customers may pay the courier on delivery; off: orders are paid before they are sent.
        $rule('cod_allowed', 'boolean', true, $branch, 30, 'selling'),
        // Delivery areas and what each costs (minor units of the company's currency): [{code, name: {en, bn}, charge_minor}].
        $rule('delivery_zones', 'json', [], $branch, 40, 'delivery', [
            'country_specific' => true,
            'schema' => [
                'type' => 'array',
                'maxItems' => 30,
                'items' => [
                    'type' => 'object',
                    'required' => ['code', 'name', 'charge_minor'],
                    'properties' => [
                        'code' => ['type' => 'string', 'pattern' => '^[a-z0-9_]{1,20}$'],
                        'name' => ['type' => 'object'],
                        'charge_minor' => ['type' => 'integer', 'minimum' => 0],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]),
        // Of an order's goods, what staff may give off; more needs online_orders.supervise.
        $rule('max_discount_percent', 'decimal', '10', $branch, 50, 'selling', ['schema' => ['pattern' => '^\d{1,3}(\.\d{1,2})?$']]),
        // Days after delivery a customer may send an order back.
        $rule('return_days', 'integer', 7, $branch, 60, 'selling', ['country_specific' => true, 'schema' => ['minimum' => 0, 'maximum' => 365]]),
        // SC-5a: what a customer pays online through a link before the order is sent (needs Online payments
        // and the company's merchant account): nothing, the delivery charge (the rest cash on delivery), or all of it.
        $rule('online_payment', 'enum', 'delivery', $branch, 70, 'payment', ['schema' => ['enum' => ['none', 'delivery', 'full']], 'country_specific' => true]),
        // How long a payment link works (hours).
        $rule('pay_link_hours', 'integer', 48, $company, 80, 'payment', ['schema' => ['minimum' => 1, 'maximum' => 720]]),
        // SC-5b: couriers a company may book parcels with (each also only in the countries it delivers in).
        $rule('couriers', 'multi_enum', ['steadfast'], $company, 90, 'delivery', ['schema' => ['items' => ['enum' => ['steadfast']]], 'country_specific' => true]),
        // When the courier says a parcel was delivered, mark the order delivered (off: staff do it).
        $rule('courier_marks_delivered', 'boolean', true, $branch, 100, 'delivery'),
        // SC-6: the courier's "delivered" records what the customer still owed as paid to the courier (settled by a payout).
        $rule('courier_collects_cod', 'boolean', true, $branch, 110, 'delivery'),
        // SC-7: the courier's "cancelled" on a parcel out for delivery means it is coming back (off: staff cancel it by hand).
        $rule('courier_cancel_means_return', 'boolean', true, $branch, 120, 'delivery'),
        // Days a parcel may be on its way back before it shows as late.
        $rule('return_overdue_days', 'integer', 7, $branch, 130, 'delivery', ['schema' => ['minimum' => 1, 'maximum' => 60]]),
        // A parcel that came back keeps the delivery charge the customer paid ahead (the rest is given back).
        $rule('keep_delivery_on_return', 'boolean', true, $branch, 140, 'delivery', ['country_specific' => true]),
    ],
    'menu' => [
        [
            'key' => 'online_orders',
            'label' => 'online_orders::module.menu',
            'route' => '/online-orders',
            'icon' => 'package',
            'order' => 56,
            'section' => 'business',
            'children' => [
                ['key' => 'orders', 'label' => 'online_orders::module.menu_orders', 'route' => '/online-orders', 'permission' => 'online_orders.view'],
                ['key' => 'new', 'label' => 'online_orders::module.menu_new', 'route' => '/online-orders/new', 'permission' => 'online_orders.manage'],
                ['key' => 'couriers', 'label' => 'online_orders::module.menu_couriers', 'route' => '/online-orders/couriers', 'permission' => 'online_orders.couriers'],
                ['key' => 'courier_payouts', 'label' => 'online_orders::module.menu_courier_payouts', 'route' => '/online-orders/courier-payouts', 'permission' => 'online_orders.courier_payouts'],
                ['key' => 'returns', 'label' => 'online_orders::module.menu_returns', 'route' => '/online-orders/returns', 'permission' => 'online_orders.receive_returns'],
            ],
        ],
    ],
    'quick_actions' => [],
    // SC-7: parcels coming back, in the bell.
    'attention' => [ReturnsAttention::class],
    // Other modules (Facebook selling, CRM) listen to these; payloads carry ids and amounts only.
    'events' => ['online_orders.confirmed', 'online_orders.shipped', 'online_orders.delivered', 'online_orders.cancelled', 'online_orders.paid'],
    // SC-5a: the customer pays through a signed link (Online payments, the company's merchant account).
    'payment_collectables' => [OrderCollectable::class],
    // Accounting maps each to an account; cost uses Inventory's keys.
    'ledger_accounts' => [
        'online_orders.receivable' => ['label' => 'online_orders::orders.posting_keys.receivable', 'type' => 'asset'],
        'online_orders.sales' => ['label' => 'online_orders::orders.posting_keys.sales', 'type' => 'income'],
        'online_orders.delivery_income' => ['label' => 'online_orders::orders.posting_keys.delivery_income', 'type' => 'income'],
        'online_orders.tax_output' => ['label' => 'online_orders::orders.posting_keys.tax_output', 'type' => 'liability'],
        'online_orders.cash' => ['label' => 'online_orders::orders.posting_keys.cash', 'type' => 'asset'],
        'online_orders.mobile' => ['label' => 'online_orders::orders.posting_keys.mobile', 'type' => 'asset'],
        'online_orders.bank' => ['label' => 'online_orders::orders.posting_keys.bank', 'type' => 'asset'],
        'online_orders.online' => ['label' => 'online_orders::orders.posting_keys.online', 'type' => 'asset'],
        'online_orders.courier_clearing' => ['label' => 'online_orders::orders.posting_keys.courier_clearing', 'type' => 'asset'],
        'online_orders.courier_fees' => ['label' => 'online_orders::orders.posting_keys.courier_fees', 'type' => 'expense'],
        'online_orders.courier_difference' => ['label' => 'online_orders::orders.posting_keys.courier_difference', 'type' => 'expense'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    // Widgets (orders waiting, today's deliveries) come with the Facebook screens; the rules are its settings.
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
