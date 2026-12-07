<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Looks after admitted patients from the bed to the discharge paper.',
    'does' => [
        'Keeps wards, cabins and beds, and shows them on a bed board.',
        'Admits patients, with an advance if you ask for one.',
        'Puts the bed charge on the bill every day.',
        'Keeps doctors\' rounds, nursing notes and medicines given.',
        'Discharges patients, only after the bill is paid if you choose so.',
    ],
    'start' => [
        'Add the daily bed charges in Patient billing > Services and prices, then open Wards and cabins and Beds and add yours.',
        'Check the advance and discharge rules in the module\'s settings.',
        'Open Admit a patient and choose a free bed.',
        'Follow the beds on the Bed board.',
        'Write rounds and notes, and discharge, from Admitted patients.',
    ],
    'works_with' => [
        'diagnostics' => 'Tests can be ordered for an admitted patient.',
    ],
];
