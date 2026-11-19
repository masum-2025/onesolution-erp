<?php

/*
| Product development preset: furniture. A prototype, a finish panel and a
| pre-production piece; wood, board, hardware, finish and packing costs.
*/

return [
    'key' => 'furniture',
    'name' => ['en' => 'Furniture', 'bn' => 'ফার্নিচার'],
    'description' => ['en' => 'Prototype, finish and pre-production samples; wood, board, hardware, finishing, packing and freight cost.', 'bn' => 'প্রোটোটাইপ, ফিনিশ ও প্রি-প্রোডাকশন স্যাম্পল; কাঠ, বোর্ড, হার্ডওয়্যার, ফিনিশিং, প্যাকিং ও ফ্রেইট খরচ।'],
    'sample_types' => [
        ['code' => 'prototype', 'name' => ['en' => 'Prototype', 'bn' => 'প্রোটোটাইপ']],
        ['code' => 'finish', 'name' => ['en' => 'Finish sample', 'bn' => 'ফিনিশ স্যাম্পল']],
        ['code' => 'pre_production', 'name' => ['en' => 'Pre-production piece', 'bn' => 'প্রি-প্রোডাকশন পিস']],
    ],
    'cost_components' => [
        ['code' => 'wood', 'kind' => 'material', 'name' => ['en' => 'Wood and board', 'bn' => 'কাঠ ও বোর্ড']],
        ['code' => 'hardware', 'kind' => 'material', 'name' => ['en' => 'Hardware', 'bn' => 'হার্ডওয়্যার']],
        ['code' => 'finishing', 'kind' => 'fixed', 'name' => ['en' => 'Finishing', 'bn' => 'ফিনিশিং']],
        ['code' => 'packing', 'kind' => 'fixed', 'name' => ['en' => 'Packing', 'bn' => 'প্যাকিং']],
        ['code' => 'freight', 'kind' => 'fixed', 'name' => ['en' => 'Freight', 'bn' => 'ফ্রেইট']],
        ['code' => 'commercial', 'kind' => 'percent', 'name' => ['en' => 'Commercial cost', 'bn' => 'কমার্শিয়াল খরচ']],
    ],
];
