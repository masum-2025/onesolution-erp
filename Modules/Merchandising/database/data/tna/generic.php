<?php

/*
| TNA preset: any made-to-order product. A short list to start from and
| change: material booked, material in, production, check, delivery.
*/

return [
    'key' => 'generic',
    'name' => ['en' => 'Any made-to-order product', 'bn' => 'যেকোনো অর্ডারভিত্তিক পণ্য'],
    'description' => ['en' => 'Material booked and in, production started and done, checked, delivered.', 'bn' => 'কাঁচামাল বুকিং ও ইন-হাউস, উৎপাদন শুরু ও শেষ, পরীক্ষা, ডেলিভারি।'],
    'templates' => [
        [
            'code' => 'GENERIC',
            'name' => ['en' => 'Made-to-order', 'bn' => 'অর্ডারভিত্তিক'],
            'tasks' => [
                ['code' => 'material_booking', 'name' => ['en' => 'Material booked', 'bn' => 'কাঁচামাল বুকিং'], 'anchor' => 'order_on', 'offset_days' => 3, 'is_critical' => true],
                ['code' => 'material_inhouse', 'name' => ['en' => 'Material in-house', 'bn' => 'কাঁচামাল ইন-হাউস'], 'anchor' => 'ship_on', 'offset_days' => -14, 'is_critical' => true],
                ['code' => 'production_start', 'name' => ['en' => 'Production started', 'bn' => 'উৎপাদন শুরু'], 'anchor' => 'ship_on', 'offset_days' => -10],
                ['code' => 'production_done', 'name' => ['en' => 'Production done', 'bn' => 'উৎপাদন শেষ'], 'anchor' => 'ship_on', 'offset_days' => -3],
                ['code' => 'quality_check', 'name' => ['en' => 'Quality checked', 'bn' => 'মান যাচাই'], 'anchor' => 'ship_on', 'offset_days' => -1],
                ['code' => 'delivery', 'name' => ['en' => 'Delivered', 'bn' => 'ডেলিভারি'], 'anchor' => 'ship_on', 'offset_days' => 0, 'is_critical' => true],
            ],
        ],
    ],
];
