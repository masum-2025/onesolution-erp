<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'One calendar of events, holidays and exam days for staff, students and the website.',
    'does' => [
        'Shows events, holidays and exam days together by month.',
        'Lets you choose who an event is for, down to chosen classes.',
        'Adds a year\'s public holidays for students, staff or both.',
        'Shows the calendar in the portal and on the website.',
    ],
    'start' => [
        'Open Holidays, choose the year and tick the public holidays to add.',
        'Correct the days of moon holidays when the official notice comes.',
        'Add your own vacations with Add a holiday.',
        'Open Calendar and press New event for meetings, sports days and programmes.',
    ],
    'works_with' => [
        'attendance' => 'Shares the staff holidays.',
        'student_attendance' => 'Shares the school holidays.',
        'education' => 'Lets an event be for chosen classes.',
        'education_exams' => 'Shows the exam days.',
        'client_portal' => 'Shows the calendar to students and guardians.',
    ],
];
