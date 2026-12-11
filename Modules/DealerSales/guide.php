<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Sells to dealers: price lists, credit limits, orders, deliveries, returns and collections.',
    'does' => [
        'Keeps price lists with dealer price, retail price and margin.',
        'Checks a dealer\'s credit limit and days on every order.',
        'Suggests what a dealer should order from past sales and stock.',
        'Handles part deliveries, returns and damaged goods.',
        'Records collections, bounced cheques and security deposits.',
        'Shows dues and a health score for each dealer.',
    ],
    'start' => [
        'Make a price list in Price lists and have it approved.',
        'Set each dealer\'s limit and days in Dealer credit.',
        'Take orders in Dealer orders and send them for approval if needed.',
        'Deliver the goods from the order.',
        'Enter money in Collections and follow it in Dues and dealer health.',
    ],
    'works_with' => [
        'dealer_network' => 'Gives the dealers and territories.',
        'inventory' => 'Goods leave and come back to your warehouses.',
        'accounting' => 'Keeps invoices, money received and deposits in the books.',
        'trade_schemes' => 'Adds discounts and free goods to dealer orders.',
    ],
];
