<?php

/*
| Preset: a garments factory (knit or woven): products vary by size and
| colour, and go cut → sew → wash → finish → pack. Words: Style, Buyer.
*/

return [
    'key' => 'garments',
    'name' => ['en' => 'Garments factory', 'bn' => 'গার্মেন্টস কারখানা'],
    'description' => ['en' => 'Styles by size and colour; cutting, sewing, washing, finishing and packing.', 'bn' => 'সাইজ ও রঙ অনুযায়ী স্টাইল; কাটিং, সেলাই, ওয়াশ, ফিনিশিং ও প্যাকিং।'],
    'attribute_sets' => [
        [
            'code' => 'GARMENT',
            'name' => ['en' => 'Size and colour', 'bn' => 'সাইজ ও রঙ'],
            'attributes' => [
                ['code' => 'size', 'name' => ['en' => 'Size', 'bn' => 'সাইজ'], 'suggestions' => ['XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL']],
                ['code' => 'color', 'name' => ['en' => 'Colour', 'bn' => 'রঙ'], 'suggestions' => ['White', 'Black', 'Navy', 'Red', 'Grey Melange']],
            ],
        ],
    ],
    'stage_templates' => [
        [
            'code' => 'GARMENT',
            'name' => ['en' => 'Garments', 'bn' => 'গার্মেন্টস'],
            'stages' => [
                ['code' => 'cut', 'name' => ['en' => 'Cutting', 'bn' => 'কাটিং'], 'counts_as' => 'cut'],
                ['code' => 'sew', 'name' => ['en' => 'Sewing', 'bn' => 'সেলাই'], 'counts_as' => 'sew', 'is_qc_point' => true],
                ['code' => 'wash', 'name' => ['en' => 'Washing', 'bn' => 'ওয়াশ']],
                ['code' => 'finish', 'name' => ['en' => 'Finishing', 'bn' => 'ফিনিশিং'], 'counts_as' => 'receive', 'is_qc_point' => true],
                ['code' => 'pack', 'name' => ['en' => 'Packing', 'bn' => 'প্যাকিং'], 'counts_as' => 'pack'],
            ],
        ],
    ],
    'defect_types' => require dirname(__DIR__).'/defect-types.php',
    'downtime_reasons' => require dirname(__DIR__).'/downtime-reasons.php',
    'terms' => [
        'style' => ['en' => 'Style', 'bn' => 'স্টাইল'],
        'buyer' => ['en' => 'Buyer', 'bn' => 'বায়ার'],
        'line' => ['en' => 'Sewing line', 'bn' => 'সেলাই লাইন'],
    ],
];
