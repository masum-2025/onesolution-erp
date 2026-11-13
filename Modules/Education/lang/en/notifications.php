<?php

// Messages Education sends to online applicants (NotificationCatalog: module notifications).
return [
    'templates' => [
        'education_admission_code' => [
            'subject' => 'Your code for application {{ number }}',
            'body' => '{{ organization }}: your code is {{ code }} for application {{ number }} ({{ name }}). It works for {{ minutes }} minutes.',
            'sms' => '{{ organization }}: code {{ code }} for application {{ number }}. Do not share it.',
            'action' => 'Confirm',
        ],
        'education_admission_received' => [
            'subject' => 'Application {{ number }} received',
            'body' => '{{ organization }}: we have the application of {{ name }}. Its number is {{ number }}: keep it to check the status.',
            'sms' => '{{ organization }}: application of {{ name }} received. Number {{ number }}. Keep it to check the status.',
            'action' => 'Check status',
        ],
        'education_admission_decided' => [
            'subject' => 'Application {{ number }}: {{ status }}',
            'body' => '{{ organization }}: the application of {{ name }} ({{ number }}) is now: {{ status }}.',
            'sms' => '{{ organization }}: application {{ number }} ({{ name }}): {{ status }}.',
            'action' => 'Check status',
        ],
    ],
    'catalog' => [
        'education_admission_code' => [
            'name' => 'Application code',
            'description' => 'To the guardian right after an online application, when the rule "Confirm the phone by SMS code" is on.',
        ],
        'education_admission_received' => [
            'name' => 'Application received',
            'description' => 'To the guardian when an online application reaches the office, with its number.',
        ],
        'education_admission_decided' => [
            'name' => 'Application decision',
            'description' => 'To the guardian when an online application is offered a seat, waiting-listed, admitted or not accepted.',
        ],
    ],
];
