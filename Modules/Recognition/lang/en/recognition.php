<?php

// Recognition messages and errors (each error says what to do next).
return [
    'defaults' => [
        'BEST_STUDENT' => 'Best student',
        'ATTENDANCE' => 'Full attendance',
        'RESULT' => 'Best result',
        'SPORTS' => 'Sports',
        'CULTURE' => 'Culture and debate',
        'CONDUCT' => 'Good conduct',
        'TEACHER_MONTH' => 'Teacher of the month',
        'EMPLOYEE_MONTH' => 'Employee of the month',
    ],
    'validation' => [
        'awarded_on' => 'The award day cannot be in the future.',
        'type' => 'Choose a kind of award from the list (or none).',
    ],
    'errors' => [
        'not_company_unit' => 'Open a company or one of its branches; a group gives no awards of its own.',
        'award_not_found' => 'This award is not here. Reload the list.',
        'type_not_found' => 'This kind of award is not here. Reload the page.',
        'version_conflict' => 'Someone changed this while you were working. Reload it and make your change again.',
        'no_currency' => 'Set the company\'s currency in its settings before giving cash.',
        'type_code_taken' => 'Another kind of award already has this code. Choose another code.',
        'recipient_not_here' => 'This person cannot be given an award here. Choose them from the list, or choose "Someone else" and type the name.',
        'not_pending' => 'This award is not waiting for approval any more. Reload the list.',
        'own_award' => 'You gave this award, so someone else must approve it.',
        'not_approved' => 'Only an approved award can go on the website.',
        'needs_consent' => 'The person (or the student\'s guardian) has not agreed yet. Write how they agreed (for example "signed form, 12 May"), or ask them to agree in the portal.',
        'decided' => 'This award was cancelled or rejected. Give a new award instead.',
    ],
];
