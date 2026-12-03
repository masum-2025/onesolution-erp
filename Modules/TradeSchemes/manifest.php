<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Trade schemes: schemes on dealer orders (slab discount, free goods,
| cash-back, combo) for every dealer, a tier, a territory or one dealer,
| approved by someone other than the maker, applied when Dealer sales prices
| an order (through its SchemeSource contract); trade budgets per territory
| and category (brand) with what the schemes cost accrued on each delivery
| (DL-4a-1). Targets, achievement, commission and claims come in DL-4a-2.
*/

return [
    'key' => 'trade_schemes',
    'name' => 'trade_schemes::module.name',
    'description' => 'trade_schemes::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Dealers from Dealer network (DealerDirectory), prices and deliveries from Dealer sales (Pricing, SalesFacts), items and categories from Inventory (Stock).
    'requires' => ['dealer_sales'],
    'sectors' => ['distribution', 'vehicle_dealer', 'factory', 'retail', 'pharmacy', 'general'],
    'plans' => ['*'],
    // budget = make and change trade budgets; approve = approve, send back and end schemes (never one's own).
    'permissions' => ['trade_schemes.view', 'trade_schemes.edit', 'trade_schemes.approve', 'trade_schemes.budget'],
    'rules' => [
        [
            'key' => 'trade_schemes.max_discount_pct',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 100],
            'default' => 20,
            'label' => 'trade_schemes::rules.max_discount_pct.label',
            'description' => 'trade_schemes::rules.max_discount_pct.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'schemes',
            'sort_order' => 10,
        ],
        [
            'key' => 'trade_schemes.stack_schemes',
            'type' => 'boolean',
            'default' => false,
            'label' => 'trade_schemes::rules.stack_schemes.label',
            'description' => 'trade_schemes::rules.stack_schemes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'schemes',
            'sort_order' => 20,
        ],
        [
            'key' => 'trade_schemes.budget_check',
            'type' => 'enum',
            // block: a scheme whose budget is used up gives nothing more; warn: it still gives, marked over budget; off: budgets are only watched.
            'schema' => ['enum' => ['block', 'warn', 'off']],
            'default' => 'warn',
            'label' => 'trade_schemes::rules.budget_check.label',
            'description' => 'trade_schemes::rules.budget_check.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'budgets',
            'sort_order' => 30,
        ],
        [
            'key' => 'trade_schemes.scheme_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'SCH',
            'label' => 'trade_schemes::rules.scheme_prefix.label',
            'description' => 'trade_schemes::rules.scheme_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 40,
        ],
    ],
    'menu' => [
        [
            'key' => 'trade_schemes',
            'label' => 'trade_schemes::module.menu',
            'route' => '/trade-schemes',
            'icon' => 'gift',
            'order' => 59,
            'section' => 'business',
            'children' => [
                ['key' => 'schemes', 'label' => 'trade_schemes::module.menu_schemes', 'route' => '/trade-schemes/schemes', 'permission' => 'trade_schemes.view'],
                ['key' => 'budgets', 'label' => 'trade_schemes::module.menu_budgets', 'route' => '/trade-schemes/budgets', 'permission' => 'trade_schemes.view'],
            ],
        ],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['trade_schemes.scheme.activated', 'trade_schemes.scheme.ended'],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
