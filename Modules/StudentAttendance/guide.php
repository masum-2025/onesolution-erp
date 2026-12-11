<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Teachers take attendance on a phone or computer, even offline, and the office sees who is missing.',
    'does' => [
        'Takes attendance once a day or in each period.',
        'Works without internet and sends the marks later.',
        'Tells families when a student is absent.',
        'Shows monthly registers and yearly totals.',
        'Points out students with low attendance.',
    ],
    'start' => [
        'Choose daily or period attendance and the weekly days off in the module\'s settings.',
        'Open Holidays and add the days without classes.',
        'For period attendance, set the times in Periods and times.',
        'Teachers open Today\'s attendance and mark their section.',
        'Check Monthly register for the totals.',
    ],
    'works_with' => [
        'education_exams' => 'Attendance can be shown with the results.',
    ],
];
