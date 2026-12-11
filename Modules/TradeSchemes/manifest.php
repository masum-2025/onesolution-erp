<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Trade schemes: schemes on dealer orders (slab discount, free goods,
| cash-back, combo) for every dealer, a tier, a territory or one dealer,
| approved by someone other than the maker, applied when Dealer sales prices
| an order (through its SchemeSource contract); trade budgets per territory
| and category (brand) with what the schemes cost accrued on each delivery
| (DL-4a-1); targets with achievement, dealer commission on invoice or
| collection, and claims (cash-back, commission) settled as credit notes (DL-4a-2).
*/

return [
    'key' => 'trade_schemes',
    'name' => 'trade_schemes::module.name',
    'description' => 'trade_schemes::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Dealers from Dealer network (DealerDirectory), prices and deliveries from Dealer sales (Pricing, SalesFacts), items and categories from Inventory (Stock).
    'requires' => ['dealer_sales'],
    'sectors' => ['distribution', 'vehicle_dealer', 'factory', 'garments', 'retail', 'pharmacy', 'general'],
    'plans' => ['*'],
    // budget = make and change trade budgets; approve = approve, send back and end schemes, targets, plans, runs and claims (never one's own);
    // settle = work out commission runs, claim an ended scheme's cash-back and settle approved claims as credit notes (never ones you approved).
    'permissions' => ['trade_schemes.view', 'trade_schemes.edit', 'trade_schemes.approve', 'trade_schemes.budget', 'trade_schemes.settle'],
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
        [
            'key' => 'trade_schemes.commission_on_invoice',
            'type' => 'enum',
            'schema' => ['enum' => ['active', 'inactive']],
            'default' => 'active',
            'label' => 'trade_schemes::rules.commission_on_invoice.label',
            'description' => 'trade_schemes::rules.commission_on_invoice.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'commission',
            'sort_order' => 50,
        ],
        [
            'key' => 'trade_schemes.commission_on_collection',
            'type' => 'enum',
            'schema' => ['enum' => ['active', 'inactive']],
            'default' => 'inactive',
            'label' => 'trade_schemes::rules.commission_on_collection.label',
            'description' => 'trade_schemes::rules.commission_on_collection.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'commission',
            'sort_order' => 60,
        ],
        [
            'key' => 'trade_schemes.target_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'TGT',
            'label' => 'trade_schemes::rules.target_prefix.label',
            'description' => 'trade_schemes::rules.target_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 70,
        ],
        [
            'key' => 'trade_schemes.commission_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'COM',
            'label' => 'trade_schemes::rules.commission_prefix.label',
            'description' => 'trade_schemes::rules.commission_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 80,
        ],
        [
            'key' => 'trade_schemes.claim_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'CLM',
            'label' => 'trade_schemes::rules.claim_prefix.label',
            'description' => 'trade_schemes::rules.claim_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 90,
        ],
        // DL-5a-1: flash offers (time-boxed, capped, claimed by dealers).
        [
            'key' => 'trade_schemes.flash_offers',
            'type' => 'boolean',
            'default' => true,
            'label' => 'trade_schemes::rules.flash_offers.label',
            'description' => 'trade_schemes::rules.flash_offers.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'flash',
            'sort_order' => 100,
        ],
        [
            'key' => 'trade_schemes.flash_max_hours',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 720],
            'default' => 72,
            'label' => 'trade_schemes::rules.flash_max_hours.label',
            'description' => 'trade_schemes::rules.flash_max_hours.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'flash',
            'sort_order' => 110,
        ],
        [
            'key' => 'trade_schemes.flash_claim_hold_hours',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 168],
            'default' => 24,
            'label' => 'trade_schemes::rules.flash_claim_hold_hours.label',
            'description' => 'trade_schemes::rules.flash_claim_hold_hours.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'flash',
            'sort_order' => 120,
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
                ['key' => 'targets', 'label' => 'trade_schemes::module.menu_targets', 'route' => '/trade-schemes/targets', 'permission' => 'trade_schemes.view'],
                ['key' => 'commission', 'label' => 'trade_schemes::module.menu_commission', 'route' => '/trade-schemes/commission', 'permission' => 'trade_schemes.view'],
                ['key' => 'claims', 'label' => 'trade_schemes::module.menu_claims', 'route' => '/trade-schemes/claims', 'permission' => 'trade_schemes.view'],
                ['key' => 'flash', 'label' => 'trade_schemes::module.menu_flash', 'route' => '/trade-schemes/flash', 'permission' => 'trade_schemes.view'],
            ],
        ],
    ],
    // DL-4b-2: a dealer opens its own targets and claims from its record in the client's portal.
    'portal_pages' => [
        ['subject' => 'dealer_network.dealer', 'label' => 'trade_schemes::module.portal_page', 'route' => '/portal/trade-schemes/{record}'],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['trade_schemes.scheme.activated', 'trade_schemes.scheme.ended', 'trade_schemes.claim.approved', 'trade_schemes.flash_offer.published', 'trade_schemes.flash_offer.claimed'],
    // DL-5a-1: a flash offer going live is told to the dealers' portal members and the staff who look after them.
    'notifications' => [
        'trade_schemes.flash_offer' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'offer', 'ends', 'link'],
            'audience' => 'client',
            'path' => '/trade-schemes/flash',
        ],
    ],
    // DL-4a-2: settled claims (cash-back, commission) reduce sales on the dealer's credit note (a contra-income account).
    'ledger_accounts' => [
        'trade_schemes.claims' => ['label' => 'trade_schemes::trade_schemes.posting_keys.claims', 'type' => 'income'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
