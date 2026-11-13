<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

use Modules\EducationLectures\Dashboard\HomeworkToCheck;
use Modules\EducationLectures\Dashboard\LectureWidgets;
use Modules\EducationLectures\Dashboard\QuietSubjects;
use Modules\EducationLectures\Offline\HomeworkCheckSync;
use Modules\EducationLectures\Offline\LiveAttendanceSync;

return [
    'key' => 'education_lectures',
    'name' => 'education_lectures::module.name',
    'description' => 'education_lectures::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Sections, subjects, who teaches what and the students come from Education (its AcademicDirectory).
    'requires' => ['education'],
    'sectors' => ['school', 'college', 'university', 'madrasa', 'coaching'],
    'plans' => ['*'],
    'permissions' => ['education_lectures.view', 'education_lectures.post', 'education_lectures.manage'],
    'rules' => [
        [
            'key' => 'education_lectures.approval_required',
            'type' => 'boolean',
            // A teacher's lecture waits for someone who manages lectures before students see it.
            'default' => false,
            'label' => 'education_lectures::rules.approval_required.label',
            'description' => 'education_lectures::rules.approval_required.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'lectures',
            'sort_order' => 10,
        ],
        [
            'key' => 'education_lectures.max_file_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 51200],
            'default' => 10240,
            'label' => 'education_lectures::rules.max_file_kb.label',
            'description' => 'education_lectures::rules.max_file_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 20,
        ],
        [
            'key' => 'education_lectures.max_files',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 20],
            'default' => 5,
            'label' => 'education_lectures::rules.max_files.label',
            'description' => 'education_lectures::rules.max_files.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 30,
        ],
        [
            'key' => 'education_lectures.video_hosts',
            'type' => 'multi_enum',
            // Where a lecture's video may be (empty: no video links).
            'schema' => ['items' => ['enum' => ['youtube', 'google_drive', 'vimeo', 'facebook']]],
            'default' => ['youtube', 'google_drive'],
            'label' => 'education_lectures::rules.video_hosts.label',
            'description' => 'education_lectures::rules.video_hosts.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 40,
        ],
        [
            'key' => 'education_lectures.notify_on_publish',
            'type' => 'boolean',
            // Students and guardians with a login get a mail when a lecture of their section is published.
            'default' => true,
            'label' => 'education_lectures::rules.notify_on_publish.label',
            'description' => 'education_lectures::rules.notify_on_publish.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'lectures',
            'sort_order' => 50,
        ],
        [
            'key' => 'education_lectures.quiet_days',
            'type' => 'integer',
            // The education home names subjects with no lecture for this many days.
            'schema' => ['minimum' => 1, 'maximum' => 90],
            'default' => 14,
            'label' => 'education_lectures::rules.quiet_days.label',
            'description' => 'education_lectures::rules.quiet_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'lectures',
            'sort_order' => 60,
        ],
        [
            'key' => 'education_lectures.late_submission_allowed',
            'type' => 'boolean',
            // On: an answer after the due day is taken and marked late. Off: it is refused.
            'default' => true,
            'label' => 'education_lectures::rules.late_submission_allowed.label',
            'description' => 'education_lectures::rules.late_submission_allowed.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'homework',
            'sort_order' => 70,
        ],
        [
            'key' => 'education_lectures.notify_homework',
            'type' => 'boolean',
            // Families with a login get a mail for new homework and when it is checked.
            'default' => true,
            'label' => 'education_lectures::rules.notify_homework.label',
            'description' => 'education_lectures::rules.notify_homework.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'homework',
            'sort_order' => 80,
        ],
        [
            'key' => 'education_lectures.live_class_hosts',
            'type' => 'multi_enum',
            // Meeting sites a live class link may be on (plain links; no vendor account).
            'schema' => ['items' => ['enum' => ['zoom', 'google_meet', 'jitsi', 'teams']]],
            'default' => ['zoom', 'google_meet', 'jitsi', 'teams'],
            'label' => 'education_lectures::rules.live_class_hosts.label',
            'description' => 'education_lectures::rules.live_class_hosts.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'live_classes',
            'sort_order' => 90,
        ],
        [
            'key' => 'education_lectures.join_opens_minutes',
            'type' => 'integer',
            // Students see the link this many minutes before the start, until the end.
            'schema' => ['minimum' => 0, 'maximum' => 120],
            'default' => 10,
            'label' => 'education_lectures::rules.join_opens_minutes.label',
            'description' => 'education_lectures::rules.join_opens_minutes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'live_classes',
            'sort_order' => 100,
        ],
        [
            'key' => 'education_lectures.notify_live_classes',
            'type' => 'boolean',
            'default' => true,
            'label' => 'education_lectures::rules.notify_live_classes.label',
            'description' => 'education_lectures::rules.notify_live_classes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'live_classes',
            'sort_order' => 110,
        ],
    ],
    'menu' => [
        [
            'key' => 'education_lectures',
            'label' => 'education_lectures::module.menu',
            'route' => '/lectures',
            'icon' => 'book',
            'order' => 9,
            'section' => 'education',
            'group' => 'education.lessons',
            // Its widgets are on the education home; the menu keeps only its settings.
            'dashboard' => false,
            'children' => [
                ['key' => 'lectures', 'label' => 'education_lectures::module.menu_lectures', 'route' => '/lectures', 'permission' => 'education_lectures.view'],
                ['key' => 'homework', 'label' => 'education_lectures::module.menu_homework', 'route' => '/homework', 'permission' => 'education_lectures.view'],
                ['key' => 'live_classes', 'label' => 'education_lectures::module.menu_live_classes', 'route' => '/live-classes', 'permission' => 'education_lectures.view'],
            ],
        ],
    ],
    'quick_actions' => [
        ['key' => 'lecture', 'label' => 'education_lectures::module.new_lecture', 'route' => '/lectures?new=1', 'permission' => 'education_lectures.post', 'icon' => 'book'],
        ['key' => 'homework', 'label' => 'education_lectures::module.new_homework', 'route' => '/homework?new=1', 'permission' => 'education_lectures.post', 'icon' => 'book'],
    ],
    // Payloads carry ids only.
    'events' => ['education_lectures.published', 'education_lectures.homework_given', 'education_lectures.homework_checked', 'education_lectures.live_class_scheduled'],
    // Mail only: a lecture a day for a whole section would be many paid SMS.
    'notifications' => [
        'education_lectures.published' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'subject', 'title', 'teacher', 'link'],
            'audience' => 'person',
            'path' => '/portal/lectures',
        ],
        'education_lectures.homework_given' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'subject', 'title', 'due', 'link'],
            'audience' => 'person',
            'path' => '/portal/homework',
        ],
        'education_lectures.homework_checked' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'subject', 'title', 'marks', 'link'],
            'audience' => 'person',
            'path' => '/portal/homework',
        ],
        'education_lectures.homework_redo' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'subject', 'title', 'link'],
            'audience' => 'person',
            'path' => '/portal/homework',
        ],
        'education_lectures.live_class_scheduled' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'subject', 'title', 'starts', 'link'],
            'audience' => 'person',
            'path' => '/portal/live-classes',
        ],
    ],
    // A student's (or their child's) lectures, homework and live classes from their record in the portal.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'education_lectures::module.portal_page', 'route' => '/portal/lectures/{record}'],
        ['subject' => 'education.student', 'label' => 'education_lectures::module.portal_homework', 'route' => '/portal/homework/{record}'],
        ['subject' => 'education.student', 'label' => 'education_lectures::module.portal_live_classes', 'route' => '/portal/live-classes/{record}'],
    ],
    // Checks and live-class attendance queued on a phone without a network.
    'sync_records' => [HomeworkCheckSync::class, LiveAttendanceSync::class],
    'attention' => [LectureWidgets::class, HomeworkToCheck::class],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'week', 'label' => 'education_lectures::dashboard.week', 'type' => 'stat', 'provider' => LectureWidgets::class, 'permission' => 'education_lectures.view'],
        ['key' => 'quiet', 'label' => 'education_lectures::dashboard.quiet', 'type' => 'list', 'provider' => QuietSubjects::class, 'permission' => 'education_lectures.view'],
    ]],
    'settings' => ['pages' => []],
];
