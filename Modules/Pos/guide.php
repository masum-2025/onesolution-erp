<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Sells at the counter with shifts, barcodes, receipts and returns.',
    'does' => [
        'Sells by barcode, name or code.',
        'Takes cash, card and mobile wallet.',
        'Counts the cash when a shift opens and closes.',
        'Takes goods back against the receipt.',
        'Shows takings by day, hour, cashier and payment.',
        'Can keep selling when the internet drops.',
    ],
    'start' => [
        'Add your items and stock in Inventory first.',
        'Open Counters in the module\'s settings and add a counter with its warehouse.',
        'Open Sell, count the drawer and open the shift.',
        'Scan the items, press Pay and print the receipt.',
        'Count the cash and close the shift in Shifts.',
        'Read the day in Takings.',
    ],
    'works_with' => [
        'inventory' => 'Keeps the items and takes sold goods out of stock.',
        'accounting' => 'Posts sales, VAT and cash to the books.',
        'crm' => 'Remembers customers and their points.',
        'offline_mode' => 'Keeps the till working without internet.',
    ],
];
