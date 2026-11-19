<?php

/*
| Product development preset: garments. Sample kinds a buyer asks for, in
| order, and the lines a garment cost sheet is made of. A start to change.
*/

return [
    'key' => 'garments',
    'name' => ['en' => 'Garments', 'bn' => 'গার্মেন্টস'],
    'description' => ['en' => 'Proto, fit, size set, PP and shipment samples; fabric, trims, wash, print, test, freight and commercial cost.', 'bn' => 'প্রোটো, ফিট, সাইজ সেট, পিপি ও শিপমেন্ট স্যাম্পল; কাপড়, ট্রিমস, ওয়াশ, প্রিন্ট, টেস্ট, ফ্রেইট ও কমার্শিয়াল খরচ।'],
    'sample_types' => [
        ['code' => 'proto', 'name' => ['en' => 'Proto sample', 'bn' => 'প্রোটো স্যাম্পল']],
        ['code' => 'fit', 'name' => ['en' => 'Fit sample', 'bn' => 'ফিট স্যাম্পল']],
        ['code' => 'size_set', 'name' => ['en' => 'Size set', 'bn' => 'সাইজ সেট']],
        ['code' => 'pp', 'name' => ['en' => 'Pre-production (PP) sample', 'bn' => 'প্রি-প্রোডাকশন (পিপি) স্যাম্পল']],
        ['code' => 'shipment', 'name' => ['en' => 'Shipment sample', 'bn' => 'শিপমেন্ট স্যাম্পল']],
    ],
    'cost_components' => [
        ['code' => 'fabric', 'kind' => 'material', 'name' => ['en' => 'Fabric', 'bn' => 'কাপড়']],
        ['code' => 'trims', 'kind' => 'material', 'name' => ['en' => 'Trims and accessories', 'bn' => 'ট্রিমস ও এক্সেসরিজ']],
        ['code' => 'wash', 'kind' => 'fixed', 'name' => ['en' => 'Washing', 'bn' => 'ওয়াশিং']],
        ['code' => 'print_emb', 'kind' => 'fixed', 'name' => ['en' => 'Print / embroidery', 'bn' => 'প্রিন্ট / এমব্রয়ডারি']],
        ['code' => 'test', 'kind' => 'fixed', 'name' => ['en' => 'Lab test', 'bn' => 'ল্যাব টেস্ট']],
        ['code' => 'freight', 'kind' => 'fixed', 'name' => ['en' => 'Freight', 'bn' => 'ফ্রেইট']],
        ['code' => 'commercial', 'kind' => 'percent', 'name' => ['en' => 'Commercial cost', 'bn' => 'কমার্শিয়াল খরচ']],
    ],
];
