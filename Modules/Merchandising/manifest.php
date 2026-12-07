<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Merchandising: a buyer's inquiry -> quotation (revisions until the buyer
| agrees) -> the factory order (FactoryErp) -> amendments -> a TNA plan of
| milestones -> materials booked as a requisition (Procurement, when on).
*/

use Modules\Merchandising\Dashboard\MerchandisingWidgets;

$code = ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,8}$'];

return [
    'key' => 'merchandising',
    'name' => 'merchandising::module.name',
    'description' => 'merchandising::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    'requires' => ['factory_erp', 'crm'],
    'sectors' => ['factory', 'garments'],
    'plans' => ['*'],
    'permissions' => ['merchandising.view', 'merchandising.manage', 'merchandising.approve', 'merchandising.tna'],
    // The merchandiser never approves their own price; nobody approves their own (checked in the services).
    'separation_of_duties' => [['merchandising.manage', 'merchandising.approve']],
    'rules' => [
        [
            'key' => 'merchandising.quote_approval',
            'type' => 'boolean',
            'default' => false,
            'label' => 'merchandising::rules.quote_approval.label',
            'description' => 'merchandising::rules.quote_approval.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'approval',
            'sort_order' => 10,
        ],
        [
            'key' => 'merchandising.amendment_approval',
            'type' => 'boolean',
            'default' => false,
            'label' => 'merchandising::rules.amendment_approval.label',
            'description' => 'merchandising::rules.amendment_approval.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'approval',
            'sort_order' => 20,
        ],
        [
            'key' => 'merchandising.quote_validity_days',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 365],
            'default' => 30,
            'label' => 'merchandising::rules.quote_validity_days.label',
            'description' => 'merchandising::rules.quote_validity_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quotations',
            'sort_order' => 30,
        ],
        [
            'key' => 'merchandising.incoterms',
            'type' => 'json',
            // The delivery terms a quotation may name, e.g. FOB, CIF.
            'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'], 'minItems' => 1, 'maxItems' => 15, 'uniqueItems' => true],
            'default' => ['FOB', 'CIF', 'CFR', 'EXW', 'DDP'],
            'label' => 'merchandising::rules.incoterms.label',
            'description' => 'merchandising::rules.incoterms.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'quotations',
            'sort_order' => 40,
        ],
        [
            'key' => 'merchandising.tna_warning_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 30],
            'default' => 3,
            'label' => 'merchandising::rules.tna_warning_days.label',
            'description' => 'merchandising::rules.tna_warning_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'tna',
            'sort_order' => 50,
        ],
        [
            'key' => 'merchandising.default_tna_template',
            'type' => 'string',
            // The code of the TNA template a new order gets; empty = chosen each time.
            'schema' => ['maxLength' => 30, 'pattern' => '^[A-Za-z0-9\-_]{0,30}$'],
            'nullable' => true,
            'default' => null,
            'label' => 'merchandising::rules.default_tna_template.label',
            'description' => 'merchandising::rules.default_tna_template.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'tna',
            'sort_order' => 60,
        ],
        [
            'key' => 'merchandising.number_prefixes',
            'type' => 'json',
            'schema' => [
                'type' => 'object',
                'properties' => ['inquiry' => $code, 'quotation' => $code],
                'additionalProperties' => false,
            ],
            'default' => ['inquiry' => 'INQ', 'quotation' => 'QT'],
            'label' => 'merchandising::rules.number_prefixes.label',
            'description' => 'merchandising::rules.number_prefixes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 70,
        ],
    ],
    'menu' => [
        [
            'key' => 'merchandising',
            'label' => 'merchandising::module.menu',
            'route' => '/merchandising',
            'icon' => 'briefcase',
            'order' => 54,
            'section' => 'business',
            'children' => [
                ['key' => 'inquiries', 'label' => 'merchandising::module.menu_inquiries', 'route' => '/merchandising/inquiries', 'permission' => 'merchandising.view'],
                ['key' => 'orders', 'label' => 'merchandising::module.menu_orders', 'route' => '/merchandising/orders', 'permission' => 'merchandising.view'],
                ['key' => 'tna', 'label' => 'merchandising::module.menu_tna', 'route' => '/merchandising/tna', 'permission' => 'merchandising.view'],
                ['key' => 'tna_templates', 'label' => 'merchandising::module.menu_tna_templates', 'route' => '/merchandising/tna-templates', 'permission' => 'merchandising.manage'],
            ],
        ],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['merchandising.quotation.accepted', 'merchandising.order.amended', 'merchandising.materials.booked'],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'tna_late', 'label' => 'merchandising::dashboard.tna_late', 'type' => 'stat', 'provider' => MerchandisingWidgets::class, 'permission' => 'merchandising.view'],
    ]],
    // Late TNA milestones and prices or amendments waiting, in the bell (the TNA reminder).
    'attention' => [MerchandisingWidgets::class],
    'settings' => ['pages' => []],
];
