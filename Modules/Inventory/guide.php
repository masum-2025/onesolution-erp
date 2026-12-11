<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps goods in your warehouses: what you have, where it is and what it is worth.',
    'does' => [
        'Keeps items with code, barcode, unit, category and price.',
        'Records goods received, issued, moved and adjusted.',
        'Follows batches and expiry dates.',
        'Shows what is running low.',
        'Counts stock and corrects differences after approval.',
        'Prints item labels.',
    ],
    'start' => [
        'Set Warehouses, Units and Categories in the module\'s settings.',
        'Open Items and press New item for each thing you keep.',
        'Enter what you have now in Receipts and issues, and post it.',
        'Check Stock for what needs reordering.',
        'Count the shelves in Stock counts.',
    ],
    'works_with' => [
        'accounting' => 'Posts the value of stock movements to the books.',
        'pos' => 'Sells the items at the counter.',
        'online_orders' => 'Holds and ships stock for online orders.',
        'procurement' => 'Goods received from suppliers go into stock.',
    ],
];
