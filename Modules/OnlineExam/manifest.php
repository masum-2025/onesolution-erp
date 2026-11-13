<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

return [
    'key' => 'online_exam',
    'name' => 'online_exam::module.name',
    'description' => 'online_exam::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Classes, sections, subjects, who teaches what and the students come from Education (its AcademicDirectory).
    // Exams is optional: when on, a test's marks can be sent into a paper part (its MarkEntry service).
    'requires' => ['education'],
    'sectors' => ['school', 'college', 'university', 'madrasa', 'coaching'],
    'plans' => ['*'],
    // view: read tests and results; write: questions and tests for subjects one teaches;
    // manage: every subject at the unit; mark: short answers and sending marks to an exam paper.
    'permissions' => ['online_exam.view', 'online_exam.write', 'online_exam.manage', 'online_exam.mark'],
    'rules' => [
        [
            'key' => 'online_exam.max_attempts_default',
            'type' => 'integer',
            // How many tries a new test allows a student (the test can change it).
            'schema' => ['minimum' => 1, 'maximum' => 10],
            'default' => 1,
            'label' => 'online_exam::rules.max_attempts_default.label',
            'description' => 'online_exam::rules.max_attempts_default.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'tests',
            'sort_order' => 10,
        ],
        [
            'key' => 'online_exam.default_minutes',
            'type' => 'integer',
            'schema' => ['minimum' => 5, 'maximum' => 300],
            'default' => 30,
            'label' => 'online_exam::rules.default_minutes.label',
            'description' => 'online_exam::rules.default_minutes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'tests',
            'sort_order' => 20,
        ],
        [
            'key' => 'online_exam.show_answers_after',
            'type' => 'enum',
            // When a student sees the right answers (the test can change it): never, after the test closes, or at once.
            'schema' => ['enum' => ['never', 'after_close', 'immediately']],
            'default' => 'after_close',
            'label' => 'online_exam::rules.show_answers_after.label',
            'description' => 'online_exam::rules.show_answers_after.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'results',
            'sort_order' => 30,
        ],
        [
            'key' => 'online_exam.grace_seconds',
            'type' => 'integer',
            // An answer that left the phone in time but arrived late on a weak network is still taken this long.
            'schema' => ['minimum' => 0, 'maximum' => 300],
            'default' => 30,
            'label' => 'online_exam::rules.grace_seconds.label',
            'description' => 'online_exam::rules.grace_seconds.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'tests',
            'sort_order' => 40,
        ],
        [
            'key' => 'online_exam.attempt_counts',
            'type' => 'enum',
            // Which try is the student's result when there are several (and what goes to an exam paper).
            'schema' => ['enum' => ['best', 'last', 'first']],
            'default' => 'best',
            'label' => 'online_exam::rules.attempt_counts.label',
            'description' => 'online_exam::rules.attempt_counts.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'results',
            'sort_order' => 50,
        ],
        [
            'key' => 'online_exam.results_to_guardians',
            'type' => 'boolean',
            'default' => true,
            'label' => 'online_exam::rules.results_to_guardians.label',
            'description' => 'online_exam::rules.results_to_guardians.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'results',
            'sort_order' => 60,
        ],
        [
            'key' => 'online_exam.notify_published',
            'type' => 'boolean',
            // Students and guardians with a login get a mail when a test is published for their section.
            'default' => true,
            'label' => 'online_exam::rules.notify_published.label',
            'description' => 'online_exam::rules.notify_published.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'tests',
            'sort_order' => 70,
        ],
        [
            'key' => 'online_exam.image_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 5120],
            'default' => 2048,
            'label' => 'online_exam::rules.image_max_kb.label',
            'description' => 'online_exam::rules.image_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'questions',
            'sort_order' => 80,
        ],
    ],
    'menu' => [
        [
            'key' => 'online_exam',
            'label' => 'online_exam::module.menu',
            'route' => '/online-exams',
            'icon' => 'clipboard',
            'order' => 9,
            'section' => 'education',
            'group' => 'education.exams',
            'dashboard' => false,
            'children' => [
                ['key' => 'tests', 'label' => 'online_exam::module.menu_tests', 'route' => '/online-exams', 'permission' => 'online_exam.view'],
                ['key' => 'questions', 'label' => 'online_exam::module.menu_questions', 'route' => '/online-exams/questions', 'permission' => 'online_exam.view'],
                ['key' => 'instructions', 'label' => 'online_exam::module.menu_instructions', 'route' => '/online-exams/instructions', 'permission' => 'online_exam.view'],
            ],
        ],
    ],
    'quick_actions' => [
        ['key' => 'test', 'label' => 'online_exam::module.new_test', 'route' => '/online-exams?new=1', 'permission' => 'online_exam.write', 'icon' => 'clipboard'],
    ],
    // Payloads carry ids only.
    'events' => ['online_exam.published', 'online_exam.attempt_finished', 'online_exam.result_ready'],
    // Mail only: a test a week per section would be many paid SMS.
    'notifications' => [
        'online_exam.published' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'subject', 'title', 'opens', 'closes', 'link'],
            'audience' => 'person',
            'path' => '/portal/online-exams',
        ],
        'online_exam.result_ready' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'student', 'subject', 'title', 'score', 'link'],
            'audience' => 'person',
            'path' => '/portal/online-exams',
        ],
    ],
    // A student takes tests (and a guardian sees the child's results) from the student's record in the portal.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'online_exam::module.portal_page', 'route' => '/portal/online-exams/{record}'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
