<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Production planning: each line's (work centre's) capacity and calendar,
| plans of orders on lines with their start and end worked out from
| minutes, people, efficiency and a learning curve, plans late for their
| ship date, material shortages (MRP) with a requisition when Procurement
| is on, and plan against actual output.
*/

use Modules\ProductionPlanning\Dashboard\PlanningWidgets;

return [
    'key' => 'production_planning',
    'name' => 'production_planning::module.name',
    'description' => 'production_planning::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Lines, orders, minutes, needs and output are FactoryErp's (its PlanningFeed, BuyerOrders, StyleCosting);
    // stock is Inventory's (FactoryErp needs it); Procurement only when on.
    'requires' => ['factory_erp'],
    'sectors' => ['factory', 'garments'],
    'plans' => ['*'],
    'permissions' => ['production_planning.view', 'production_planning.plan', 'production_planning.manage'],
    'rules' => [
        [
            'key' => 'production_planning.week_off_days',
            'type' => 'json',
            // ISO days of the week (1 = Monday … 7 = Sunday) no line works, unless a calendar day says so.
            'schema' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7], 'maxItems' => 6, 'uniqueItems' => true],
            'default' => [5],
            'label' => 'production_planning::rules.week_off_days.label',
            'description' => 'production_planning::rules.week_off_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'country_specific' => true,
            'category' => 'calendar',
            'sort_order' => 10,
        ],
        [
            'key' => 'production_planning.ship_buffer_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 60],
            'default' => 3,
            'label' => 'production_planning::rules.ship_buffer_days.label',
            'description' => 'production_planning::rules.ship_buffer_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'planning',
            'sort_order' => 20,
        ],
        [
            'key' => 'production_planning.material_lead_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 180],
            'default' => 7,
            'label' => 'production_planning::rules.material_lead_days.label',
            'description' => 'production_planning::rules.material_lead_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'materials',
            'sort_order' => 30,
        ],
        [
            'key' => 'production_planning.horizon_days',
            'type' => 'integer',
            'schema' => ['minimum' => 14, 'maximum' => 366],
            'default' => 120,
            'label' => 'production_planning::rules.horizon_days.label',
            'description' => 'production_planning::rules.horizon_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'materials',
            'sort_order' => 40,
        ],
        [
            'key' => 'production_planning.number_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => 'PP',
            'label' => 'production_planning::rules.number_prefix.label',
            'description' => 'production_planning::rules.number_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 50,
        ],
    ],
    'menu' => [
        [
            'key' => 'production_planning',
            'label' => 'production_planning::module.menu',
            'route' => '/production-planning',
            'icon' => 'calendar-clock',
            'order' => 56,
            'section' => 'business',
            'children' => [
                ['key' => 'board', 'label' => 'production_planning::module.menu_board', 'route' => '/production-planning/board', 'permission' => 'production_planning.view'],
                ['key' => 'plans', 'label' => 'production_planning::module.menu_plans', 'route' => '/production-planning/plans', 'permission' => 'production_planning.view'],
                ['key' => 'materials', 'label' => 'production_planning::module.menu_materials', 'route' => '/production-planning/materials', 'permission' => 'production_planning.view'],
                ['key' => 'setup', 'label' => 'production_planning::module.menu_setup', 'route' => '/production-planning/setup', 'permission' => 'production_planning.manage'],
            ],
        ],
    ],
    // Other modules listen to these; payloads carry ids only.
    'events' => ['production_planning.plan.firmed', 'production_planning.plan.cancelled'],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'late_plans', 'label' => 'production_planning::dashboard.late_plans', 'type' => 'stat', 'provider' => PlanningWidgets::class, 'permission' => 'production_planning.view'],
    ]],
    // Plans ending after their ship date, in the bell.
    'attention' => [PlanningWidgets::class],
    'settings' => ['pages' => []],
];
