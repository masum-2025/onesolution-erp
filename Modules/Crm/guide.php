<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps customers, possible sales, follow-ups, estimates and quotations in one place.',
    'does' => [
        'Keeps contacts with tags, source and who looks after them.',
        'Follows deals through the stages of your pipeline.',
        'Reminds people of calls, visits and tasks.',
        'Makes estimates and quotations, and an invoice once accepted.',
        'Keeps loyalty points and what each customer bought.',
    ],
    'start' => [
        'Set your sales stages in Pipelines in the module\'s settings.',
        'Open Contacts and add customers, or bring them in with Import CSV.',
        'Add a possible sale in Deals and move it along as it progresses.',
        'Plan calls and visits, then work through Follow-ups.',
        'Give a price in Estimates and quotes.',
    ],
    'works_with' => [
        'accounting' => 'Makes the customer and the invoice in the books.',
        'pos' => 'Counter sales add to the customer\'s history and points.',
        'inventory' => 'Items can be put on an estimate or quotation.',
        'projects' => 'Makes quotations from a client\'s project.',
    ],
];
