<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Records sales representatives\' visits to the dealers and outlets of their own territories.',
    'does' => [
        'Shows each representative the outlets of their territory, nearest first.',
        'Records when a visit starts and ends, and its result.',
        'Marks visits started too far away or ended too soon.',
        'Lets the working day start and end at an outlet.',
    ],
    'start' => [
        'Put each representative on a territory in Dealer network.',
        'Set the distance and shortest visit in the module\'s settings.',
        'Representatives start their timer in My attendance.',
        'At each outlet they press I am here in Today\'s visits, then Finish visit.',
        'Managers check the visits in Visits.',
    ],
    'works_with' => [
        'dealer_network' => 'Gives the territories, dealers and outlets.',
        'attendance' => 'Keeps the representatives\' work timer.',
        'hrm' => 'Gives the employees.',
    ],
];
