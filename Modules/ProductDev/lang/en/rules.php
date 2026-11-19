<?php

// Product development rule labels.
return [
    'cost_approval' => [
        'label' => 'Cost sheets need approval',
        'description' => 'A cost sheet waits for someone other than who wrote it to approve it. Off: approved when submitted.',
    ],
    'cost_per_minute' => [
        'label' => 'Cost per minute',
        'description' => 'What one standard minute of work costs, with its currency, in thousandths of the smallest unit (USD 0.065 = 6500). Fills new cost sheets in that currency. Empty: typed on each sheet.',
    ],
    'overhead_bp' => [
        'label' => 'Overhead (basis points)',
        'description' => 'Overhead a new cost sheet adds on top of its costs, in basis points (500 = 5%).',
    ],
    'profit_bp' => [
        'label' => 'Profit (basis points)',
        'description' => 'Profit a new cost sheet adds on top of the total cost, in basis points (1000 = 10%).',
    ],
    'sample_due_days' => [
        'label' => 'Sample due after (days)',
        'description' => 'How many days after it is asked for a sample is due, unless a date is given.',
    ],
    'file_max_kb' => [
        'label' => 'Largest tech pack file (KB)',
        'description' => 'The largest file a tech pack accepts, in kilobytes.',
    ],
    'file_types' => [
        'label' => 'Tech pack file kinds',
        'description' => 'The kinds of files a tech pack accepts (PDF, JPG, PNG, WebP, XLSX, DXF), checked by name and content.',
    ],
    'number_prefixes' => [
        'label' => 'Number prefixes',
        'description' => 'The letters before sample and cost sheet numbers, e.g. SMP-2026-00001.',
    ],
];
