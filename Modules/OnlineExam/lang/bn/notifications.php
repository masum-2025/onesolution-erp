<?php

// অনলাইন পরীক্ষা যে বার্তা পাঠায়।
return [
    'templates' => [
        'online_exam_published' => [
            'subject' => '{{ subject }} বিষয়ে অনলাইন পরীক্ষা: {{ title }}',
            'body' => '{{ organization }}-এ {{ subject }} বিষয়ে নতুন অনলাইন পরীক্ষা: "{{ title }}"। শুরু {{ opens }}, শেষ {{ closes }}।',
            'sms' => '{{ organization }}: {{ subject }} বিষয়ে অনলাইন পরীক্ষা, শুরু {{ opens }}।',
            'action' => 'পরীক্ষা দেখুন',
        ],
        'online_exam_result_ready' => [
            'subject' => 'অনলাইন পরীক্ষার ফল: {{ title }}',
            'body' => '{{ organization }}-এর অনলাইন পরীক্ষা "{{ title }}" ({{ subject }})-এ {{ student }} পেয়েছে {{ score }}।',
            'sms' => '{{ organization }}: {{ title }}-এ {{ student }} পেয়েছে {{ score }}।',
            'action' => 'ফল দেখুন',
        ],
    ],
];
