<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Makes the weekly class routine of every section and finds clashes.',
    'does' => [
        'Sets subject, teacher and room for each period of the week.',
        'Warns when a teacher or room is booked twice.',
        'Limits how many classes a teacher has in a day.',
        'Shows teachers, students and guardians their own routine.',
    ],
    'start' => [
        'Open Bell times and set the periods of the day.',
        'Open Rooms and add your classrooms.',
        'Open Section routines and fill the week of each section.',
        'Open Clashes and fix what is listed.',
    ],
    'works_with' => [
        'education_exams' => 'Exams use the same rooms.',
    ],
];
