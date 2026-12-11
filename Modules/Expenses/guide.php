<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Employees claim back work expenses and take advances, with receipts and approval.',
    'does' => [
        'Takes claims with a photo or PDF of each receipt.',
        'Works out travel by kilometre and daily allowances.',
        'Sends larger claims to a second approver.',
        'Gives advances before a trip and follows their settlement.',
        'Pays back in cash, by bank or with the salary.',
    ],
    'start' => [
        'Open Kinds of expense in the module\'s settings and add the usual ones.',
        'Set the receipt and approval limits in the settings.',
        'Employees press New claim in My expenses.',
        'Managers decide in To approve.',
        'Pay back approved claims from All claims.',
    ],
    'works_with' => [
        'hrm' => 'Gives the employees and their managers.',
        'payroll' => 'Pays claims back with the salary.',
        'accounting' => 'Posts claims, advances and payments to the books.',
    ],
];
