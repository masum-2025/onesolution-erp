<?php

// The late book reminder (NotificationCatalog: module notifications).
return [
    'templates' => [
        'library_overdue' => [
            'subject' => 'Library book late: {{ title }}',
            'body' => '{{ member }} has not returned "{{ title }}" to {{ organization }}. It was due on {{ due }} ({{ days }} days ago). Please bring it back to the library soon.',
            'sms' => '{{ organization }}: "{{ title }}" ({{ member }}) was due on {{ due }}, {{ days }} days late. Please return it.',
            'action' => 'Open the library',
        ],
    ],
    'catalog' => [
        'library_overdue' => [
            'name' => 'Late library book',
            'description' => 'Sent the day after a library book was due and then once a week until it comes back.',
        ],
    ],
];
