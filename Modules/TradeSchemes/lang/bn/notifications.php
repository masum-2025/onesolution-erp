<?php

// Trade schemes যে বার্তা পাঠায় (NotificationCatalog: মডিউলের নোটিফিকেশন)।
return [
    'templates' => [
        'trade_schemes_flash_offer' => [
            'subject' => '{{ organization }}-এর ফ্ল্যাশ অফার: {{ offer }}',
            'body' => '{{ organization }} নতুন একটি ফ্ল্যাশ অফার দিয়েছে: {{ offer }}।

অফারটি শেষ হবে {{ ends }}-এ, আর পরিমাণ সীমিত: আগে এলে আগে পাবেন। শেষ হওয়ার আগেই আপনার অংশ নিয়ে নিন।',
            'action' => 'অফার দেখুন',
        ],
    ],
    'catalog' => [
        'trade_schemes_flash_offer' => ['name' => 'ফ্ল্যাশ অফার চালু', 'description' => 'অফার অনুমোদন হলে, যে ডিলারদের জন্য অফার (পোর্টালে) তাঁদের এবং তাঁদের দেখাশোনার কর্মীদের কাছে।'],
    ],
];
