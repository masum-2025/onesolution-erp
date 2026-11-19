<?php

/*
| Production planning preset: any factory. Full speed from day 1, and a
| gentle start for a new product.
*/

return [
    'key' => 'generic',
    'name' => ['en' => 'Any factory', 'bn' => 'যেকোনো কারখানা'],
    'description' => ['en' => 'Full speed from day 1; a new product 75→100% in two days.', 'bn' => 'প্রথম দিন থেকেই পূর্ণ গতি; নতুন পণ্য দুই দিনে ৭৫→১০০%।'],
    'curves' => [
        ['code' => 'full_speed', 'steps' => [100], 'name' => ['en' => 'Full speed from day 1', 'bn' => 'প্রথম দিন থেকেই পূর্ণ গতি']],
        ['code' => 'new_product', 'steps' => [75, 100], 'name' => ['en' => 'New product', 'bn' => 'নতুন পণ্য']],
    ],
];
