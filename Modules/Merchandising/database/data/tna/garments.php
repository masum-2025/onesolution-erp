<?php

/*
| TNA preset: a garments export order. Days are counted back from the ship
| date (ex-factory), except the first steps, counted from the order date.
*/

return [
    'key' => 'garments',
    'name' => ['en' => 'Garments export order', 'bn' => 'গার্মেন্টস রপ্তানি অর্ডার'],
    'description' => ['en' => 'Lab dip, bookings, PP sample, fabric in-house, cutting, sewing, final inspection, ex-factory.', 'bn' => 'ল্যাব ডিপ, বুকিং, পিপি স্যাম্পল, ফেব্রিক ইন-হাউস, কাটিং, সেলাই, ফাইনাল ইন্সপেকশন, এক্স-ফ্যাক্টরি।'],
    'templates' => [
        [
            'code' => 'GARMENT',
            'name' => ['en' => 'Garments export order', 'bn' => 'গার্মেন্টস রপ্তানি অর্ডার'],
            'tasks' => [
                ['code' => 'lab_dip', 'name' => ['en' => 'Lab dip approved', 'bn' => 'ল্যাব ডিপ অনুমোদন'], 'anchor' => 'order_on', 'offset_days' => 7, 'department' => 'Merchandising'],
                ['code' => 'fabric_booking', 'name' => ['en' => 'Fabric booked', 'bn' => 'ফেব্রিক বুকিং'], 'anchor' => 'order_on', 'offset_days' => 10, 'department' => 'Merchandising', 'is_critical' => true],
                ['code' => 'trims_booking', 'name' => ['en' => 'Trims booked', 'bn' => 'ট্রিমস বুকিং'], 'anchor' => 'order_on', 'offset_days' => 14, 'department' => 'Merchandising'],
                ['code' => 'pp_sample', 'name' => ['en' => 'PP sample approved', 'bn' => 'পিপি স্যাম্পল অনুমোদন'], 'anchor' => 'ship_on', 'offset_days' => -35, 'department' => 'Sample', 'is_critical' => true],
                ['code' => 'fabric_inhouse', 'name' => ['en' => 'Fabric in-house', 'bn' => 'ফেব্রিক ইন-হাউস'], 'anchor' => 'ship_on', 'offset_days' => -30, 'department' => 'Store', 'is_critical' => true],
                ['code' => 'trims_inhouse', 'name' => ['en' => 'Trims in-house', 'bn' => 'ট্রিমস ইন-হাউস'], 'anchor' => 'ship_on', 'offset_days' => -25, 'department' => 'Store'],
                ['code' => 'cutting', 'name' => ['en' => 'Cutting started', 'bn' => 'কাটিং শুরু'], 'anchor' => 'ship_on', 'offset_days' => -21, 'department' => 'Cutting'],
                ['code' => 'sewing', 'name' => ['en' => 'Sewing started', 'bn' => 'সেলাই শুরু'], 'anchor' => 'ship_on', 'offset_days' => -18, 'department' => 'Sewing', 'is_critical' => true],
                ['code' => 'finishing', 'name' => ['en' => 'Finishing done', 'bn' => 'ফিনিশিং শেষ'], 'anchor' => 'ship_on', 'offset_days' => -5, 'department' => 'Finishing'],
                ['code' => 'final_inspection', 'name' => ['en' => 'Final inspection passed', 'bn' => 'ফাইনাল ইন্সপেকশন পাস'], 'anchor' => 'ship_on', 'offset_days' => -2, 'department' => 'Quality', 'is_critical' => true],
                ['code' => 'ex_factory', 'name' => ['en' => 'Ex-factory', 'bn' => 'এক্স-ফ্যাক্টরি'], 'anchor' => 'ship_on', 'offset_days' => 0, 'department' => 'Commercial', 'is_critical' => true],
            ],
        ],
    ],
];
