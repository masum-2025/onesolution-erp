<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs a library: books, members, lending, fines and e-books.',
    'does' => [
        'Keeps books with a number for each copy.',
        'Issues, renews and takes back books by scanning.',
        'Counts late fines and charges for lost books.',
        'Keeps e-books that members can open.',
        'Reminds members of late books and reports on the library\'s use.',
    ],
    'start' => [
        'Check the lending days, limits and fines in the module\'s settings.',
        'Open Books and add books with their copies.',
        'Open Members and add students, staff or others.',
        'Lend and take back books at Issue and return.',
        'Watch Books out and Fines for late books.',
    ],
    'works_with' => [
        'education' => 'Students can be library members.',
        'hrm' => 'Employees can be library members.',
        'education_fees' => 'Student fines can go on the fee bill.',
    ],
];
