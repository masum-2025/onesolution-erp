<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Keeps the students of a school, college, university, madrasa or coaching centre, from the application to the certificate. The other education modules build on it.',
    'does' => [
        'Keeps programs, classes, sessions and sections the way your institution names them.',
        'Takes applications at the office or online in admission rounds, and admits students.',
        'Keeps one record per student with guardians, section, roll and your own extra fields.',
        'Moves students to the next class with promotions that a second person can approve.',
        'Prints ID cards and certificates with a QR code that can be checked.',
    ],
    'start' => [
        'Open Settings > Programs, classes and sessions and set up your classes and the running session.',
        'Open Sections and add the sections of each class.',
        'Add students one by one with New student, or many at once with the CSV import on the Students page.',
        'Open Admission rounds (online) when you want families to apply themselves.',
        'Choose a design in Document designs, then print from ID cards and certificates.',
    ],
    'works_with' => [
        'education_fees' => 'Bills students their fees; admission fees can be billed on admitting.',
        'student_attendance' => 'Takes attendance of the same sections.',
        'education_exams' => 'Holds exams and results for the same classes and subjects.',
        'hrm' => 'Teachers come from the employee list.',
        'crm' => 'Enquiries in chosen pipelines can become applications.',
    ],
];
