<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

use Modules\LessonPlans\Dashboard\BehindSchedule;
use Modules\LessonPlans\Offline\TopicDoneSync;

return [
    'key' => 'lesson_plans',
    'name' => 'lesson_plans::module.name',
    'description' => 'lesson_plans::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Sessions, classes, sections, subjects, who teaches what and the students come from Education (its AcademicDirectory).
    // Lectures are optional: when on, a taught topic can link to a lecture or homework (their Classwork service).
    'requires' => ['education'],
    'sectors' => ['school', 'college', 'university', 'madrasa', 'coaching'],
    'plans' => ['*'],
    // view: syllabi, plans and progress; plan: days and taught ticks for the subjects one teaches
    // (and their syllabus by rule); manage: every class, section and subject.
    'permissions' => ['lesson_plans.view', 'lesson_plans.plan', 'lesson_plans.manage'],
    'rules' => [
        [
            'key' => 'lesson_plans.behind_days',
            'type' => 'integer',
            // A topic not taught this many days after its planned end is "behind".
            'schema' => ['minimum' => 0, 'maximum' => 60],
            'default' => 3,
            'label' => 'lesson_plans::rules.behind_days.label',
            'description' => 'lesson_plans::rules.behind_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'progress',
            'sort_order' => 10,
        ],
        [
            'key' => 'lesson_plans.share_with_families',
            'type' => 'boolean',
            // Students and guardians see in the portal what was taught (no planned days or notes).
            'default' => true,
            'label' => 'lesson_plans::rules.share_with_families.label',
            'description' => 'lesson_plans::rules.share_with_families.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'portal',
            'sort_order' => 20,
        ],
        [
            'key' => 'lesson_plans.teacher_edits_syllabus',
            'type' => 'boolean',
            // On: a teacher writes the syllabus of a subject they teach in that class. Off: only who manages.
            'default' => true,
            'label' => 'lesson_plans::rules.teacher_edits_syllabus.label',
            'description' => 'lesson_plans::rules.teacher_edits_syllabus.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'syllabus',
            'sort_order' => 30,
        ],
        [
            'key' => 'lesson_plans.max_file_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 51200],
            'default' => 10240,
            'label' => 'lesson_plans::rules.max_file_kb.label',
            'description' => 'lesson_plans::rules.max_file_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'syllabus',
            'sort_order' => 40,
        ],
    ],
    'menu' => [
        [
            'key' => 'lesson_plans',
            'label' => 'lesson_plans::module.menu',
            'route' => '/lesson-plans',
            'icon' => 'book',
            'order' => 8,
            'section' => 'education',
            'group' => 'education.classes',
            'dashboard' => false,
            'children' => [
                ['key' => 'plan', 'label' => 'lesson_plans::module.menu_plan', 'route' => '/lesson-plans', 'permission' => 'lesson_plans.view'],
                ['key' => 'syllabus', 'label' => 'lesson_plans::module.menu_syllabus', 'route' => '/lesson-plans/syllabus', 'permission' => 'lesson_plans.view'],
                ['key' => 'progress', 'label' => 'lesson_plans::module.menu_progress', 'route' => '/lesson-plans/progress', 'permission' => 'lesson_plans.view'],
            ],
        ],
    ],
    'quick_actions' => [],
    // Payloads carry ids only. No mail: a tick a day per section would be noise; families read the portal.
    'events' => ['lesson_plans.topic_covered'],
    'notifications' => [],
    // What was taught, from the student's record in the portal (by rule lesson_plans.share_with_families).
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'lesson_plans::module.portal_page', 'route' => '/portal/lesson-plans/{record}'],
    ],
    // Taught ticks made in class without a network.
    'sync_records' => [TopicDoneSync::class],
    'attention' => [BehindSchedule::class],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
