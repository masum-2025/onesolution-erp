<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps one record per patient for the whole company. The other healthcare modules use it.',
    'does' => [
        'Registers patients with a number, contact and guardian.',
        'Keeps allergies and the patient\'s history.',
        'Warns when the same patient seems to be registered already, and merges duplicates.',
        'Records who opened a patient\'s record.',
        'Lets invited patients see their own record in the portal.',
    ],
    'start' => [
        'Check the number prefix and who sees which patients in the module\'s settings.',
        'Open Find / new patient and search by name, phone or number first.',
        'Register the patient if nothing is found.',
        'Open Merge duplicates now and then to clean the list.',
    ],
    'works_with' => [
        'patient_billing' => 'Bills the patient for services.',
        'outpatient' => 'Gives the patient a serial with a doctor.',
        'inpatient' => 'Admits the patient to a bed.',
        'diagnostics' => 'Orders tests and keeps the reports.',
    ],
];
