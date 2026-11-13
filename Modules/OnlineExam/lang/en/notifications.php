<?php

// Messages online exams send (NotificationCatalog: module notifications).
return [
    'templates' => [
        'online_exam_published' => [
            'subject' => 'Online test in {{ subject }}: {{ title }}',
            'body' => 'A new online test in {{ subject }} at {{ organization }}: "{{ title }}". It opens {{ opens }} and closes {{ closes }}.',
            'sms' => '{{ organization }}: online test in {{ subject }}, opens {{ opens }}.',
            'action' => 'See the test',
        ],
        'online_exam_result_ready' => [
            'subject' => 'Online test result: {{ title }}',
            'body' => '{{ student }} scored {{ score }} in the online test "{{ title }}" ({{ subject }}) at {{ organization }}.',
            'sms' => '{{ organization }}: {{ student }} scored {{ score }} in {{ title }}.',
            'action' => 'See the result',
        ],
    ],
];
