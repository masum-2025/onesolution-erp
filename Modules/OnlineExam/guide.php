<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Gives timed tests that students take in the portal and that are marked automatically.',
    'does' => [
        'Keeps a question bank for each class and subject.',
        'Makes timed tests from those questions.',
        'Marks choice questions itself; teachers mark short answers.',
        'Allows extra seconds for slow networks and as many tries as you set.',
        'Shows scores to students, and to guardians if you allow it.',
    ],
    'start' => [
        'Open Question bank and add questions for a subject.',
        'Open Instructions and write what students read before a test.',
        'Open Online tests and make a test with its time and questions.',
        'Students take the test in the portal.',
        'Mark the short answers and look at the results.',
    ],
    'works_with' => [
        'education_exams' => 'Marks of a test can be sent to an exam.',
    ],
];
