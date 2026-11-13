<?php

// ক্লাস লেকচার যে বার্তা পাঠায়।
return [
    'templates' => [
        'education_lectures_published' => [
            'subject' => '{{ subject }}-এ নতুন লেকচার: {{ title }}',
            'body' => '{{ organization }}-এ {{ subject }}-এর জন্য {{ teacher }} "{{ title }}" দিয়েছেন।',
            'sms' => '{{ organization }}: {{ subject }}-এ নতুন লেকচার।',
            'action' => 'লেকচার খুলুন',
        ],
        'education_lectures_homework_given' => [
            'subject' => '{{ subject }}-এ বাড়ির কাজ: {{ title }}',
            'body' => '{{ organization }}-এ {{ subject }}-এ নতুন বাড়ির কাজ: "{{ title }}"। জমার শেষ দিন: {{ due }}।',
            'sms' => '{{ organization }}: {{ subject }}-এ বাড়ির কাজ, জমা {{ due }}।',
            'action' => 'বাড়ির কাজ দেখুন',
        ],
        'education_lectures_homework_checked' => [
            'subject' => 'বাড়ির কাজ দেখা হয়েছে: {{ title }}',
            'body' => '{{ organization }}-এ "{{ title }}" ({{ subject }})-এর উত্তর শিক্ষক দেখেছেন। নম্বর: {{ marks }}।',
            'sms' => '{{ organization }}: "{{ title }}" দেখা হয়েছে, নম্বর {{ marks }}।',
            'action' => 'নম্বর আর মন্তব্য দেখুন',
        ],
        'education_lectures_homework_redo' => [
            'subject' => 'আবার করতে হবে: {{ title }}',
            'body' => '{{ organization }}-এ "{{ title }}" ({{ subject }})-এর উত্তর শিক্ষক আবার করতে বলেছেন। মন্তব্য দেখুন।',
            'sms' => '{{ organization }}: "{{ title }}" আবার করতে হবে।',
            'action' => 'মন্তব্য দেখুন',
        ],
        'education_lectures_live_class_scheduled' => [
            'subject' => '{{ subject }}-এ অনলাইন ক্লাস: {{ starts }}',
            'body' => '{{ organization }}-এ {{ subject }}-এর অনলাইন ক্লাস "{{ title }}" শুরু {{ starts }}। যোগ দেওয়ার লিংক কয়েক মিনিট আগে খুলবে।',
            'sms' => '{{ organization }}: {{ subject }}-এ অনলাইন ক্লাস {{ starts }}।',
            'action' => 'অনলাইন ক্লাস দেখুন',
        ],
    ],
    'catalog' => [
        'education_lectures_published' => [
            'name' => 'নতুন লেকচার',
            'description' => 'শাখার লেকচার প্রকাশ হলে লগইন আছে এমন শিক্ষার্থী আর অভিভাবককে।',
        ],
        'education_lectures_homework_given' => [
            'name' => 'নতুন বাড়ির কাজ',
            'description' => 'শাখায় বাড়ির কাজ দিলে লগইন আছে এমন শিক্ষার্থী আর অভিভাবককে।',
        ],
        'education_lectures_homework_checked' => [
            'name' => 'বাড়ির কাজ দেখা হয়েছে',
            'description' => 'শিক্ষক উত্তর দেখলে শিক্ষার্থী আর তার অভিভাবককে।',
        ],
        'education_lectures_homework_redo' => [
            'name' => 'বাড়ির কাজ আবার করতে হবে',
            'description' => 'শিক্ষক উত্তর ফেরত দিলে শিক্ষার্থী আর তার অভিভাবককে।',
        ],
        'education_lectures_live_class_scheduled' => [
            'name' => 'নতুন অনলাইন ক্লাস',
            'description' => 'শাখার অনলাইন ক্লাস ঠিক হলে লগইন আছে এমন শিক্ষার্থী আর অভিভাবককে।',
        ],
    ],
];
