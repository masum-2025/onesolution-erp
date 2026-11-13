<?php

// Messages class lectures sends (NotificationCatalog: module notifications).
return [
    'templates' => [
        'education_lectures_published' => [
            'subject' => 'New lecture in {{ subject }}: {{ title }}',
            'body' => '{{ teacher }} posted "{{ title }}" for {{ subject }} at {{ organization }}.',
            'sms' => '{{ organization }}: new lecture in {{ subject }}.',
            'action' => 'Open the lecture',
        ],
        'education_lectures_homework_given' => [
            'subject' => 'Homework in {{ subject }}: {{ title }}',
            'body' => 'New homework in {{ subject }} at {{ organization }}: "{{ title }}". Last day to submit: {{ due }}.',
            'sms' => '{{ organization }}: homework in {{ subject }}, due {{ due }}.',
            'action' => 'See the homework',
        ],
        'education_lectures_homework_checked' => [
            'subject' => 'Homework checked: {{ title }}',
            'body' => 'The teacher checked the answer to "{{ title }}" ({{ subject }}) at {{ organization }}. Marks: {{ marks }}.',
            'sms' => '{{ organization }}: homework "{{ title }}" checked, marks {{ marks }}.',
            'action' => 'See marks and comment',
        ],
        'education_lectures_homework_redo' => [
            'subject' => 'Do it again: {{ title }}',
            'body' => 'The teacher asks for the answer to "{{ title }}" ({{ subject }}) at {{ organization }} to be done again. See the comment.',
            'sms' => '{{ organization }}: please redo homework "{{ title }}".',
            'action' => 'See the comment',
        ],
        'education_lectures_live_class_scheduled' => [
            'subject' => 'Live class in {{ subject }}: {{ starts }}',
            'body' => 'A live class "{{ title }}" in {{ subject }} at {{ organization }} starts {{ starts }}. The join link opens a few minutes before.',
            'sms' => '{{ organization }}: live class in {{ subject }} at {{ starts }}.',
            'action' => 'See live classes',
        ],
    ],
    'catalog' => [
        'education_lectures_published' => [
            'name' => 'New lecture',
            'description' => 'To students and guardians with a login when a lecture of their section is published.',
        ],
        'education_lectures_homework_given' => [
            'name' => 'New homework',
            'description' => 'To students and guardians with a login when homework is given to their section.',
        ],
        'education_lectures_homework_checked' => [
            'name' => 'Homework checked',
            'description' => 'To the student and their guardians when the teacher checks the answer.',
        ],
        'education_lectures_homework_redo' => [
            'name' => 'Homework to do again',
            'description' => 'To the student and their guardians when the teacher sends an answer back.',
        ],
        'education_lectures_live_class_scheduled' => [
            'name' => 'New live class',
            'description' => 'To students and guardians with a login when a live class is scheduled for their section.',
        ],
    ],
];
