<?php

/*
| Preset: any factory: products without attributes (each product is one
| item), made then packed. A start to edit; a new industry gets its own file.
*/

return [
    'key' => 'generic',
    'name' => ['en' => 'Any factory', 'bn' => 'যেকোনো কারখানা'],
    'description' => ['en' => 'Products without variants; making and packing. Edit it to fit.', 'bn' => 'ভ্যারিয়েন্ট ছাড়া পণ্য; তৈরি ও প্যাকিং। প্রয়োজনমতো বদলে নিন।'],
    'stage_templates' => [
        [
            'code' => 'GENERIC',
            'name' => ['en' => 'Make and pack', 'bn' => 'তৈরি ও প্যাকিং'],
            'stages' => [
                ['code' => 'make', 'name' => ['en' => 'Making', 'bn' => 'তৈরি'], 'counts_as' => 'sew', 'is_qc_point' => true],
                ['code' => 'pack', 'name' => ['en' => 'Packing', 'bn' => 'প্যাকিং'], 'counts_as' => 'receive'],
            ],
        ],
    ],
    'downtime_reasons' => require dirname(__DIR__).'/downtime-reasons.php',
    'terms' => [
        'style' => ['en' => 'Product', 'bn' => 'পণ্য'],
        'buyer' => ['en' => 'Customer', 'bn' => 'ক্রেতা'],
        'line' => ['en' => 'Work centre', 'bn' => 'কাজের ঘর'],
    ],
];
