<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Product development: a style's tech pack (spec sheet + files, version by
| version), samples sent to the buyer round by round with the buyer's
| decision, a cost sheet per style (materials, minutes, other costs,
| overhead and profit -> price) approved by someone else, and costing
| against what an order really used.
*/

use Modules\ProductDev\Dashboard\ProductDevWidgets;

$code = ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,8}$'];

return [
    'key' => 'product_dev',
    'name' => 'product_dev::module.name',
    'description' => 'product_dev::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Styles, BOM and minutes are FactoryErp's (its StyleCosting service); Procurement's last prices only when on.
    'requires' => ['factory_erp'],
    'sectors' => ['factory', 'garments'],
    'plans' => ['*'],
    'permissions' => ['product_dev.view', 'product_dev.manage', 'product_dev.cost', 'product_dev.approve'],
    // Who writes a cost sheet does not approve it (also checked per sheet in the services).
    'separation_of_duties' => [['product_dev.cost', 'product_dev.approve']],
    'rules' => [
        [
            'key' => 'product_dev.cost_approval',
            'type' => 'boolean',
            'default' => true,
            'label' => 'product_dev::rules.cost_approval.label',
            'description' => 'product_dev::rules.cost_approval.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'approval',
            'sort_order' => 10,
        ],
        [
            'key' => 'product_dev.cost_per_minute',
            'type' => 'json',
            // What one standard minute of work costs, in thousandths of the currency's minor unit
            // (USD 0.065 = 6500). Empty: typed on each cost sheet.
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'currency_code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                    'milli_minor' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000000],
                ],
                'required' => ['currency_code', 'milli_minor'],
                'additionalProperties' => false,
            ],
            'nullable' => true,
            'default' => null,
            'label' => 'product_dev::rules.cost_per_minute.label',
            'description' => 'product_dev::rules.cost_per_minute.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'country_specific' => true,
            'category' => 'costing',
            'sort_order' => 20,
        ],
        [
            'key' => 'product_dev.overhead_bp',
            'type' => 'integer',
            // Basis points of the cost before overhead (500 = 5%).
            'schema' => ['minimum' => 0, 'maximum' => 10000],
            'default' => 0,
            'label' => 'product_dev::rules.overhead_bp.label',
            'description' => 'product_dev::rules.overhead_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'costing',
            'sort_order' => 30,
        ],
        [
            'key' => 'product_dev.profit_bp',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 10000],
            'default' => 1000,
            'label' => 'product_dev::rules.profit_bp.label',
            'description' => 'product_dev::rules.profit_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'costing',
            'sort_order' => 40,
        ],
        [
            'key' => 'product_dev.sample_due_days',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 120],
            'default' => 7,
            'label' => 'product_dev::rules.sample_due_days.label',
            'description' => 'product_dev::rules.sample_due_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'samples',
            'sort_order' => 50,
        ],
        [
            'key' => 'product_dev.file_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 51200],
            'default' => 10240,
            'label' => 'product_dev::rules.file_max_kb.label',
            'description' => 'product_dev::rules.file_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 60,
        ],
        [
            'key' => 'product_dev.file_types',
            'type' => 'json',
            // Kinds of tech pack files accepted (checked by content too); SVG/HTML never.
            'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['pdf', 'jpg', 'png', 'webp', 'xlsx', 'dxf']], 'minItems' => 1, 'uniqueItems' => true],
            'default' => ['pdf', 'jpg', 'png', 'xlsx', 'dxf'],
            'label' => 'product_dev::rules.file_types.label',
            'description' => 'product_dev::rules.file_types.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 70,
        ],
        [
            'key' => 'product_dev.number_prefixes',
            'type' => 'json',
            'schema' => [
                'type' => 'object',
                'properties' => ['sample' => $code, 'cost_sheet' => $code],
                'additionalProperties' => false,
            ],
            'default' => ['sample' => 'SMP', 'cost_sheet' => 'CS'],
            'label' => 'product_dev::rules.number_prefixes.label',
            'description' => 'product_dev::rules.number_prefixes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 80,
        ],
    ],
    'menu' => [
        [
            'key' => 'product_dev',
            'label' => 'product_dev::module.menu',
            'route' => '/product-dev',
            'icon' => 'layers',
            'order' => 55,
            'section' => 'business',
            'children' => [
                ['key' => 'samples', 'label' => 'product_dev::module.menu_samples', 'route' => '/product-dev/samples', 'permission' => 'product_dev.view'],
                ['key' => 'styles', 'label' => 'product_dev::module.menu_styles', 'route' => '/product-dev/styles', 'permission' => 'product_dev.view'],
                ['key' => 'cost_sheets', 'label' => 'product_dev::module.menu_cost_sheets', 'route' => '/product-dev/cost-sheets', 'permission' => 'product_dev.view'],
                ['key' => 'setup', 'label' => 'product_dev::module.menu_setup', 'route' => '/product-dev/setup', 'permission' => 'product_dev.manage'],
            ],
        ],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['product_dev.sample.approved', 'product_dev.sample.rejected', 'product_dev.cost_sheet.approved'],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'samples_due', 'label' => 'product_dev::dashboard.samples_due', 'type' => 'stat', 'provider' => ProductDevWidgets::class, 'permission' => 'product_dev.view'],
    ]],
    // Samples past their due date and cost sheets waiting for this approver, in the bell.
    'attention' => [ProductDevWidgets::class],
    'settings' => ['pages' => []],
];
