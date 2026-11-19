<?php

// Production planning rule labels.
return [
    'week_off_days' => [
        'label' => 'Weekly days off',
        'description' => 'Days of the week no line works (1 = Monday … 7 = Sunday; 5 = Friday), unless a calendar day says otherwise.',
    ],
    'ship_buffer_days' => [
        'label' => 'Days before shipping to finish',
        'description' => 'A plan ending within this many days before its ship date is shown as tight; after the ship date as late.',
    ],
    'material_lead_days' => [
        'label' => 'Materials needed days before start',
        'description' => 'How many days before a plan starts its materials must be in the store.',
    ],
    'horizon_days' => [
        'label' => 'Material check ahead (days)',
        'description' => 'How many days ahead the material shortage list looks at plans.',
    ],
    'number_prefix' => [
        'label' => 'Plan number prefix',
        'description' => 'Letters before each plan number (PP-2026-00001).',
    ],
];
