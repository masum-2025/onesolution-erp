<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Finds new employees, from the job opening to hiring.',
    'does' => [
        'Shows job openings on a public careers page.',
        'Takes applications with a CV.',
        'Moves candidates through your steps on a board.',
        'Plans interviews and collects feedback.',
        'Makes the offer letter and hires the person into HRM.',
    ],
    'start' => [
        'Open Careers page in the module\'s settings and choose its address.',
        'Check the wording in Offer letter there.',
        'Open Job openings, press New opening, then Open.',
        'Move candidates along the board and set interviews.',
        'Interviewers give feedback in My interviews.',
        'Make an offer, then hire the person.',
    ],
    'works_with' => [
        'hrm' => 'The person hired becomes an employee.',
    ],
];
