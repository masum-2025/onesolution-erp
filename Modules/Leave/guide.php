<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Employees ask for leave, managers approve it, and balances are kept by themselves.',
    'does' => [
        'Keeps the kinds of leave and the days each gives in a year.',
        'Takes requests and sends them through your approval steps.',
        'Shows each person\'s days given, taken and left.',
        'Shows who is away in a calendar.',
        'Lets unused leave be taken as money, with approval.',
    ],
    'start' => [
        'Open Kinds of leave in the module\'s settings and add the usual ones.',
        'Set the approval steps and the leave year in the settings.',
        'Check or correct days in Balances.',
        'Employees press Ask for leave in My leave.',
        'Managers decide in Leave requests.',
    ],
    'works_with' => [
        'hrm' => 'Gives the employees and their managers.',
        'attendance' => 'Approved leave shows in the attendance.',
        'payroll' => 'Pays leave that is taken as money.',
    ],
];
