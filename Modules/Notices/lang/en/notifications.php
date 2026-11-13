<?php

// The message a notice sends (NotificationCatalog: module notifications). The sender's own words.
return [
    'templates' => [
        'notices_notice' => [
            'subject' => '{{ title }}',
            'body' => '{{ body }}',
            'sms' => '{{ title }}: {{ body }}',
            'action' => 'Open the notice board',
        ],
    ],
    'catalog' => [
        'notices_notice' => [
            'name' => 'Notice',
            'description' => 'A notice the institution sends, in its own words.',
        ],
    ],
];
