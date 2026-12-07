<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps awards for students and staff, with a wall of fame on the website.',
    'does' => [
        'Gives awards to one person or a whole team.',
        'Needs a second person for cash awards above your limit.',
        'Shows awards on the website only with the person\'s consent.',
        'Shows each person their own awards in the portal.',
        'Reports the year\'s awards by kind and month.',
    ],
    'start' => [
        'Open Kinds of award and add the usual ones.',
        'Set the cash limit in the module\'s settings.',
        'Open Awards given and press Give an award.',
        'Press Show on website once the person has agreed.',
    ],
    'works_with' => [
        'education' => 'Awards can go to students.',
        'hrm' => 'Awards can go to employees.',
        'client_portal' => 'People see their awards and give their consent.',
    ],
];
