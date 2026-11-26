<?php

// The smallest start: two levels, one dealer kind and outlets.
return [
    'key' => 'generic',
    'name' => ['en' => 'Simple network', 'bn' => 'সাধারণ নেটওয়ার্ক'],
    'description' => ['en' => 'Region → territory; dealer and outlet.', 'bn' => 'রিজিয়ন → টেরিটরি; ডিলার ও দোকান।'],
    'levels' => [
        ['code' => 'region', 'name' => ['en' => 'Region', 'bn' => 'রিজিয়ন']],
        ['code' => 'territory', 'name' => ['en' => 'Territory', 'bn' => 'টেরিটরি']],
    ],
    'tiers' => [
        ['code' => 'dealer', 'kind' => 'primary', 'name' => ['en' => 'Dealer', 'bn' => 'ডিলার']],
        ['code' => 'outlet', 'kind' => 'secondary', 'name' => ['en' => 'Outlet', 'bn' => 'দোকান']],
    ],
    'channels' => [],
];
