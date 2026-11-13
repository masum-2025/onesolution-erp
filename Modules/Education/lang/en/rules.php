<?php

// Education rule labels.
return [
    'student_code_format' => [
        'label' => 'Student ID format',
        'description' => 'New students get an ID in this form. {YYYY} or {YY}: year admitted; {PROGRAM}: program code; {SEQ:4}: a number of 4 digits, counted per year (needed). Example: {PROGRAM}-{YY}-{SEQ:3} gives SEC-26-001.',
    ],
    'number_prefixes' => [
        'label' => 'Application and promotion number prefixes',
        'description' => 'Application and promotion numbers start with these letters, then the year and number, e.g. ADM-2026-0007.',
    ],
    'section_capacity_default' => [
        'label' => 'Students per section (unless set)',
        'description' => 'A new section takes this many students unless it has its own number. When it is full, no one else can be placed.',
    ],
    'roll_number_mode' => [
        'label' => 'How roll numbers are given',
        'description' => 'How a student gets a roll number when placed in a section.',
        'options' => [
            'manual' => 'Typed by hand',
            'name' => 'In order of name',
            'admission_order' => 'In order of admission (a new student gets the next roll)',
        ],
    ],
    'promotion_approval' => [
        'label' => 'Promotions need a second person',
        'description' => 'When on, a promotion list is applied only after someone else approves it.',
    ],
    'promotion_undo_days' => [
        'label' => 'Days a promotion can be undone',
        'description' => 'A whole promotion can be undone within these days after it is applied, before the next session starts.',
    ],
    'max_repeats' => [
        'label' => 'Times a student may repeat a class',
        'description' => 'Keeping a student in the same class more often than this needs a confirmation with a reason.',
    ],
    'teacher_scope' => [
        'label' => 'Which students teachers see',
        'description' => 'Which students a person in the teacher role sees in the student list.',
        'options' => [
            'own_sections' => 'Only their own sections (where they are class teacher)',
            'all' => 'Every student of the campus',
        ],
    ],
    'crm_admission_pipelines' => [
        'label' => 'Customer pipelines that bring applications',
        'description' => 'A deal won in one of these Crm pipelines arrives here as an admission application. Type the pipeline keys, for example admissions.',
    ],
    'online_admission_open' => [
        'label' => 'Take applications on the website',
        'description' => 'On: open admission rounds take applications from the website between their dates. Off: the website takes none (the office can still take them at the desk).',
    ],
    'admission_verify_phone' => [
        'label' => 'Confirm the phone by SMS code',
        'description' => 'On: the guardian types a code sent by SMS before the office sees the application; unconfirmed applications go after a day. Off: the application reaches the office at once.',
    ],
    'admission_max_per_phone' => [
        'label' => 'Applications per phone in a round',
        'description' => 'How many applications one phone number may make to one admission round (siblings count separately).',
    ],
    'id_card_valid_months' => [
        'label' => 'ID cards are valid for (months)',
        'description' => '0: until the end of the session the student is in now. Any other number: this many months from the day the card is issued.',
    ],
    'verify_shows' => [
        'label' => 'What scanning the QR shows',
        'description' => 'The institution, the document and whether it is genuine always show. You can also show: student_name, level, issued_on, valid_until. Private details such as mobile or address never show.',
    ],
    'categories' => [
        'admissions' => 'Admissions',
        'numbering' => 'IDs and numbers',
        'sections' => 'Sections and rolls',
        'promotion' => 'Promotion',
        'access' => 'Who sees what',
        'documents' => 'ID cards and certificates',
    ],
];
