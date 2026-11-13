<?php

// Rule labels, key = part after "timetable.".
return [
    'working_days' => [
        'label' => 'Days with classes',
        'description' => 'The days a routine has classes. A class cannot be put on any other day.',
    ],
    'default_period_minutes' => [
        'label' => 'Period length (minutes)',
        'description' => 'A new period with no end time lasts this long.',
    ],
    'max_periods_per_teacher_day' => [
        'label' => 'Most classes for a teacher in a day',
        'description' => 'A teacher cannot get more classes than this on one day. 0: no limit.',
    ],
    'allow_teacher_double_booking' => [
        'label' => 'A teacher may take two classes at once',
        'description' => 'On: a teacher may teach two sections at the same time (a combined class). Off: the routine refuses it.',
    ],
    'allow_room_double_booking' => [
        'label' => 'A room may hold two classes at once',
        'description' => 'On: two sections may share a room at the same time (a hall). Off: the routine refuses it.',
    ],
    'categories' => [
        'week' => 'Week and periods',
        'clashes' => 'Clash checks',
    ],
];
