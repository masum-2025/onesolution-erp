<?php

// Calendar messages and errors.
return [
    'event_deleted' => 'Event deleted.',
    'holiday_added' => 'Holiday added.',
    'holiday_removed' => 'Holiday removed.',
    'imported' => '{0} Nothing new to add: those days are already there.|{1} :n holiday added.|[2,*] :n holidays added.',
    'validation' => [
        'unit' => 'Pick a campus of this place.',
        'levels' => 'Pick classes of this institution.',
        'too_long' => 'Keep one entry to :days days or fewer.',
        'end_time' => 'The end time must be after the start time.',
        'picture_size' => 'The picture is too big. Keep it under :max MB.',
        'unknown_day' => 'That day is not in this year\'s list.',
    ],
    'errors' => [
        'not_company_unit' => 'Open a company or one of its campuses: a group has no calendar of its own.',
        'event_not_found' => 'That event does not exist here.',
        'holiday_not_found' => 'That holiday does not exist here.',
        'student_not_found' => 'No student is linked to your login here, or they are not in a section yet. Ask the school.',
        'version_conflict' => 'Someone changed this a moment ago. It is fresh now; make your change again.',
        'holidays_off' => 'Turn on the module that keeps these holidays first (Student attendance for students, Attendance for staff).',
        'span_too_long' => 'Show at most :days days at a time.',
        'no_public_list' => 'There is no public holiday list for :country in :year yet. Add the days by hand.',
        'bad_picture' => 'Use a JPG, PNG or WebP picture.',
    ],
];
