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
];
