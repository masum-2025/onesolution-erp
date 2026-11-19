<?php

/*
| Preset: a furniture factory: products vary by wood, finish and size, and
| go cut → assemble → finish → pack. Words: Product, Customer.
*/

return [
    'key' => 'furniture',
    'name' => ['en' => 'Furniture factory', 'bn' => 'আসবাবপত্র কারখানা'],
    'description' => ['en' => 'Products by wood, finish and size; cutting, assembly, finishing and packing.', 'bn' => 'কাঠ, ফিনিশ ও মাপ অনুযায়ী পণ্য; কাটিং, জোড়া লাগানো, ফিনিশিং ও প্যাকিং।'],
    'attribute_sets' => [
        [
            'code' => 'FURNITURE',
            'name' => ['en' => 'Wood, finish and size', 'bn' => 'কাঠ, ফিনিশ ও মাপ'],
            'attributes' => [
                ['code' => 'wood', 'name' => ['en' => 'Wood', 'bn' => 'কাঠ'], 'suggestions' => ['Teak', 'Mahogany', 'Oak', 'MDF']],
                ['code' => 'finish', 'name' => ['en' => 'Finish', 'bn' => 'ফিনিশ'], 'suggestions' => ['Natural', 'Matt', 'Gloss', 'Walnut stain']],
                ['code' => 'size', 'name' => ['en' => 'Size', 'bn' => 'মাপ'], 'suggestions' => []],
            ],
        ],
    ],
    'stage_templates' => [
        [
            'code' => 'FURNITURE',
            'name' => ['en' => 'Furniture', 'bn' => 'আসবাবপত্র'],
            'stages' => [
                ['code' => 'cut', 'name' => ['en' => 'Cutting', 'bn' => 'কাটিং'], 'counts_as' => 'cut'],
                ['code' => 'assemble', 'name' => ['en' => 'Assembly', 'bn' => 'জোড়া লাগানো'], 'counts_as' => 'sew', 'is_qc_point' => true],
                ['code' => 'finish', 'name' => ['en' => 'Finishing', 'bn' => 'ফিনিশিং'], 'counts_as' => 'receive', 'is_qc_point' => true],
                ['code' => 'pack', 'name' => ['en' => 'Packing', 'bn' => 'প্যাকিং'], 'counts_as' => 'pack'],
            ],
        ],
    ],
    'defect_types' => [
        ['code' => 'CRACK', 'severity' => 'critical', 'name' => ['en' => 'Crack or split', 'bn' => 'ফাটল']],
        ['code' => 'JOINT', 'name' => ['en' => 'Loose joint', 'bn' => 'জোড়া ঢিলা']],
        ['code' => 'FINISH', 'name' => ['en' => 'Uneven finish', 'bn' => 'ফিনিশ অসমান']],
        ['code' => 'SCRATCH', 'severity' => 'minor', 'name' => ['en' => 'Scratch or dent', 'bn' => 'দাগ বা টোল']],
        ['code' => 'MEASURE', 'name' => ['en' => 'Out of measurement', 'bn' => 'মাপে ভুল']],
    ],
    'downtime_reasons' => require dirname(__DIR__).'/downtime-reasons.php',
    'terms' => [
        'style' => ['en' => 'Product', 'bn' => 'পণ্য'],
        'buyer' => ['en' => 'Customer', 'bn' => 'ক্রেতা'],
        'line' => ['en' => 'Work centre', 'bn' => 'কাজের ঘর'],
    ],
];
