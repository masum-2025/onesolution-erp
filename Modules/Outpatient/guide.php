<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs doctors\' chambers: serials, waiting room, consultations and prescriptions.',
    'does' => [
        'Keeps doctors, chambers and weekly schedules.',
        'Gives serials and puts the doctor\'s fee on the patient\'s bill.',
        'Counts free follow-ups within the days you set.',
        'Shows the running serial on a waiting-room screen.',
        'Lets doctors call in their patients and write prescriptions from templates.',
    ],
    'start' => [
        'Open Doctors and Chambers and add yours.',
        'Open Weekly schedules and set when each doctor sits.',
        'Open Give a serial and book a patient.',
        'The desk follows the day in Today\'s serials.',
        'Doctors work from My patients.',
    ],
    'works_with' => [
        'diagnostics' => 'Doctors can order tests during the visit.',
        'pharmacy' => 'The pharmacy counter finds the doctor\'s prescription.',
    ],
];
