<?php

/*
| Product development preset: any made-to-order product. One sample and a
| pre-production sample; materials, packing, other costs and commercial cost.
*/

return [
    'key' => 'generic',
    'name' => ['en' => 'Any made-to-order product', 'bn' => 'যেকোনো অর্ডারভিত্তিক পণ্য'],
    'description' => ['en' => 'A sample and a pre-production sample; materials, packing, other and commercial cost.', 'bn' => 'স্যাম্পল ও প্রি-প্রোডাকশন স্যাম্পল; কাঁচামাল, প্যাকিং, অন্যান্য ও কমার্শিয়াল খরচ।'],
    'sample_types' => [
        ['code' => 'sample', 'name' => ['en' => 'Sample', 'bn' => 'স্যাম্পল']],
        ['code' => 'pre_production', 'name' => ['en' => 'Pre-production sample', 'bn' => 'প্রি-প্রোডাকশন স্যাম্পল']],
    ],
    'cost_components' => [
        ['code' => 'material', 'kind' => 'material', 'name' => ['en' => 'Materials', 'bn' => 'কাঁচামাল']],
        ['code' => 'packing', 'kind' => 'fixed', 'name' => ['en' => 'Packing', 'bn' => 'প্যাকিং']],
        ['code' => 'other', 'kind' => 'fixed', 'name' => ['en' => 'Other cost', 'bn' => 'অন্যান্য খরচ']],
        ['code' => 'commercial', 'kind' => 'percent', 'name' => ['en' => 'Commercial cost', 'bn' => 'কমার্শিয়াল খরচ']],
    ],
];
