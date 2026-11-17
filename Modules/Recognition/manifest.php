<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

return [
    'key' => 'recognition',
    'name' => 'recognition::module.name',
    'description' => 'recognition::module.description',
    'version' => '1.0.0',
    'category' => 'people',
    // Any sector. Staff come from HRM and students from Education, each only while that module is on;
    // anyone else by a name typed here. The wall of fame shows on the website through Edu website.
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['*'],
    // view: awards and the award report; manage: award types and giving awards; approve: decide someone else's cash award.
    'permissions' => ['recognition.view', 'recognition.manage', 'recognition.approve'],
    'rules' => [
        [
            'key' => 'recognition.approval_amount',
            'type' => 'integer',
            // Money in minor units of the company's currency (0 = every cash award needs a second person).
            'schema' => ['minimum' => 0, 'maximum' => 100000000000],
            'default' => 0,
            'label' => 'recognition::rules.approval_amount.label',
            'description' => 'recognition::rules.approval_amount.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'recognition',
            'sort_order' => 10,
        ],
        [
            'key' => 'recognition.web_needs_consent',
            'type' => 'boolean',
            // A name and award go on the public website only after the person (or a student's guardian) agreed.
            'default' => true,
            'label' => 'recognition::rules.web_needs_consent.label',
            'description' => 'recognition::rules.web_needs_consent.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'website',
            'sort_order' => 20,
        ],
        [
            'key' => 'recognition.portal_shows_awards',
            'type' => 'boolean',
            'default' => true,
            'label' => 'recognition::rules.portal_shows_awards.label',
            'description' => 'recognition::rules.portal_shows_awards.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'recognition',
            'sort_order' => 30,
        ],
    ],
    'menu' => [
        [
            'key' => 'recognition',
            'label' => 'recognition::module.menu',
            'route' => '/recognition',
            'icon' => 'award',
            'order' => 46,
            'section' => 'people',
            // In Education's "Students" group where the sector fits; elsewhere its own entry.
            'group' => 'education.students',
            'dashboard' => false,
            'children' => [
                ['key' => 'awards', 'label' => 'recognition::module.menu_awards', 'route' => '/recognition', 'permission' => 'recognition.view'],
                ['key' => 'types', 'label' => 'recognition::module.menu_types', 'route' => '/recognition/types', 'permission' => 'recognition.manage'],
            ],
        ],
    ],
    'quick_actions' => [
        ['key' => 'award', 'label' => 'recognition::module.new_award', 'route' => '/recognition?new=1', 'permission' => 'recognition.manage', 'icon' => 'award'],
    ],
    'reports' => [
        ['key' => 'awards', 'label' => 'recognition::module.report_awards', 'description' => 'recognition::module.report_awards_text', 'route' => '/recognition?view=report', 'permission' => 'recognition.view'],
    ],
    // Payloads carry ids only.
    'events' => ['recognition.award_approved'],
    'notifications' => [],
    // A student's (or the child's) awards from the student's record, and an employee's own.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'recognition::module.portal_page', 'route' => '/portal/awards/{record}'],
        ['subject' => 'hrm.employee', 'label' => 'recognition::module.portal_page', 'route' => '/portal/awards'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
