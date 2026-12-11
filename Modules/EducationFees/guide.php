<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Bills students, takes the money at the counter and shows who still owes.',
    'does' => [
        'Keeps fee heads and fee structures for each class.',
        'Bills monthly, session and admission fees, by hand or automatically.',
        'Gives discounts and scholarships, with approval above your limit.',
        'Takes payments at the fee counter and prints receipts.',
        'Adds late fines and reminds families of dues.',
        'Keeps scholarship donors, their gifts and how they were used.',
    ],
    'start' => [
        'Open Fee heads and add what you charge for, such as tuition or exam fee.',
        'Open Fee structures and set the amounts for each class.',
        'Open Billing and bill the month or the session.',
        'Take payments at the Fee counter.',
        'Check Who owes and Takings at the end of the day.',
    ],
    'works_with' => [
        'accounting' => 'Bills and payments go into the books.',
        'online_payments' => 'Families can pay their bills online.',
        'course_registration' => 'Fees can follow the subjects a student registered for.',
        'library' => 'Library fines can go on the fee bill.',
    ],
];
