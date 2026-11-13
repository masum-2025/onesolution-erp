<?php

// Rule labels, key = part after "online_exam.".
return [
    'max_attempts_default' => [
        'label' => 'Tries per student (new tests)',
        'description' => 'How many times a student may take a new test. Each test can change it.',
    ],
    'default_minutes' => [
        'label' => 'Minutes per test (new tests)',
        'description' => 'How long a new test lasts. Each test can change it.',
    ],
    'show_answers_after' => [
        'label' => 'When students see the right answers',
        'description' => 'Never, after the test closes, or as soon as they finish. Each test can change it.',
    ],
    'grace_seconds' => [
        'label' => 'Extra seconds for a slow network',
        'description' => 'An answer that arrives this many seconds after the time is over is still taken (it left the phone in time).',
    ],
    'attempt_counts' => [
        'label' => 'Which try counts',
        'description' => 'With several tries: the best, the last or the first one is the result, and is what goes to an exam.',
    ],
    'results_to_guardians' => [
        'label' => 'Guardians see the scores',
        'description' => 'On: guardians see their child\'s scores in the portal and get a mail. Off: only the student does.',
    ],
    'notify_published' => [
        'label' => 'Tell families about new tests',
        'description' => 'Students and guardians with a login get a mail when a test is published for their section.',
    ],
    'image_max_kb' => [
        'label' => 'Largest question picture (KB)',
        'description' => 'A question\'s picture may be at most this big.',
    ],
    'categories' => [
        'tests' => 'Tests',
        'results' => 'Results',
        'questions' => 'Question bank',
    ],
];
