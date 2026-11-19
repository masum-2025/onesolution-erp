<?php

/*
| TNA preset: a furniture order. Design first (from the order date), then
| material and the shop floor counted back from the delivery date.
*/

return [
    'key' => 'furniture',
    'name' => ['en' => 'Furniture order', 'bn' => 'ফার্নিচার অর্ডার'],
    'description' => ['en' => 'Design approved, wood and fittings in, cut, assemble, finish, deliver.', 'bn' => 'ডিজাইন অনুমোদন, কাঠ ও ফিটিংস, কাটিং, অ্যাসেম্বলি, ফিনিশিং, ডেলিভারি।'],
    'templates' => [
        [
            'code' => 'FURNITURE',
            'name' => ['en' => 'Furniture order', 'bn' => 'ফার্নিচার অর্ডার'],
            'tasks' => [
                ['code' => 'design', 'name' => ['en' => 'Design approved', 'bn' => 'ডিজাইন অনুমোদন'], 'anchor' => 'order_on', 'offset_days' => 5, 'department' => 'Design', 'is_critical' => true],
                ['code' => 'wood_inhouse', 'name' => ['en' => 'Wood in-house', 'bn' => 'কাঠ ইন-হাউস'], 'anchor' => 'ship_on', 'offset_days' => -25, 'department' => 'Store', 'is_critical' => true],
                ['code' => 'fittings_inhouse', 'name' => ['en' => 'Fittings in-house', 'bn' => 'ফিটিংস ইন-হাউস'], 'anchor' => 'ship_on', 'offset_days' => -15, 'department' => 'Store'],
                ['code' => 'cutting', 'name' => ['en' => 'Cutting done', 'bn' => 'কাটিং শেষ'], 'anchor' => 'ship_on', 'offset_days' => -14, 'department' => 'Workshop'],
                ['code' => 'assembly', 'name' => ['en' => 'Assembly done', 'bn' => 'অ্যাসেম্বলি শেষ'], 'anchor' => 'ship_on', 'offset_days' => -7, 'department' => 'Workshop'],
                ['code' => 'finishing', 'name' => ['en' => 'Finishing done', 'bn' => 'ফিনিশিং শেষ'], 'anchor' => 'ship_on', 'offset_days' => -3, 'department' => 'Finishing'],
                ['code' => 'delivery', 'name' => ['en' => 'Delivered', 'bn' => 'ডেলিভারি'], 'anchor' => 'ship_on', 'offset_days' => 0, 'department' => 'Sales', 'is_critical' => true],
            ],
        ],
    ],
];
