<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Field force: sales representatives' visits to the dealers and outlets of
| their own territories (Dealer network), made while their attendance timer
| runs, and starting or ending the day at an outlet. Routes, outlet orders
| and van sales come with DL-6.
*/

use Modules\FieldForce\Offline\VisitSync;

$levels = ['platform', 'partner', 'plan', 'group', 'company', 'branch', 'department'];

return [
    'key' => 'field_force',
    'name' => 'field_force::module.name',
    'description' => 'field_force::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Outlets and territories are Dealer network's (DealerDirectory); the timer is Attendance's (Timers).
    'requires' => ['dealer_network', 'attendance'],
    'sectors' => ['distribution', 'vehicle_dealer', 'factory', 'garments', 'retail', 'pharmacy', 'general'],
    'plans' => ['*'],
    'permissions' => [
        // Make visits and see one's own.
        'field_force.visit',
        // See everyone's visits in the territories one looks after.
        'field_force.supervise',
    ],
    'rules' => [
        [
            'key' => 'field_force.start_day_at_outlet',
            'type' => 'boolean',
            'default' => false,
            'label' => 'field_force::rules.start_day_at_outlet.label',
            'description' => 'field_force::rules.start_day_at_outlet.description',
            'overridable_levels' => $levels,
            'category' => 'visits',
            'sort_order' => 10,
        ],
        [
            'key' => 'field_force.visit_radius_m',
            'type' => 'integer',
            'schema' => ['minimum' => 10, 'maximum' => 5000],
            'default' => 100,
            'label' => 'field_force::rules.visit_radius_m.label',
            'description' => 'field_force::rules.visit_radius_m.description',
            'overridable_levels' => $levels,
            'category' => 'visits',
            'sort_order' => 20,
        ],
        [
            'key' => 'field_force.far_visit_action',
            'type' => 'enum',
            'schema' => ['enum' => ['flag', 'block']],
            'default' => 'flag',
            'label' => 'field_force::rules.far_visit_action.label',
            'description' => 'field_force::rules.far_visit_action.description',
            'overridable_levels' => $levels,
            'category' => 'visits',
            'sort_order' => 30,
        ],
        [
            'key' => 'field_force.min_visit_minutes',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 120],
            'default' => 3,
            'label' => 'field_force::rules.min_visit_minutes.label',
            'description' => 'field_force::rules.min_visit_minutes.description',
            'overridable_levels' => $levels,
            'category' => 'visits',
            'sort_order' => 40,
        ],
        [
            'key' => 'field_force.location_retention_days',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 3650],
            'default' => 90,
            'label' => 'field_force::rules.location_retention_days.label',
            'description' => 'field_force::rules.location_retention_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'sensitive' => true,
            'category' => 'visits',
            'sort_order' => 50,
        ],
    ],
    'menu' => [
        [
            'key' => 'field_force',
            'label' => 'field_force::module.menu',
            'route' => '/field-force',
            'icon' => 'map-pin',
            'order' => 60,
            'section' => 'business',
            'children' => [
                ['key' => 'mine', 'label' => 'field_force::module.menu_mine', 'route' => '/field-force/me', 'permission' => 'field_force.visit'],
                ['key' => 'visits', 'label' => 'field_force::module.menu_visits', 'route' => '/field-force/visits', 'permission' => 'field_force.supervise'],
            ],
        ],
    ],
    // The header "New" menu: starting a visit from anywhere.
    'quick_actions' => [
        ['key' => 'visit', 'label' => 'field_force::module.start_visit', 'route' => '/field-force/me', 'permission' => 'field_force.visit', 'icon' => 'map-pin'],
    ],
    'reports' => [
        ['key' => 'visits', 'label' => 'field_force::module.menu_visits', 'route' => '/field-force/visits', 'permission' => 'field_force.supervise'],
    ],
    'events' => [],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    // Visits made while the phone is offline (Offline mode on).
    'sync_records' => [VisitSync::class],
    'settings' => ['pages' => []],
];
