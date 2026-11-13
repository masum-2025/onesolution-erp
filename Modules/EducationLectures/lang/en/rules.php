<?php

// Rule labels, key = part after "education_lectures.".
return [
    'approval_required' => [
        'label' => 'Lectures need approval',
        'description' => 'On: a teacher\'s lecture waits until someone who manages lectures approves it. Off: it is shown as soon as the teacher publishes it.',
    ],
    'max_file_kb' => [
        'label' => 'Largest lecture file (KB)',
        'description' => 'Each file of a lecture may be at most this big.',
    ],
    'max_files' => [
        'label' => 'Files per lecture',
        'description' => 'How many files one lecture may have. 0: no files.',
    ],
    'video_hosts' => [
        'label' => 'Video sites allowed',
        'description' => 'A lecture\'s video link must be on one of these sites. None: no video links.',
    ],
    'notify_on_publish' => [
        'label' => 'Tell families of new lectures',
        'description' => 'Students and guardians with a login get a mail when a lecture of their section is published.',
    ],
    'quiet_days' => [
        'label' => 'Days before a subject counts as quiet',
        'description' => 'The education home names subjects with no lecture for this many days.',
    ],
    'late_submission_allowed' => [
        'label' => 'Take late homework',
        'description' => 'On: an answer sent after the last day is taken and marked late. Off: it is refused.',
    ],
    'notify_homework' => [
        'label' => 'Tell families about homework',
        'description' => 'Students and guardians with a login get a mail when homework is given and when it is checked.',
    ],
    'live_class_hosts' => [
        'label' => 'Meeting sites for live classes',
        'description' => 'A live class link must be on one of these sites. Teachers copy the link from the site; no account is linked here.',
    ],
    'join_opens_minutes' => [
        'label' => 'Minutes before a live class the link opens',
        'description' => 'Students see the link and passcode this many minutes before the class starts, until it ends.',
    ],
    'notify_live_classes' => [
        'label' => 'Tell families about live classes',
        'description' => 'Students and guardians with a login get a mail when a live class is scheduled for their section.',
    ],
    'categories' => [
        'lectures' => 'Lectures',
        'files' => 'Files and videos',
        'homework' => 'Homework',
        'live_classes' => 'Live classes',
    ],
];
