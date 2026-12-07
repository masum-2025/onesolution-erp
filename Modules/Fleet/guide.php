<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps the company\'s vehicles and their trips: who drove, how far and the fuel cost.',
    'does' => [
        'Keeps vehicles with registration, make, model and capacity.',
        'Records each trip\'s driver, purpose, destination and kilometres.',
        'Keeps the fuel cost of each trip.',
    ],
    'start' => [
        'Open Vehicles and press New vehicle for each one.',
        'Open Trips and press New trip after a drive.',
        'Choose the vehicle and driver, then write the kilometres and fuel cost.',
    ],
    'works_with' => [
        'hrm' => 'Gives the drivers from the employee list.',
    ],
];
