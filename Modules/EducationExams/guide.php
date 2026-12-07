<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs exams from the routine to the published result: marks, approval, grades and positions.',
    'does' => [
        'Plans exams with papers, dates, rooms and invigilators.',
        'Lets each teacher enter the marks of the sections they teach, and a second person approve them.',
        'Works out grades, GPA and merit positions from your grading scheme.',
        'Combines several exams into final results.',
        'Shows published results and admit cards to families in the portal.',
        'Keeps every correction of a published mark, with its reason.',
    ],
    'start' => [
        'Open Grading schemes and check the grades and points.',
        'Open Exams, make an exam and add its papers and routine.',
        'Teachers open My mark sheets and enter and hand in their marks.',
        'Approve the handed-in marks, then publish the results from the exam.',
        'Open Final results to combine exams for the year.',
    ],
    'works_with' => [
        'timetable' => 'Exam rooms are picked from its room list.',
        'student_attendance' => 'Attendance can be shown with the results.',
        'education_fees' => 'Admit cards and results can wait until fees are paid.',
        'online_exam' => 'Marks of an online test can be sent to an exam.',
    ],
];
