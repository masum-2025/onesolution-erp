<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Dealer network: the sales territory tree, dealer tiers, outlet channels,
| and the distributors, dealers and retailers a company sells through, with
| onboarding (papers, KYC files), approval by someone other than the one who
| sent it, staff looking after territories, and a dealer portal.
*/

use Modules\DealerNetwork\Portal\DealerSubjects;

return [
    'key' => 'dealer_network',
    'name' => 'dealer_network::module.name',
    'description' => 'dealer_network::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Each dealer is a Crm contact (ContactDirectory) and, once approved, an Accounting customer (Customers).
    'requires' => ['crm', 'accounting'],
    'sectors' => ['distribution', 'vehicle_dealer', 'factory', 'garments', 'retail', 'pharmacy', 'general'],
    'plans' => ['*'],
    'permissions' => ['dealer_network.view', 'dealer_network.view_all', 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage'],
    'rules' => [
        [
            'key' => 'dealer_network.number_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'DL',
            'label' => 'dealer_network::rules.number_prefix.label',
            'description' => 'dealer_network::rules.number_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 10,
        ],
        [
            'key' => 'dealer_network.registration_fields',
            'type' => 'json',
            // The registration numbers asked of a dealer (Bangladesh: trade licence, TIN, BIN); a new country is a new list.
            'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,29}$'], 'maxItems' => 8, 'uniqueItems' => true],
            'default' => ['trade_licence', 'tin', 'bin'],
            'label' => 'dealer_network::rules.registration_fields.label',
            'description' => 'dealer_network::rules.registration_fields.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'country_specific' => true,
            'category' => 'onboarding',
            'sort_order' => 20,
        ],
        [
            'key' => 'dealer_network.require_kyc_before_approval',
            'type' => 'boolean',
            'default' => true,
            'label' => 'dealer_network::rules.require_kyc_before_approval.label',
            'description' => 'dealer_network::rules.require_kyc_before_approval.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'onboarding',
            'sort_order' => 30,
        ],
        [
            'key' => 'dealer_network.file_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 20480],
            'default' => 5120,
            'label' => 'dealer_network::rules.file_max_kb.label',
            'description' => 'dealer_network::rules.file_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 40,
        ],
    ],
    'menu' => [
        [
            'key' => 'dealer_network',
            'label' => 'dealer_network::module.menu',
            'route' => '/dealer-network',
            'icon' => 'store',
            'order' => 57,
            'section' => 'business',
            'children' => [
                ['key' => 'dealers', 'label' => 'dealer_network::module.menu_dealers', 'route' => '/dealer-network/dealers', 'permission' => 'dealer_network.view'],
                ['key' => 'territories', 'label' => 'dealer_network::module.menu_territories', 'route' => '/dealer-network/territories', 'permission' => 'dealer_network.view'],
                ['key' => 'setup', 'label' => 'dealer_network::module.menu_setup', 'route' => '/dealer-network/setup', 'permission' => 'dealer_network.manage'],
            ],
        ],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['dealer_network.dealer.approved', 'dealer_network.dealer.status_changed'],
    'portal_subjects' => [DealerSubjects::class],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
