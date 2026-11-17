<?php

// দেরির বইয়ের রিমাইন্ডার (NotificationCatalog: module notifications)।
return [
    'templates' => [
        'library_overdue' => [
            'subject' => 'লাইব্রেরির বই ফেরতে দেরি: {{ title }}',
            'body' => '{{ member }} এখনো {{ organization }}-এর লাইব্রেরিতে "{{ title }}" বইটি ফেরত দেননি। ফেরতের শেষ তারিখ ছিল {{ due }} ({{ days }} দিন আগে)। দয়া করে তাড়াতাড়ি বইটি লাইব্রেরিতে ফেরত দিন।',
            'sms' => '{{ organization }}: "{{ title }}" ({{ member }}) ফেরতের তারিখ ছিল {{ due }}, {{ days }} দিন দেরি। দয়া করে ফেরত দিন।',
            'action' => 'লাইব্রেরি খুলুন',
        ],
    ],
    'catalog' => [
        'library_overdue' => [
            'name' => 'লাইব্রেরির বই ফেরতে দেরি',
            'description' => 'ফেরতের তারিখের পরদিন, তারপর বই ফেরত না আসা পর্যন্ত প্রতি সপ্তাহে একবার যায়।',
        ],
    ],
];
