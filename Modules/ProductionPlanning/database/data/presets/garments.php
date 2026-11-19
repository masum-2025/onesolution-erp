<?php

/*
| Production planning preset: garments. A new style starts at half speed and
| reaches full speed on day 5; a repeat style starts at 80%.
*/

return [
    'key' => 'garments',
    'name' => ['en' => 'Garments', 'bn' => 'গার্মেন্টস'],
    'description' => ['en' => 'New style 50→100% in five days; repeat style 80→100%; full speed.', 'bn' => 'নতুন স্টাইল পাঁচ দিনে ৫০→১০০%; রিপিট স্টাইল ৮০→১০০%; পূর্ণ গতি।'],
    'curves' => [
        ['code' => 'new_style', 'steps' => [50, 65, 80, 90, 100], 'name' => ['en' => 'New style', 'bn' => 'নতুন স্টাইল']],
        ['code' => 'repeat_style', 'steps' => [80, 100], 'name' => ['en' => 'Repeat style', 'bn' => 'রিপিট স্টাইল']],
        ['code' => 'full_speed', 'steps' => [100], 'name' => ['en' => 'Full speed from day 1', 'bn' => 'প্রথম দিন থেকেই পূর্ণ গতি']],
    ],
];
