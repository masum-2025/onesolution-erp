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
    'commission_on_invoice' => [
        'label' => 'Commission on invoiced sales',
        'description' => 'Active: dealer commission plans may pay on what dealers were invoiced (delivered less returns). Inactive: no new plan or run on this basis.',
    ],
    'commission_on_collection' => [
        'label' => 'Commission on collections',
        'description' => 'Active: dealer commission plans may pay on what dealers paid (cleared money; bounced cheques do not count). Inactive: no new plan or run on this basis.',
    ],
    'target_prefix' => [
        'label' => 'Target number prefix',
        'description' => 'Letters before each target number (TGT-2026-0001).',
    ],
    'commission_prefix' => [
        'label' => 'Commission number prefix',
        'description' => 'Letters before each commission plan number (COM-2026-0001); a commission run adds R (COMR-2026-0001).',
    ],
    'claim_prefix' => [
        'label' => 'Claim number prefix',
        'description' => 'Letters before each dealer claim number (CLM-2026-0001).',
    ],
    'flash_offers' => [
        'label' => 'Flash offers',
        'description' => 'When on, the company may push time-boxed offers with a quantity set aside, which dealers claim first come, first served.',
    ],
    'flash_max_hours' => [
        'label' => 'Longest flash offer (hours)',
        'description' => 'A flash offer may be open for at most this many hours.',
    ],
    'flash_claim_hold_hours' => [
        'label' => 'Hold a flash claim for (hours)',
        'description' => 'What a dealer claims is kept for it this many hours; not ordered by then, it goes back to the offer.',
    ],
];
