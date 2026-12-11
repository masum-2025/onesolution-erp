<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps employees, departments and designations, and each person\'s history with the company.',
    'does' => [
        'Keeps personal details, job details and documents.',
        'Records hiring, confirmation, transfer, promotion, notice and leaving.',
        'Shows the org chart.',
        'Reminds you before a document expires.',
        'Gives employees a login of their own.',
        'Brings in many employees from a CSV file.',
    ],
    'start' => [
        'Add your departments in Departments.',
        'Add job titles in Designations.',
        'Open Employees and press Hire someone, or use Import employees (CSV).',
        'Set each person\'s manager and check the Org chart.',
        'Give logins in Employee logins in the module\'s settings.',
    ],
    'works_with' => [
        'attendance' => 'Records when employees come and go.',
        'leave' => 'Handles leave and balances.',
        'payroll' => 'Pays the salaries.',
        'recruitment' => 'Turns a chosen candidate into an employee.',
        'letters' => 'Makes HR letters from the employee\'s details.',
    ],
];
