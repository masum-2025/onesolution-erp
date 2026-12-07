<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Students register for the subjects of a session, within credit limits and seats.',
    'does' => [
        'Offers subjects with groups and seats for each session.',
        'Lets the office register students, or students register themselves in the portal.',
        'Checks fewest and most credits and the subjects that must come first.',
        'Keeps waiting lists when a group is full.',
        'Sends registrations to an advisor for approval and records who completed a subject.',
    ],
    'start' => [
        'Check the credit limits and approval in the module\'s settings.',
        'Open Subjects this session and offer the subjects with their seats.',
        'Set the days registration is open.',
        'Open Student registrations to register students and approve what they hand in.',
    ],
    'works_with' => [
        'education_fees' => 'Fees can follow the registered subjects.',
        'education_exams' => 'Published results record who completed a subject.',
        'hrm' => 'Teachers come from the employee list.',
    ],
];
