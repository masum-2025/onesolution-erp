<?php

// Rule labels, key = part after "lesson_plans.".
return [
    'behind_days' => [
        'label' => 'Days before a topic counts as behind',
        'description' => 'A topic not taught this many days after its planned end day is shown in red as behind, and the head is told.',
    ],
    'share_with_families' => [
        'label' => 'Families see what was taught',
        'description' => 'On: students and guardians see in the portal which topics were taught this week and how far each subject has gone. Off: nothing is shown to them.',
    ],
    'teacher_edits_syllabus' => [
        'label' => 'Teachers write the syllabus of their subjects',
        'description' => 'On: a teacher adds and changes lessons and topics of a subject they teach in that class. Off: only who manages lesson plans does.',
    ],
    'max_file_kb' => [
        'label' => 'Largest syllabus file (KB)',
        'description' => 'The biggest PDF or picture that can be kept with a syllabus.',
    ],
];
