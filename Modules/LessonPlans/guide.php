<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Plans what each section is taught and shows how much of the syllabus is done.',
    'does' => [
        'Keeps the lessons and topics of each subject for a class.',
        'Plans the day of each topic for every section.',
        'Lets teachers tick what they taught.',
        'Shows the head which subjects are behind.',
        'Shows families what was taught, if you allow it.',
    ],
    'start' => [
        'Open Syllabus and write the lessons and topics of a subject.',
        'Open Lesson plan, choose a section and set the days.',
        'Teachers tick each topic after the class.',
        'Open Syllabus progress to see who is behind.',
    ],
    'works_with' => [
        'education_lectures' => 'Lectures of the same subject can be linked to a topic.',
    ],
];
