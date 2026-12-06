<?php

// Messages Attendance sends (NotificationCatalog: module notifications).
return [
    'templates' => [
        'attendance_absent_streak' => [
            'subject' => '{{ organization }}-এ {{ count }} জন কর্মী টানা অনেক দিন অনুপস্থিত',
            'body' => '{{ organization }}-এর এই কর্মীরা ছুটি ছাড়া টানা অনেক কর্মদিবস অনুপস্থিত:

{{ people }}

তাঁদের সাথে যোগাযোগ করুন। অনুপস্থিতি চলতে থাকলে কোনো ব্যবস্থা নেওয়ার আগে আপনার নীতি ও আইন (যেমন লিখিত নোটিশ) মেনে চলুন।',
            'action' => 'হাজিরা খুলুন',
        ],
        'attendance_timers_waiting' => [
            'subject' => '{{ organization }}-এ {{ count }}টি হাজিরার টাইমার যাচাই বাকি',
            'body' => '{{ organization }}-এর এই টাইমারগুলো বন্ধ করা হয়নি, নিজে থেমে গেছে:

{{ people }}

কাজ কখন শেষ হয়েছিল তা ঠিক করে দিন। তার আগে এই সময় গোনা হবে না।',
            'action' => 'টাইমার খুলুন',
        ],
    ],
    'catalog' => [
        'attendance_timers_waiting' => ['name' => 'নিজে থেমে যাওয়া টাইমার', 'description' => 'কেউ টাইমার বন্ধ করতে ভুললে, যাঁরা হাজিরা ঠিক করেন তাঁদের কাছে। প্রতি ইউনিটে দিনে একবার।'],
        'attendance_absent_streak' => ['name' => 'টানা অনেক দিন অনুপস্থিত', 'description' => 'কেউ নির্ধারিত সংখ্যক কর্মদিবস টানা অনুপস্থিত থাকলে কর্মী দেখাশোনা করা ব্যক্তিদের কাছে।'],
    ],
    'started' => ':time-এ শুরু',
    'since' => ':date থেকে :days কর্মদিবস',
];
