<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs offers for dealers: discounts, free goods, cash-back, targets and commission.',
    'does' => [
        'Adds slab discounts, free goods, combos and cash-back to dealer orders.',
        'Keeps trade budgets and shows how much is spent.',
        'Sets dealer targets and shows how far each has come.',
        'Works out commission on sales or collections.',
        'Turns cash-back and commission into claims.',
    ],
    'start' => [
        'Open Trade budgets and press New budget.',
        'Open Schemes, press New scheme, write its slabs and send it for approval.',
        'From the start day, dealer orders get the scheme by themselves.',
        'Set goals in Targets and plans in Commission.',
        'Settle what dealers are owed in Claims.',
    ],
    'works_with' => [
        'dealer_sales' => 'Schemes work on its orders and deliveries.',
        'dealer_network' => 'Gives the dealers and territories.',
        'inventory' => 'Gives the items and free goods.',
        'client_portal' => 'Dealers see their own targets and claims.',
    ],
];
