<?php

// নোটিশ যে বার্তা পাঠায়; প্রেরকের নিজের লেখা।
return [
    'templates' => [
        'notices_notice' => [
            'subject' => '{{ title }}',
            'body' => '{{ body }}',
            'sms' => '{{ title }}: {{ body }}',
            'action' => 'নোটিশ বোর্ড খুলুন',
        ],
    ],
    'catalog' => [
        'notices_notice' => [
            'name' => 'নোটিশ',
            'description' => 'প্রতিষ্ঠান তার নিজের ভাষায় যে নোটিশ পাঠায়।',
        ],
    ],
];
