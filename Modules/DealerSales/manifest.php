<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Dealer sales: dealer price lists by tier, territory or dealer (list →
| dealer → net price and the dealer's margin), credit limits, credit days
| and holds changed with approval by someone else, and security deposits
| (DL-1); primary orders with the credit check, deliveries out of Inventory
| with a draft invoice in Accounting, returns and damage claims with a
| draft credit note, and the suggested order (DL-2). Collections and the
| dealer ledger come in DL-3.
*/

return [
    'key' => 'dealer_sales',
    'name' => 'dealer_sales::module.name',
    'description' => 'dealer_sales::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Dealers from Dealer network (DealerDirectory), items and stock from Inventory (Stock), dues, invoices and credit notes from Accounting (Customers, Ledger).
    'requires' => ['dealer_network', 'inventory', 'accounting'],
    'sectors' => ['distribution', 'vehicle_dealer', 'factory', 'retail', 'pharmacy', 'general'],
    'plans' => ['*'],
    // Which dealers a person sees follows Dealer network (their territories, or all with dealer_network.view_all).
    'permissions' => ['dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deposits', 'dealer_sales.deliver'],
    'rules' => [
        [
            'key' => 'dealer_sales.credit_check',
            'type' => 'enum',
            // block: an order over the credit left is refused; warn: it goes ahead with a warning; off: no limit check (a hold still stops orders).
            'schema' => ['enum' => ['block', 'warn', 'off']],
            'default' => 'warn',
            'label' => 'dealer_sales::rules.credit_check.label',
            'description' => 'dealer_sales::rules.credit_check.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'credit',
            'sort_order' => 10,
        ],
        [
            'key' => 'dealer_sales.default_credit_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 365],
            'default' => 30,
            'label' => 'dealer_sales::rules.default_credit_days.label',
            'description' => 'dealer_sales::rules.default_credit_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'credit',
            'sort_order' => 20,
        ],
        [
            'key' => 'dealer_sales.price_list_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'PL',
            'label' => 'dealer_sales::rules.price_list_prefix.label',
            'description' => 'dealer_sales::rules.price_list_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 30,
        ],
        [
            'key' => 'dealer_sales.approval_over_limit_pct',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 100],
            'default' => 0,
            'label' => 'dealer_sales::rules.approval_over_limit_pct.label',
            'description' => 'dealer_sales::rules.approval_over_limit_pct.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'credit',
            'sort_order' => 25,
        ],
        [
            'key' => 'dealer_sales.allow_partial_delivery',
            'type' => 'boolean',
            'default' => true,
            'label' => 'dealer_sales::rules.allow_partial_delivery.label',
            'description' => 'dealer_sales::rules.allow_partial_delivery.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'orders',
            'sort_order' => 40,
        ],
        [
            'key' => 'dealer_sales.return_window_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 365],
            'default' => 30,
            'label' => 'dealer_sales::rules.return_window_days.label',
            'description' => 'dealer_sales::rules.return_window_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'orders',
            'sort_order' => 50,
        ],
        [
            'key' => 'dealer_sales.stock_norm_days',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 180],
            'default' => 15,
            'label' => 'dealer_sales::rules.stock_norm_days.label',
            'description' => 'dealer_sales::rules.stock_norm_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'orders',
            'sort_order' => 60,
        ],
        [
            'key' => 'dealer_sales.suggest_lookback_days',
            'type' => 'integer',
            'schema' => ['minimum' => 7, 'maximum' => 365],
            'default' => 90,
            'label' => 'dealer_sales::rules.suggest_lookback_days.label',
            'description' => 'dealer_sales::rules.suggest_lookback_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'orders',
            'sort_order' => 70,
        ],
        [
            'key' => 'dealer_sales.order_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'ORD',
            'label' => 'dealer_sales::rules.order_prefix.label',
            'description' => 'dealer_sales::rules.order_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 31,
        ],
        [
            'key' => 'dealer_sales.delivery_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'DLV',
            'label' => 'dealer_sales::rules.delivery_prefix.label',
            'description' => 'dealer_sales::rules.delivery_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 32,
        ],
        [
            'key' => 'dealer_sales.return_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'RTN',
            'label' => 'dealer_sales::rules.return_prefix.label',
            'description' => 'dealer_sales::rules.return_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 33,
        ],
    ],
    'menu' => [
        [
            'key' => 'dealer_sales',
            'label' => 'dealer_sales::module.menu',
            'route' => '/dealer-sales',
            'icon' => 'tag',
            'order' => 58,
            'section' => 'business',
            'children' => [
                ['key' => 'price_lists', 'label' => 'dealer_sales::module.menu_price_lists', 'route' => '/dealer-sales/price-lists', 'permission' => 'dealer_sales.view'],
                ['key' => 'orders', 'label' => 'dealer_sales::module.menu_orders', 'route' => '/dealer-sales/orders', 'permission' => 'dealer_sales.view'],
                ['key' => 'returns', 'label' => 'dealer_sales::module.menu_returns', 'route' => '/dealer-sales/returns', 'permission' => 'dealer_sales.view'],
                ['key' => 'credit', 'label' => 'dealer_sales::module.menu_credit', 'route' => '/dealer-sales/credit', 'permission' => 'dealer_sales.view'],
            ],
        ],
    ],
    // A dealer opens its prices, credit, deposit and orders from its record in the portal.
    'portal_pages' => [
        ['subject' => 'dealer_network.dealer', 'label' => 'dealer_sales::module.portal_page', 'route' => '/portal/dealer-sales/{record}'],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['dealer_sales.price_list.activated', 'dealer_sales.credit.changed', 'dealer_sales.order.confirmed', 'dealer_sales.order.delivered', 'dealer_sales.invoice.posted'],
    // Goods sold to dealers (delivery invoices) and taken back (returns and damage claims: credit notes).
    'ledger_accounts' => [
        'dealer_sales.sales' => ['label' => 'dealer_sales::dealer_sales.posting_keys.sales', 'type' => 'income'],
        'dealer_sales.returns' => ['label' => 'dealer_sales::dealer_sales.posting_keys.returns', 'type' => 'income'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
