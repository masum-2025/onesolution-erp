<?php

// Ready-made lists for a brand or importer selling vehicles or electronics
// through showrooms and sub-dealers.
return [
    'key' => 'vehicle_dealer',
    'name' => ['en' => 'Vehicle and electronics dealers', 'bn' => 'গাড়ি ও ইলেকট্রনিক্স ডিলার'],
    'description' => ['en' => 'Region → area; showroom dealer, sub-dealer and service point.', 'bn' => 'রিজিয়ন → এরিয়া; শোরুম ডিলার, সাব-ডিলার ও সার্ভিস পয়েন্ট।'],
    'levels' => [
        ['code' => 'region', 'name' => ['en' => 'Region', 'bn' => 'রিজিয়ন']],
        ['code' => 'area', 'name' => ['en' => 'Area', 'bn' => 'এরিয়া']],
    ],
    'tiers' => [
        ['code' => 'showroom', 'kind' => 'primary', 'name' => ['en' => 'Showroom dealer', 'bn' => 'শোরুম ডিলার']],
        ['code' => 'sub_dealer', 'kind' => 'secondary', 'name' => ['en' => 'Sub-dealer', 'bn' => 'সাব-ডিলার']],
        ['code' => 'service_point', 'kind' => 'secondary', 'name' => ['en' => 'Service point', 'bn' => 'সার্ভিস পয়েন্ট']],
    ],
    'channels' => [
        ['code' => 'showroom', 'name' => ['en' => 'Showroom', 'bn' => 'শোরুম']],
        ['code' => 'workshop', 'name' => ['en' => 'Workshop', 'bn' => 'ওয়ার্কশপ']],
    ],
];
