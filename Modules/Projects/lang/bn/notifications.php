<?php

return [
    'templates' => [
        'projects_task_assigned' => [
            'subject' => 'আপনার জন্য নতুন কাজ: {{ task }}',
            'body' => '{{ by }} আপনাকে {{ project }} ({{ organization }})-এ একটা কাজ দিয়েছেন: {{ task }}। শেষ দিন: {{ due }}।',
            'action' => 'আমার কাজ খুলুন',
        ],
        'projects_payment_advised' => [
            'subject' => '{{ other }} জানিয়েছে {{ amount }} পরিশোধ করেছে ({{ project }})',
            'body' => '{{ other }} জানিয়েছে {{ project }} ({{ organization }})-এর একটা বিলে {{ amount }} পরিশোধ করেছে। টাকা এসেছে কি না দেখে হিসাবে তুলুন, অথবা জানান যে পৌঁছায়নি।',
            'action' => 'প্রজেক্ট খুলুন',
        ],
        'projects_quote_answered' => [
            'subject' => '{{ other }} {{ project }}-এর কোটেশন {{ answer }}',
            'body' => '{{ other }} {{ project }} ({{ organization }})-এর কোটেশন {{ answer }}। গ্রাহক তালিকায় হালনাগাদ হয়েছে; গৃহীত হলে হিসাবরক্ষণে খসড়া বিল তৈরি হয়েছে।',
            'action' => 'প্রজেক্ট খুলুন',
        ],
        'projects_task_overdue' => [
            'subject' => 'শেষ দিন পেরোনো কাজ: {{ task }}',
            'body' => '{{ project }} ({{ organization }})-এর "{{ task }}" কাজটার শেষ দিন ছিল {{ due }}, এখনো শেষ হয়নি।',
            'action' => 'আমার কাজ খুলুন',
        ],
        'projects_team_added' => [
            'subject' => 'আপনি {{ project }}-এর দলে আছেন',
            'body' => '{{ by }} আপনাকে {{ project }} ({{ organization }})-এর দলে {{ role }} হিসেবে যোগ করেছেন।',
            'action' => 'প্রজেক্ট খুলুন',
        ],
    ],
    'catalog' => [
        'projects_task_assigned' => [
            'name' => 'আপনাকে দেওয়া কাজ',
            'description' => 'প্রজেক্টের কোনো কাজে যোগ করা প্রত্যেককে।',
        ],
        'projects_payment_advised' => [
            'name' => 'ক্লায়েন্ট পরিশোধের কথা জানিয়েছে',
            'description' => 'সংযুক্ত ক্লায়েন্টকে যিনি বিল পাঠিয়েছেন তাঁকে, আর প্রজেক্টের ম্যানেজারকে।',
        ],
        'projects_quote_answered' => [
            'name' => 'কোটেশনে ক্লায়েন্টের উত্তর',
            'description' => 'সংযুক্ত ক্লায়েন্টকে যিনি কোটেশন পাঠিয়েছেন তাঁকে, আর প্রজেক্টের ম্যানেজারকে।',
        ],
        'projects_task_overdue' => [
            'name' => 'শেষ দিন পেরোনো কাজ',
            'description' => 'কাজের শেষ দিন পেরোলে আর শেষ না হলে, তার লোকদের একবার।',
        ],
        'projects_team_added' => [
            'name' => 'প্রজেক্টের দলে যোগ',
            'description' => 'প্রজেক্টের দলে যোগ হওয়া প্রত্যেককে (নিজেকে যিনি যোগ করেন তাঁকে নয়)।',
        ],
    ],
];
