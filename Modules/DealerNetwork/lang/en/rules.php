<?php

// Dealer network rule labels.
return [
    'number_prefix' => [
        'label' => 'Dealer number prefix',
        'description' => 'Letters before each dealer number (DL-2026-00001).',
    ],
    'registration_fields' => [
        'label' => 'Registration numbers asked of a dealer',
        'description' => 'Which registration numbers a dealer can give (Bangladesh: trade licence, TIN, BIN). Add or remove for your country.',
    ],
    'require_kyc_before_approval' => [
        'label' => 'KYC paper needed before approval',
        'description' => 'When on, a dealer can be approved only after at least one KYC paper (trade licence, ID) is added.',
    ],
    'file_max_kb' => [
        'label' => 'Largest dealer paper (KB)',
        'description' => 'The biggest file that can be added to a dealer, in kilobytes.',
    ],
];
