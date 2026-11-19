<?php

/*
| Production planning preset: furniture. A new design reaches full speed on
| day 3; a known design runs at full speed.
*/

return [
    'key' => 'furniture',
    'name' => ['en' => 'Furniture', 'bn' => 'ফার্নিচার'],
    'description' => ['en' => 'New design 60→100% in three days; known design at full speed.', 'bn' => 'নতুন ডিজাইন তিন দিনে ৬০→১০০%; জানা ডিজাইন পূর্ণ গতিতে।'],
    'curves' => [
        ['code' => 'new_design', 'steps' => [60, 80, 100], 'name' => ['en' => 'New design', 'bn' => 'নতুন ডিজাইন']],
        ['code' => 'full_speed', 'steps' => [100], 'name' => ['en' => 'Full speed from day 1', 'bn' => 'প্রথম দিন থেকেই পূর্ণ গতি']],
    ],
];
