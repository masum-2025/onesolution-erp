<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Reports and files from the audit log, and how long its entries are kept.',
    'does' => [
        'Shows activity per day, the most common actions and the most active people.',
        'Shows support visits and entries about money.',
        'Gives a period of the audit log as a CSV file through a short-lived link.',
        'Lets you set how long entries are kept; a second person approves the change.',
    ],
    'start' => [
        'Give the module\'s permissions to the people who check the records.',
        'Open Advanced audit and choose a period.',
        'Ask for a CSV file of the period when an auditor needs one.',
        'Set how long entries are kept in the module\'s settings, after asking your adviser.',
    ],
    'works_with' => [],
];
