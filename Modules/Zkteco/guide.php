<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Brings punches from ZKTeco fingerprint and card machines into staff attendance.',
    'does' => [
        'Reads several machines every few minutes.',
        'Matches each machine user with an employee.',
        'Keeps punches of unmatched users until you match them.',
        'Only reads the machine and never clears its records.',
        'Works with an online app through a bridge on an office computer.',
    ],
    'start' => [
        'Connect the machine to the office network and note its IP address.',
        'Open Devices and press Add device.',
        'Press Try to see whether the machine answers.',
        'If the app runs online, set up a New bridge on an office computer.',
        'Press Match people and choose the employee for each user.',
    ],
    'works_with' => [
        'attendance' => 'Gets the punches and counts the days.',
        'hrm' => 'Gives the employees to match.',
    ],
];
