<?php

return [
    'templates' => [
        'projects_task_assigned' => [
            'subject' => 'New task for you: {{ task }}',
            'body' => '{{ by }} gave you a task in {{ project }} ({{ organization }}): {{ task }}. Due: {{ due }}.',
            'action' => 'Open my tasks',
        ],
        'projects_payment_advised' => [
            'subject' => '{{ other }} says it paid {{ amount }} ({{ project }})',
            'body' => '{{ other }} says it paid {{ amount }} on an invoice of {{ project }} ({{ organization }}). Check that the money arrived, then record it or answer that it did not.',
            'action' => 'Open projects',
        ],
        'projects_quote_answered' => [
            'subject' => '{{ other }} {{ answer }} the quotation for {{ project }}',
            'body' => '{{ other }} {{ answer }} the quotation of {{ project }} ({{ organization }}). It is updated in CRM; an accepted one has its draft invoice in Accounting.',
            'action' => 'Open projects',
        ],
        'projects_task_overdue' => [
            'subject' => 'Task past its due day: {{ task }}',
            'body' => 'The task "{{ task }}" in {{ project }} ({{ organization }}) was due on {{ due }} and is not done yet.',
            'action' => 'Open my tasks',
        ],
        'projects_team_added' => [
            'subject' => 'You are on the team of {{ project }}',
            'body' => '{{ by }} added you to the team of {{ project }} ({{ organization }}) as {{ role }}.',
            'action' => 'Open projects',
        ],
    ],
    'catalog' => [
        'projects_task_assigned' => [
            'name' => 'Task given to you',
            'description' => 'To each person added to a project task.',
        ],
        'projects_payment_advised' => [
            'name' => 'Client says it paid',
            'description' => 'To the person who sent the invoice to a connected client, and the project\'s manager.',
        ],
        'projects_quote_answered' => [
            'name' => 'Client answered a quotation',
            'description' => 'To the person who sent a quotation to a connected client, and the project\'s manager.',
        ],
        'projects_task_overdue' => [
            'name' => 'Task past its due day',
            'description' => 'To a task\'s people, once, when it passes its due day and is not done.',
        ],
        'projects_team_added' => [
            'name' => 'Added to a project team',
            'description' => 'To each person added to a project\'s team (not the person who added themselves).',
        ],
    ],
];
