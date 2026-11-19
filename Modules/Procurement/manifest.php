<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Procurement: requisition -> quotations -> purchase order -> goods received
| (an Inventory receipt) -> supplier bill (Accounting). Suppliers are
| Accounting's vendors; stock and the books stay with their own modules.
*/

use Modules\Procurement\Dashboard\ProcurementWidgets;

return [
    'key' => 'procurement',
    'name' => 'procurement::module.name',
    'description' => 'procurement::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    'requires' => ['accounting', 'inventory'],
    'sectors' => ['*'],
    'plans' => ['*'],
    'permissions' => ['procurement.view', 'procurement.request', 'procurement.manage', 'procurement.approve', 'procurement.receive'],
    // The buyer never approves; nobody approves their own (checked in the services).
    'separation_of_duties' => [['procurement.manage', 'procurement.approve']],
    'rules' => [
        [
            'key' => 'procurement.requisition_approval',
            'type' => 'boolean',
            'default' => true,
            'label' => 'procurement::rules.requisition_approval.label',
            'description' => 'procurement::rules.requisition_approval.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'approval',
            'sort_order' => 10,
        ],
        [
            'key' => 'procurement.po_approval_above',
            'type' => 'money',
            // A purchase order worth more waits for someone else; empty = never.
            'schema' => ['properties' => ['amount' => ['minimum' => 0]]],
            'nullable' => true,
            'default' => null,
            'label' => 'procurement::rules.po_approval_above.label',
            'description' => 'procurement::rules.po_approval_above.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'approval',
            'sort_order' => 20,
        ],
        [
            'key' => 'procurement.min_quotes',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 10],
            'default' => 0,
            'label' => 'procurement::rules.min_quotes.label',
            'description' => 'procurement::rules.min_quotes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'approval',
            'sort_order' => 30,
        ],
        [
            'key' => 'procurement.min_quotes_above',
            'type' => 'money',
            // Quotes are needed only for orders worth more; empty = every order.
            'schema' => ['properties' => ['amount' => ['minimum' => 0]]],
            'nullable' => true,
            'default' => null,
            'label' => 'procurement::rules.min_quotes_above.label',
            'description' => 'procurement::rules.min_quotes_above.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'approval',
            'sort_order' => 40,
        ],
        [
            'key' => 'procurement.over_receipt_percent',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 100],
            'default' => 0,
            'label' => 'procurement::rules.over_receipt_percent.label',
            'description' => 'procurement::rules.over_receipt_percent.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'receiving',
            'sort_order' => 50,
        ],
        [
            'key' => 'procurement.approved_suppliers_only',
            'type' => 'boolean',
            'default' => false,
            'label' => 'procurement::rules.approved_suppliers_only.label',
            'description' => 'procurement::rules.approved_suppliers_only.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'sensitive' => true,
            'category' => 'suppliers',
            'sort_order' => 60,
        ],
        [
            'key' => 'procurement.number_prefixes',
            'type' => 'json',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'requisition' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,8}$'],
                    'rfq' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,8}$'],
                    'order' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,8}$'],
                ],
                'additionalProperties' => false,
            ],
            'default' => ['requisition' => 'PR', 'rfq' => 'RFQ', 'order' => 'PO'],
            'label' => 'procurement::rules.number_prefixes.label',
            'description' => 'procurement::rules.number_prefixes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 70,
        ],
    ],
    'menu' => [
        [
            'key' => 'procurement',
            'label' => 'procurement::module.menu',
            'route' => '/procurement',
            'icon' => 'cart',
            'order' => 55,
            'section' => 'business',
            'children' => [
                ['key' => 'requisitions', 'label' => 'procurement::module.menu_requisitions', 'route' => '/procurement/requisitions', 'permission' => 'procurement.view'],
                ['key' => 'rfqs', 'label' => 'procurement::module.menu_rfqs', 'route' => '/procurement/rfqs', 'permission' => 'procurement.view'],
                ['key' => 'orders', 'label' => 'procurement::module.menu_orders', 'route' => '/procurement/orders', 'permission' => 'procurement.view'],
                ['key' => 'suppliers', 'label' => 'procurement::module.menu_suppliers', 'route' => '/procurement/suppliers', 'permission' => 'procurement.view'],
            ],
        ],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['procurement.requisition.approved', 'procurement.order.approved', 'procurement.goods.received'],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'late', 'label' => 'procurement::dashboard.late', 'type' => 'stat', 'provider' => ProcurementWidgets::class, 'permission' => 'procurement.view'],
    ]],
    // Late orders and approvals waiting, in the bell (the late-order reminder).
    'attention' => [ProcurementWidgets::class],
    'settings' => ['pages' => []],
];
