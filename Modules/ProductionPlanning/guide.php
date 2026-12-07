<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Plans which order runs on which line and when, and shows missing materials early.',
    'does' => [
        'Shows every line and day on one plan board.',
        'Works out start and end dates from people, minutes and efficiency.',
        'Marks plans that finish after the ship date.',
        'Finds material shortages and raises requisitions.',
        'Compares the plan with what the line made.',
    ],
    'start' => [
        'Open Setup and give each line its people, minutes and efficiency.',
        'Add closed days and overtime in the calendar there.',
        'Open Plan board and press Plan an order.',
        'Check the dates in Plans and press Make firm.',
        'Open Material shortages and ask for what is missing.',
    ],
    'works_with' => [
        'factory_erp' => 'Gives the orders, lines and daily output.',
        'inventory' => 'Gives the materials in the store.',
        'procurement' => 'Buys the missing materials.',
    ],
];
