<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Makes HR letters from your own designs, numbered and kept as they were issued.',
    'does' => [
        'Has ready-made designs for appointment, increment, warning, experience and more.',
        'Fills in each employee\'s details by itself.',
        'Issues a letter to one person or many at once.',
        'Adds your letterhead, signature and stamp.',
        'Lets you revoke a wrong letter.',
    ],
    'start' => [
        'Open Letter designs and add a ready-made design.',
        'Change the wording, add your letterhead and make it active.',
        'Open Issued letters and press Issue letters.',
        'Choose the design, the people and the date, then issue.',
        'Employees read and print theirs in My letters.',
    ],
    'works_with' => [
        'hrm' => 'Gives the employee\'s details for each letter.',
        'payroll' => 'Gives the salary for salary letters.',
    ],
];
