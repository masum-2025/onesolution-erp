<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Handles orders from Facebook, the website and the phone, up to delivery and payment.',
    'does' => [
        'Takes orders with the customer, address and delivery charge.',
        'Holds the stock when an order is confirmed.',
        'Books parcels with couriers and follows them.',
        'Takes cash on delivery or sends a payment link.',
        'Matches the money couriers pay you with the orders.',
        'Follows parcels that are coming back.',
    ],
    'start' => [
        'Set delivery areas and charges in the module\'s settings.',
        'Add your courier account in Couriers.',
        'Take a phone order in New order.',
        'Open it from Orders, confirm it, pack it and send it out.',
        'Record the courier\'s money in Courier payouts.',
        'Check Returning parcels.',
    ],
    'works_with' => [
        'inventory' => 'Holds and ships the goods.',
        'social_commerce' => 'Brings in orders from Facebook and Messenger.',
        'online_payments' => 'Lets customers pay through a payment link.',
        'crm' => 'Keeps the customer and what they bought.',
        'accounting' => 'Posts sales, payments and returns to the books.',
    ],
];
