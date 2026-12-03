<?php

// Trade schemes rule labels.
return [
    'max_discount_pct' => [
        'label' => 'Highest scheme discount (%)',
        'description' => 'A scheme may take at most this share off the dealer price of an item, all schemes on the item together. A scheme with a bigger slab cannot be saved.',
    ],
    'stack_schemes' => [
        'label' => 'Schemes add up',
        'description' => 'On: every scheme a dealer qualifies for gives its reward. Off: an item gets only one scheme, the one that gives the dealer most.',
    ],
    'budget_check' => [
        'label' => 'Trade budget check',
        'description' => 'Block: a scheme whose budget is used up gives nothing more. Warn: it still gives and the order is marked over budget. Off: budgets are only watched.',
    ],
    'scheme_prefix' => [
        'label' => 'Scheme number prefix',
        'description' => 'Letters before each scheme number (SCH-2026-0001).',
    ],
];
