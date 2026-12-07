<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs a laboratory or imaging centre from the test order to the signed report.',
    'does' => [
        'Keeps tests with their values and normal ranges.',
        'Bills the ordered tests to the patient.',
        'Prints barcodes for samples and follows each step.',
        'Marks results outside the normal range.',
        'Lets a second person verify and sign before the report is given.',
        'Works out and pays referring doctors\' commission.',
    ],
    'start' => [
        'Open Test list and add your tests and prices.',
        'Open Test values and normal ranges and check each test.',
        'Make a New test order for a patient.',
        'Take the sample, enter the results, then verify and sign.',
        'Hand over the report in Give reports.',
    ],
    'works_with' => [
        'accounting' => 'Referral commission goes into the books.',
        'outpatient' => 'Doctors order tests during a visit.',
        'inpatient' => 'Tests are ordered for admitted patients.',
    ],
];
