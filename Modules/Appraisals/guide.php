<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Yearly or half-yearly reviews of employees, from goals to a final score.',
    'does' => [
        'Runs review cycles with a last day for each step.',
        'Lets people write goals with weights, and managers approve them.',
        'Collects the self review and the manager\'s review.',
        'Works out the score and its band.',
        'Reminds people before a step ends.',
    ],
    'start' => [
        'Open Competencies in the module\'s settings and add the usual ones.',
        'Open Review cycles and press New cycle: name, period, people and last days.',
        'Open the cycle; everyone\'s appraisal starts.',
        'Employees write goals and rate themselves in My appraisal.',
        'Managers approve goals and give ratings in My team.',
        'Close the cycle when everyone is done.',
    ],
    'works_with' => [
        'hrm' => 'Gives the employees and their managers.',
        'payroll' => 'Increments can follow the appraisal band.',
    ],
];
