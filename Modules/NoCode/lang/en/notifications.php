<?php

return [
    'templates' => [
        'nocode_automation' => [
            'subject' => '{{ app }}: {{ record }}',
            'body' => '{{ message }}

{{ app }} at {{ organization }}, record {{ record }}.',
            'action' => 'Open the app',
        ],
    ],
    'catalog' => [
        'nocode_automation' => [
            'name' => 'No-code app message',
            'description' => 'Sent by a no-code app automation to the maker, the sender or the approvers of a record.',
        ],
    ],
];
