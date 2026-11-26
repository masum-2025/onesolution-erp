<?php

// Ready-made lists for a company selling through distributors, dealers and
// retailers (FMCG, cement, steel, paint, agro inputs, pharma distribution).
return [
    'key' => 'distribution',
    'name' => ['en' => 'Distribution (FMCG, cement, paint …)', 'bn' => 'ডিস্ট্রিবিউশন (এফএমসিজি, সিমেন্ট, রং …)'],
    'description' => ['en' => 'Zone → region → area → territory; distributor, dealer and retailer; common outlet channels.', 'bn' => 'জোন → রিজিয়ন → এরিয়া → টেরিটরি; ডিস্ট্রিবিউটর, ডিলার ও রিটেইলার; সাধারণ দোকানের ধরন।'],
    'levels' => [
        ['code' => 'zone', 'name' => ['en' => 'Zone', 'bn' => 'জোন']],
        ['code' => 'region', 'name' => ['en' => 'Region', 'bn' => 'রিজিয়ন']],
        ['code' => 'area', 'name' => ['en' => 'Area', 'bn' => 'এরিয়া']],
        ['code' => 'territory', 'name' => ['en' => 'Territory', 'bn' => 'টেরিটরি']],
    ],
    'tiers' => [
        ['code' => 'distributor', 'kind' => 'primary', 'name' => ['en' => 'Distributor', 'bn' => 'ডিস্ট্রিবিউটর']],
        ['code' => 'dealer', 'kind' => 'primary', 'name' => ['en' => 'Dealer', 'bn' => 'ডিলার']],
        ['code' => 'retailer', 'kind' => 'secondary', 'name' => ['en' => 'Retailer', 'bn' => 'রিটেইলার']],
    ],
    'channels' => [
        ['code' => 'grocery', 'name' => ['en' => 'Grocery', 'bn' => 'মুদি দোকান']],
        ['code' => 'wholesale', 'name' => ['en' => 'Wholesale', 'bn' => 'পাইকারি']],
        ['code' => 'pharmacy', 'name' => ['en' => 'Pharmacy', 'bn' => 'ফার্মেসি']],
        ['code' => 'modern_trade', 'name' => ['en' => 'Supermarket', 'bn' => 'সুপারশপ']],
        ['code' => 'horeca', 'name' => ['en' => 'Hotel and restaurant', 'bn' => 'হোটেল ও রেস্টুরেন্ট']],
        ['code' => 'hardware', 'name' => ['en' => 'Hardware and building material', 'bn' => 'হার্ডওয়্যার ও নির্মাণসামগ্রী']],
    ],
];
