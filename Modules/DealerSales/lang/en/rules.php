<?php

// Dealer sales rule labels.
return [
    'credit_check' => [
        'label' => 'Credit check on dealer orders',
        'description' => 'Block: an order over the credit left is refused. Warn: it goes ahead with a warning. Off: no limit check. A dealer on hold is always stopped.',
    ],
    'default_credit_days' => [
        'label' => 'Credit days (default)',
        'description' => 'Days a dealer has to pay an invoice, unless the dealer has its own days.',
    ],
    'price_list_prefix' => [
        'label' => 'Price list number prefix',
        'description' => 'Letters before each price list number (PL-2026-0001).',
    ],
    'approval_over_limit_pct' => [
        'label' => 'Over the credit limit without approval (%)',
        'description' => 'With the credit check on "warn": an order may go over the limit by up to this share of the limit and still be confirmed; more waits for approval by someone else. 0 = any order over the limit waits.',
    ],
    'allow_partial_delivery' => [
        'label' => 'Allow part deliveries',
        'description' => 'On: an order can be delivered in parts. Off: everything the order still owes goes at once.',
    ],
    'return_window_days' => [
        'label' => 'Days to return goods',
        'description' => 'A return or damage claim is taken only this many days after the delivery.',
    ],
    'stock_norm_days' => [
        'label' => 'Stock norm (days of cover)',
        'description' => 'The suggested order fills a dealer up to this many days of its sales.',
    ],
    'suggest_lookback_days' => [
        'label' => 'Days of sales for the suggested order',
        'description' => 'The suggested order works out daily sales from this many past days.',
    ],
    'order_prefix' => [
        'label' => 'Dealer order number prefix',
        'description' => 'Letters before each dealer order number (ORD-2026-0001).',
    ],
    'delivery_prefix' => [
        'label' => 'Delivery number prefix',
        'description' => 'Letters before each delivery number (DLV-2026-0001).',
    ],
    'return_prefix' => [
        'label' => 'Return number prefix',
        'description' => 'Letters before each return or damage claim number (RTN-2026-0001).',
    ],
    'collection_prefix' => [
        'label' => 'Collection number prefix',
        'description' => 'Letters before each collection number (COL-2026-0001).',
    ],
    'collection_methods' => [
        'label' => 'Ways dealers may pay',
        'description' => 'Which ways of paying can be recorded: cash, cheque, mobile wallet, bank deposit.',
    ],
    'mfs_providers' => [
        'label' => 'Mobile wallet providers',
        'description' => 'The mobile wallet services a dealer may pay through, by code (for example bkash).',
    ],
    'cheque_bounce_fee' => [
        'label' => 'Bounced cheque fee',
        'description' => 'Charged to the dealer as a draft invoice when a cheque bounces. Leave empty for no fee.',
    ],
    'slip_max_kb' => [
        'label' => 'Largest deposit slip (KB)',
        'description' => 'The largest photo or PDF of a deposit slip or cheque that can be added to a collection.',
    ],
    'health_score_weights' => [
        'label' => 'Health score weights',
        'description' => 'How much each part counts in the health score of a dealer: payment days, bounced cheques, growth, returns, credit use.',
    ],
    'health_warning_below' => [
        'label' => 'Warn below this health score',
        'description' => 'A dealer whose score falls below this shows on the early warning list.',
    ],
    'auto_hold_below_score' => [
        'label' => 'Put on hold below this health score',
        'description' => 'A dealer whose score falls below this is put on credit hold at once. Leave empty to never hold by score.',
    ],
];
