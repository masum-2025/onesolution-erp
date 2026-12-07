<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Teachers share notes, homework and live class links; students and guardians open them in the portal.',
    'does' => [
        'Posts lectures with notes, files and video links for a section and subject.',
        'Gives homework with a last date.',
        'Plans live classes; the meeting link opens shortly before the class.',
        'Can ask for approval before a lecture is shown.',
        'Tells families about new lectures, homework and live classes.',
    ],
    'start' => [
        'Make sure each teacher is set on the subjects they teach in Education.',
        'Check the module\'s settings: approval, file sizes and allowed video and meeting sites.',
        'Open All lectures and post the first lecture.',
        'Open Homework and give work to a section.',
        'Open Live classes to plan an online class.',
    ],
    'works_with' => [
        'lesson_plans' => 'Links what was taught with the lectures of the same subject.',
    ],
];
