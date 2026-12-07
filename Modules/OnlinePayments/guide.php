<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Connects your own payment gateway account, so customers pay you directly.',
    'does' => [
        'Sends the money to your own gateway account.',
        'Checks your store details with the gateway before saving them.',
        'Keeps the password encrypted and never shows it again.',
        'Needs a second person, or a waiting time, before a change takes effect.',
        'Has a test mode with no real money.',
    ],
    'start' => [
        'Open an account with a payment gateway offered in your country.',
        'Open Online payments and connect the gateway with your store details.',
        'Let another person approve the account.',
        'Press Check with gateway, then try a test payment.',
    ],
    'works_with' => [
        'education_fees' => 'Parents pay fees online.',
        'online_orders' => 'Customers pay for their orders.',
        'accounting' => 'Customers pay their invoices.',
    ],
];
