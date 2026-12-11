<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'A portal in your own brand where parents, employees or customers see only their own records.',
    'does' => [
        'Invites people by email or phone with a link and a code.',
        'Connects each person only to the records you choose.',
        'Waits for your approval before a new person sees anything, unless you change that.',
        'Hides the fields you do not want to show.',
        'Lets you remove someone\'s access at once.',
    ],
    'start' => [
        'Turn on the modules whose records people should see.',
        'Choose the approval and the hidden fields in the module\'s settings.',
        'Open Portal, pick a record and invite the person by email or phone.',
        'Approve the person once they have joined.',
    ],
    'works_with' => [
        'education' => 'Parents and students see the student\'s records.',
        'hrm' => 'Employees see their own records.',
        'patients' => 'Patients see their own records.',
        'accounting' => 'Customers see their own account.',
        'dealer_network' => 'Dealers see their own records.',
    ],
];
