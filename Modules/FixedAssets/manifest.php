<?php

use Modules\FixedAssets\Offline\HandoverSync;

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules (Rules::get('fixed_assets.*')).
*/

$rule = fn (string $key, string $type, mixed $default, string $category, int $order, array $extra = []) => [
    'key' => "fixed_assets.{$key}",
    'type' => $type,
    'default' => $default,
    'label' => "fixed_assets::rules.{$key}.label",
    'description' => "fixed_assets::rules.{$key}.description",
    'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
    'category' => $category,
    'sort_order' => $order,
    ...$extra,
];

return [
    'key' => 'fixed_assets',
    'name' => 'fixed_assets::module.name',
    'description' => 'fixed_assets::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Works on its own in every sector. With Accounting on (and the books set up) a purchase,
    // each month's depreciation and a disposal are posted through its Ledger; with HRM on,
    // employees can hold assets; with Education on, students can (and see them in the portal).
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['*'],
    // view: register, history, reports; manage: categories, assets, moves, maintenance;
    // assign: hand over and take back; depreciate: post a month; dispose: ask to sell or
    // write off; approve: decide someone else's disposal (maker-checker).
    'permissions' => ['fixed_assets.view', 'fixed_assets.manage', 'fixed_assets.assign', 'fixed_assets.depreciate', 'fixed_assets.dispose', 'fixed_assets.approve'],
    'rules' => [
        // PLACEHOLDERS for Bangladesh until the business (or its auditor) confirms them; set per country at platform level.
        $rule('depreciation_method', 'enum', 'straight_line', 'depreciation', 10, ['schema' => ['enum' => ['straight_line', 'reducing_balance']]]),
        // Minor units of the company's currency (500000 = 5,000.00): cheaper things are expenses, not assets.
        $rule('capitalisation_threshold', 'integer', 500000, 'depreciation', 20, ['schema' => ['minimum' => 0, 'maximum' => 100000000000]]),
        // acquired: the month it was bought loses value in full; next: from the month after.
        $rule('start_month', 'enum', 'acquired', 'depreciation', 30, ['schema' => ['enum' => ['acquired', 'next']]]),
        // On the 1st of each month, post last month's depreciation by itself.
        $rule('auto_depreciate', 'boolean', false, 'depreciation', 40),
        $rule('default_categories', 'json', [
            ['code' => 'FURN', 'name' => ['en' => 'Furniture', 'bn' => 'আসবাবপত্র'], 'method' => 'straight_line', 'life_months' => 120, 'rate_bp' => 1000, 'cost_key' => 'fixed_assets.furniture'],
            ['code' => 'COMP', 'name' => ['en' => 'Computers and devices', 'bn' => 'কম্পিউটার ও ডিভাইস'], 'method' => 'straight_line', 'life_months' => 36, 'rate_bp' => 3000, 'cost_key' => 'fixed_assets.equipment'],
            ['code' => 'MACH', 'name' => ['en' => 'Machinery and equipment', 'bn' => 'যন্ত্রপাতি'], 'method' => 'straight_line', 'life_months' => 84, 'rate_bp' => 1500, 'cost_key' => 'fixed_assets.equipment'],
            ['code' => 'VEH', 'name' => ['en' => 'Vehicles', 'bn' => 'যানবাহন'], 'method' => 'straight_line', 'life_months' => 60, 'rate_bp' => 2000, 'cost_key' => 'fixed_assets.vehicles'],
            ['code' => 'BLDG', 'name' => ['en' => 'Buildings', 'bn' => 'ভবন'], 'method' => 'straight_line', 'life_months' => 240, 'rate_bp' => 500, 'cost_key' => 'fixed_assets.buildings'],
        ], 'depreciation', 50, ['schema' => [
            'type' => 'array', 'maxItems' => 30,
            'items' => [
                'type' => 'object', 'required' => ['code', 'name', 'method', 'cost_key'], 'additionalProperties' => false,
                'properties' => [
                    'code' => ['type' => 'string', 'maxLength' => 20],
                    'name' => ['type' => 'object'],
                    'method' => ['enum' => ['straight_line', 'reducing_balance']],
                    'life_months' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1200],
                    'rate_bp' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                    'cost_key' => ['enum' => ['fixed_assets.furniture', 'fixed_assets.equipment', 'fixed_assets.vehicles', 'fixed_assets.buildings']],
                ],
            ],
        ]]),
        $rule('tag_prefix', 'string', 'FA-', 'register', 60, ['schema' => ['minLength' => 0, 'maxLength' => 10]]),
        // Sensitive: someone else approves a sale or write-off (maker-checker).
        $rule('disposal_needs_approval', 'boolean', true, 'register', 70),
        // A student sees in the portal what is lent to them (a laptop, a musical instrument).
        $rule('portal_shows_lent', 'boolean', true, 'register', 80),
        $rule('document_max_kb', 'integer', 2048, 'register', 90, ['schema' => ['minimum' => 100, 'maximum' => 10240]]),
    ],
    'menu' => [
        [
            'key' => 'fixed_assets',
            'label' => 'fixed_assets::module.menu',
            'route' => '/fixed-assets',
            'icon' => 'package',
            'order' => 37,
            'section' => 'business',
            // In Education's office group where the sector fits; elsewhere its own entry.
            'group' => 'education.front_desk',
            'dashboard' => false,
            'children' => [
                ['key' => 'register', 'label' => 'fixed_assets::module.menu_register', 'route' => '/fixed-assets', 'permission' => 'fixed_assets.view'],
                ['key' => 'handovers', 'label' => 'fixed_assets::module.menu_handovers', 'route' => '/fixed-assets/handovers', 'permission' => 'fixed_assets.view'],
                ['key' => 'depreciation', 'label' => 'fixed_assets::module.menu_depreciation', 'route' => '/fixed-assets/depreciation', 'permission' => 'fixed_assets.view'],
                ['key' => 'disposals', 'label' => 'fixed_assets::module.menu_disposals', 'route' => '/fixed-assets/disposals', 'permission' => 'fixed_assets.view'],
                ['key' => 'reports', 'label' => 'fixed_assets::module.menu_reports', 'route' => '/fixed-assets/reports', 'permission' => 'fixed_assets.view'],
            ],
        ],
    ],
    'quick_actions' => [
        ['key' => 'asset', 'label' => 'fixed_assets::module.new_asset', 'route' => '/fixed-assets?new=1', 'permission' => 'fixed_assets.manage', 'icon' => 'package'],
    ],
    // Payloads carry ids only.
    // Its reports on the one reports page (EDU-16).
    'reports' => [
        ['key' => 'assets', 'label' => 'fixed_assets::module.menu_reports', 'route' => '/fixed-assets/reports', 'permission' => 'fixed_assets.view'],
        ['key' => 'depreciation', 'label' => 'fixed_assets::module.menu_depreciation', 'route' => '/fixed-assets/depreciation', 'permission' => 'fixed_assets.view'],
    ],
    'events' => ['fixed_assets.acquired', 'fixed_assets.assigned', 'fixed_assets.returned', 'fixed_assets.moved', 'fixed_assets.depreciation_posted', 'fixed_assets.disposed'],
    // A student (and a guardian, for the child) sees what is lent to them.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'fixed_assets::module.portal_page', 'route' => '/portal/fixed-assets/{record}'],
    ],
    // Hand over and take back on a phone without a network: the tag and the person's id only.
    'sync_records' => [HandoverSync::class],
    // Where assets go in the books (Accounting maps each key to an account).
    'ledger_accounts' => [
        'fixed_assets.furniture' => ['label' => 'fixed_assets::assets.posting_keys.furniture', 'type' => 'asset'],
        'fixed_assets.equipment' => ['label' => 'fixed_assets::assets.posting_keys.equipment', 'type' => 'asset'],
        'fixed_assets.vehicles' => ['label' => 'fixed_assets::assets.posting_keys.vehicles', 'type' => 'asset'],
        'fixed_assets.buildings' => ['label' => 'fixed_assets::assets.posting_keys.buildings', 'type' => 'asset'],
        'fixed_assets.accumulated' => ['label' => 'fixed_assets::assets.posting_keys.accumulated', 'type' => 'asset'],
        'fixed_assets.depreciation' => ['label' => 'fixed_assets::assets.posting_keys.depreciation', 'type' => 'expense'],
        'fixed_assets.gain' => ['label' => 'fixed_assets::assets.posting_keys.gain', 'type' => 'income'],
        'fixed_assets.loss' => ['label' => 'fixed_assets::assets.posting_keys.loss', 'type' => 'expense'],
        'fixed_assets.payable' => ['label' => 'fixed_assets::assets.posting_keys.payable', 'type' => 'liability'],
        'fixed_assets.cash' => ['label' => 'fixed_assets::assets.posting_keys.cash', 'type' => 'asset'],
        'fixed_assets.bank' => ['label' => 'fixed_assets::assets.posting_keys.bank', 'type' => 'asset'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => [
        ['key' => 'categories', 'label' => 'fixed_assets::module.menu_categories', 'route' => '/fixed-assets/categories', 'permission' => 'fixed_assets.manage'],
    ]],
];
