<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps the company\'s books: sales, purchases, money in and out, and the financial statements.',
    'does' => [
        'Keeps journal entries; entries above your limit wait for an approver.',
        'Makes invoices, credit notes, bills and vendor credits.',
        'Records money received and paid, and shows what is overdue.',
        'Matches the bank\'s statement file with the books.',
        'Takes entries from other modules such as payroll, the till and stock.',
        'Closes months and years so old figures cannot change.',
    ],
    'start' => [
        'Open Set up the books in the module\'s settings and choose a starting chart of accounts.',
        'Enter what you had on the first day in Opening balances.',
        'Add your customers and vendors.',
        'Write sales in Invoices and credit notes and purchases in Bills and vendor credits.',
        'Enter payments in Money received and Money paid.',
        'Check the bank every month in Bank matching, then read Reports.',
    ],
    'works_with' => [
        'payroll' => 'Posts approved salaries to the books.',
        'inventory' => 'Posts the value of stock that comes in and goes out.',
        'pos' => 'Posts the till\'s sales and cash.',
        'expenses' => 'Posts approved claims and money paid back.',
        'fixed_assets' => 'Posts purchases, depreciation and sales of assets.',
        'online_payments' => 'Customers can pay their invoices online.',
    ],
];
