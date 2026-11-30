<?php

return [
    'templates' => [
        'nocode_automation' => [
            'subject' => '{{ app }}: {{ record }}',
            'body' => '{{ message }}

{{ organization }}-এর {{ app }}, রেকর্ড {{ record }}।',
            'action' => 'অ্যাপটি খুলুন',
        ],
    ],
    'catalog' => [
        'nocode_automation' => [
            'name' => 'নো-কোড অ্যাপের বার্তা',
            'description' => 'নো-কোড অ্যাপের স্বয়ংক্রিয় কাজ রেকর্ডের নির্মাতা, প্রেরক বা অনুমোদনকারীদের কাছে পাঠায়।',
        ],
    ],
];
