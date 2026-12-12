<?php

return [
    'late_grace_minutes' => [
        'label' => 'Late grace period (minutes)',
        'description' => 'Minutes after the start time before a check-in counts as late.',
    ],
    'weekend_days' => [
        'label' => 'Weekend days',
        'description' => 'Days of the week that are not working days.',
        'options' => [
            'sat' => 'Saturday',
            'sun' => 'Sunday',
            'mon' => 'Monday',
            'tue' => 'Tuesday',
            'wed' => 'Wednesday',
            'thu' => 'Thursday',
            'fri' => 'Friday',
        ],
    ],
    'half_day_after_minutes' => [
        'label' => 'Half day after (minutes late)',
        'description' => 'A check-in this many minutes late counts as a half day.',
    ],
    'early_leave_grace_minutes' => [
        'label' => 'Leaving early allowed (minutes)',
        'description' => 'Leaving up to this many minutes before the shift ends is not counted as leaving early.',
    ],
    'absent_alert_days' => [
        'label' => 'Tell HR after this many absent days in a row',
        'description' => 'Working days absent in a row (weekends and holidays skipped) before HR gets a message. 0 = never.',
    ],
    'geo_fence_required' => [
        'label' => 'Location check required',
        'description' => 'Check-in is only allowed inside the workplace area.',
    ],

    'overtime_min_minutes' => [
        'label' => 'Over time counts from (minutes)',
        'description' => 'Minutes worked beyond the shift count as over time only from this many on.',
    ],
    'self_punch' => [
        'label' => 'Employees check in themselves',
        'description' => 'Employees whose login is linked to them may check in and out from their own screen.',
    ],
    'checkout_open_minutes' => [
        'label' => 'Check-out opens (minutes)',
        'description' => 'With a shift: this many minutes before it ends the button turns to Check out; until then it offers a break (leaving early stays possible). Without a shift: this many minutes after the check-in. 0: when the shift ends (at once without a shift).',
    ],
    'early_punch_minutes' => [
        'label' => 'Earliest check-in before the shift (minutes)',
        'description' => 'A punch this many minutes before the shift starts still counts for that shift; until the same time the next day.',
    ],
    'correction_max_days' => [
        'label' => 'Days back a correction may be asked',
        'description' => 'How many days back a forgotten or wrong punch may still be fixed.',
    ],
    'geo_radius_m' => [
        'label' => 'Workplace radius (metres)',
        'description' => 'How far from a workplace\'s point a check-in still counts, for new workplaces.',
    ],
    'geo_max_accuracy_m' => [
        'label' => 'Least accuracy of a phone\'s location (metres)',
        'description' => 'A location the phone is less sure of than this is refused.',
    ],
    'location_retention_days' => [
        'label' => 'Days a check-in\'s location is kept',
        'description' => 'After this many days the point is forgotten; the distance to the workplace stays.',
    ],
    'offline_max_age_hours' => [
        'label' => 'Hours an offline check-in still counts',
        'description' => 'A check-in kept on a phone offline for longer than this is refused when it arrives.',
    ],
    'device_import_max_rows' => [
        'label' => 'Lines per machine file',
        'description' => 'The most lines one attendance machine file may bring in.',
    ],
    'device_import_max_kb' => [
        'label' => 'Machine file size (KB)',
        'description' => 'The largest attendance machine file accepted.',
    ],
    'mode' => [
        'label' => 'Attendance type',
        'description' => 'Shift: people check in and out against their shift. Timer: people clock in, take breaks and clock out, and the hours worked decide the day (nobody is late).',
    ],
    'timer_full_day_minutes' => [
        'label' => 'Full day on the timer (minutes)',
        'description' => 'Minutes worked that make a full day. More is over time.',
    ],
    'timer_half_day_minutes' => [
        'label' => 'Half day on the timer (minutes)',
        'description' => 'Minutes worked that make a half day. Less counts as absent.',
    ],
    'timer_max_minutes' => [
        'label' => 'Stop a forgotten timer after (minutes)',
        'description' => 'A timer still running after this long stops by itself. Its time counts only after a supervisor says when the work ended.',
    ],
    'timer_break_max_minutes' => [
        'label' => 'Longest break on the timer (minutes)',
        'description' => 'When the breaks of one timer are longer in total, a supervisor is asked to look.',
    ],
    'timer_record_location' => [
        'label' => 'Note the place on the timer',
        'description' => 'Keeps where the phone was when clocking in and out, for supervisors. It never stops anyone from clocking in, and is forgotten after the location days.',
    ],
    'categories' => [
        'timer' => 'Timer',
        'corrections' => 'Corrections',
        'devices' => 'Attendance machines',
        'calendar' => 'Calendar',
        'check_in' => 'Check-in',
        'lateness' => 'Lateness',
        'absence' => 'Absence',
    ],
];
