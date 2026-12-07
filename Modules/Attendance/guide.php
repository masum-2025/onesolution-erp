<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Records when employees come and go, with shifts, rosters, holidays and work timers.',
    'does' => [
        'Lets employees check in themselves, with a location check if you want it.',
        'Brings in files from attendance machines.',
        'Counts late, early leaving, overtime and absent days by your rules.',
        'Runs work timers with breaks for people paid by time worked.',
        'Lets people ask for a wrong day to be fixed, with approval.',
    ],
    'start' => [
        'Add your shifts in Shifts and your days off in Holidays.',
        'Give people their shifts in Rosters.',
        'Add your offices in Workplaces if you check the location.',
        'Employees press In and Out in My attendance.',
        'Watch Today, and settle requests in Attendance fixes.',
        'Check Monthly attendance before running the salaries.',
    ],
    'works_with' => [
        'hrm' => 'Gives the employees, branches and departments.',
        'leave' => 'Approved leave is not counted as absence.',
        'payroll' => 'Uses absent days, late days and overtime.',
        'zkteco' => 'Brings punches in from fingerprint and card machines.',
        'offline_mode' => 'People can check in without internet.',
    ],
];
