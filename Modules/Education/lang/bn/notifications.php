<?php

// অনলাইন আবেদনকারীদের কাছে শিক্ষা মডিউল যে বার্তা পাঠায় (NotificationCatalog: module notifications).
return [
    'templates' => [
        'education_admission_code' => [
            'subject' => 'আবেদন {{ number }}-এর কোড',
            'body' => '{{ organization }}: আবেদন {{ number }} ({{ name }})-এর কোড {{ code }}। এটি {{ minutes }} মিনিট কাজ করবে।',
            'sms' => '{{ organization }}: আবেদন {{ number }}-এর কোড {{ code }}। কাউকে বলবেন না।',
            'action' => 'নিশ্চিত করুন',
        ],
        'education_admission_received' => [
            'subject' => 'আবেদন {{ number }} পাওয়া গেছে',
            'body' => '{{ organization }}: {{ name }}-এর আবেদন পাওয়া গেছে। আবেদন নম্বর {{ number }}: অবস্থা দেখতে এটি রেখে দিন।',
            'sms' => '{{ organization }}: {{ name }}-এর আবেদন পাওয়া গেছে। নম্বর {{ number }}। অবস্থা দেখতে রেখে দিন।',
            'action' => 'অবস্থা দেখুন',
        ],
        'education_admission_decided' => [
            'subject' => 'আবেদন {{ number }}: {{ status }}',
            'body' => '{{ organization }}: {{ name }}-এর আবেদন ({{ number }}) এখন: {{ status }}।',
            'sms' => '{{ organization }}: আবেদন {{ number }} ({{ name }}): {{ status }}।',
            'action' => 'অবস্থা দেখুন',
        ],
    ],
    'catalog' => [
        'education_admission_code' => [
            'name' => 'আবেদনের কোড',
            'description' => 'অনলাইনে আবেদনের পরপরই অভিভাবককে যায়, যখন "SMS কোডে ফোন নিশ্চিত করা" নিয়ম চালু থাকে।',
        ],
        'education_admission_received' => [
            'name' => 'আবেদন পাওয়া গেছে',
            'description' => 'অনলাইন আবেদন অফিসে পৌঁছালে নম্বরসহ অভিভাবককে যায়।',
        ],
        'education_admission_decided' => [
            'name' => 'আবেদনের সিদ্ধান্ত',
            'description' => 'অনলাইন আবেদনে আসন দেওয়া, অপেক্ষমাণ তালিকা, ভর্তি বা বাতিল হলে অভিভাবককে যায়।',
        ],
    ],
];
