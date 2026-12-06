<?php

// Messages Attendance sends (NotificationCatalog: module notifications).
return [
    'templates' => [
        'attendance_absent_streak' => [
            'subject' => '{{ count }} employee(s) absent many days in a row at {{ organization }}',
            'body' => 'These employees at {{ organization }} have been absent for many working days in a row, without leave:

{{ people }}

Please contact them. If the absence goes on, follow your policy and the law (for example a written notice) before taking any step.',
            'action' => 'Open attendance',
        ],
        'attendance_timers_waiting' => [
            'subject' => '{{ count }} attendance timer(s) to settle at {{ organization }}',
            'body' => 'These timers at {{ organization }} were not stopped and ended by themselves:

{{ people }}

Please say when the work ended. Until then their hours are not counted.',
            'action' => 'Open timers',
        ],
    ],
    'catalog' => [
        'attendance_timers_waiting' => ['name' => 'Timers that stopped by themselves', 'description' => 'To the people who decide attendance fixes, when someone forgot to stop the timer. Once a day for each unit.'],
        'attendance_absent_streak' => ['name' => 'Absent many days in a row', 'description' => 'To the client people who manage employees, when someone has been absent for the set number of working days in a row.'],
    ],
    'started' => 'started :time',
    'since' => ':days working days, since :date',
];
