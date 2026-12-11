<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Sends one notice to the right people by notice board, SMS and email, and shows who read it.',
    'does' => [
        'Sends to all staff, roles, chosen people, classes or sections.',
        'Puts each person\'s own details into the message.',
        'Shows the number of people, SMS and cost before sending.',
        'Sends now or at a time you choose.',
        'Shows who has read it and who has confirmed it.',
    ],
    'start' => [
        'Set the daily SMS limit and SMS price in the module\'s settings.',
        'Write messages you use often in Templates.',
        'Open Send and sent and press New notice.',
        'Choose how to send it and who gets it, check the cost and confirm.',
        'Open the notice later to see who has not read it.',
    ],
    'works_with' => [
        'education' => 'Lets a notice go to classes, sections, students and guardians.',
        'education_fees' => 'Finds students with fees due and puts the amount in the message.',
        'client_portal' => 'Shows notices to students and guardians.',
    ],
];
