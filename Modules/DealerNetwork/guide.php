<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps your sales territories and the distributors, dealers and retailers in them.',
    'does' => [
        'Builds the territory tree, such as zone, area and territory, with its officers.',
        'Keeps distributors, dealers and retailers, and who buys from whom.',
        'Collects trade licences and other KYC papers.',
        'Needs a second person to approve a new dealer.',
        'Gives dealers their own portal.',
    ],
    'start' => [
        'Open Setup and add a ready-made list for your industry.',
        'Build the tree in Territories and put officers on it.',
        'Open Dealers and press Add dealer.',
        'Add the dealer\'s papers and send it for approval.',
        'Another person approves the dealer.',
    ],
    'works_with' => [
        'crm' => 'Keeps each dealer\'s contact.',
        'accounting' => 'Keeps each dealer\'s customer account.',
        'dealer_sales' => 'Adds prices, credit, orders and collections.',
        'field_force' => 'Plans and records visits to dealers and outlets.',
        'client_portal' => 'Lets dealers see their own records.',
    ],
];
