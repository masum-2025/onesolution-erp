<?php

// Field force rule labels.
return [
    'start_day_at_outlet' => [
        'label' => 'Start and end the day at an outlet',
        'description' => 'When on, people may start and end their attendance timer at an active dealer or outlet of a territory they are assigned to, even where a workplace is required.',
    ],
    'visit_radius_m' => [
        'label' => 'How near the outlet (metres)',
        'description' => 'Someone this near an outlet\'s saved point counts as being there.',
    ],
    'far_visit_action' => [
        'label' => 'Visit started too far away',
        'description' => 'Flag: the visit is kept with a mark for the supervisor. Block: it cannot start without an exact location near the outlet. Outlets without a saved point are only ever flagged.',
    ],
    'min_visit_minutes' => [
        'label' => 'Shortest visit (minutes)',
        'description' => 'A shorter visit gets a mark for the supervisor, unless the shop was closed. 0 = no mark.',
    ],
    'location_retention_days' => [
        'label' => 'Keep visit locations (days)',
        'description' => 'Where a visit was made is forgotten after this many days. How far it was from the outlet stays.',
    ],
];
