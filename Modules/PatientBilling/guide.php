<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Makes patients\' bills, takes the money and closes the cash each day.',
    'does' => [
        'Keeps services and their prices.',
        'Takes payments, part payments and advances.',
        'Sends discounts above your limit for approval, and gives refunds.',
        'Bills corporate and panel clients.',
        'Counts each cashier\'s cash at the end of the day.',
    ],
    'start' => [
        'Open Services and prices and add what you charge for.',
        'Open Corporate and panel if companies pay for their people.',
        'Open Close cash and start the cash day.',
        'Make a New patient bill and take the payment.',
        'Count and close the cash in the evening.',
    ],
    'works_with' => [
        'accounting' => 'Bills, payments and refunds go into the books.',
        'outpatient' => 'Doctors\' fees come onto the bill.',
        'inpatient' => 'Daily bed charges come onto the bill.',
        'diagnostics' => 'Ordered tests come onto the bill.',
    ],
];
