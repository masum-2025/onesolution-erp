<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Follows a buyer\'s order from the first inquiry to shipping, with a TNA plan of milestones.',
    'does' => [
        'Keeps buyers\' inquiries with target price and ship date.',
        'Makes quotations and keeps every revision.',
        'Turns an accepted price into a factory order.',
        'Plans TNA milestones and warns about late ones.',
        'Records the buyer\'s changes to an order.',
    ],
    'start' => [
        'Open TNA templates and add a ready-made list.',
        'Open Inquiries and press New inquiry.',
        'Write a quotation and record the buyer\'s answer.',
        'Make the order from the accepted price and choose a TNA template.',
        'Watch TNA every day and mark milestones done.',
    ],
    'works_with' => [
        'factory_erp' => 'Makes the order the factory works on.',
        'crm' => 'Keeps the buyers.',
        'procurement' => 'Buys the materials booked for an order.',
    ],
];
