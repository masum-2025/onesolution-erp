<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

return [
    'key' => 'calendar',
    'name' => 'calendar::module.name',
    'description' => 'calendar::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Any sector. Students' holidays come from Student attendance, staff days off from Attendance,
    // exam days from Exams and class names from Education, each only while that module is on.
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['*'],
    // view: the calendar; manage: events; holidays: add and import holidays (with that module's own manage permission too).
    'permissions' => ['calendar.view', 'calendar.manage', 'calendar.holidays'],
    'rules' => [
        [
            'key' => 'calendar.extra_dates',
            'type' => 'multi_enum',
            // Dates shown next to the usual one: the Bangla calendar (Bangabda, Bangladesh's revised one) and/or the Hijri.
            'schema' => ['items' => ['enum' => ['bangla', 'hijri']]],
            'default' => ['bangla'],
            'label' => 'calendar::rules.extra_dates.label',
            'description' => 'calendar::rules.extra_dates.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'calendar',
            'sort_order' => 10,
        ],
        [
            'key' => 'calendar.website_holidays',
            'type' => 'boolean',
            // The website's calendar block (when it takes its days from here) also lists the whole institution's holidays.
            'default' => true,
            'label' => 'calendar::rules.website_holidays.label',
            'description' => 'calendar::rules.website_holidays.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'website',
            'sort_order' => 20,
        ],
        [
            'key' => 'calendar.max_picture_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 10240],
            'default' => 2048,
            'label' => 'calendar::rules.max_picture_kb.label',
            'description' => 'calendar::rules.max_picture_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'calendar',
            'sort_order' => 30,
        ],
    ],
    'menu' => [
        [
            'key' => 'calendar',
            'label' => 'calendar::module.menu',
            'route' => '/calendar',
            'icon' => 'calendar',
            'order' => 31,
            'section' => 'business',
            // In Education's menu where the sector fits; elsewhere its own entry.
            'group' => 'education.notices',
            'dashboard' => false,
            'children' => [
                ['key' => 'month', 'label' => 'calendar::module.menu_calendar', 'route' => '/calendar', 'permission' => 'calendar.view'],
                ['key' => 'holidays', 'label' => 'calendar::module.menu_holidays', 'route' => '/calendar/holidays', 'permission' => 'calendar.holidays'],
            ],
        ],
    ],
    'quick_actions' => [
        ['key' => 'event', 'label' => 'calendar::module.new_event', 'route' => '/calendar?new=1', 'permission' => 'calendar.manage', 'icon' => 'calendar'],
    ],
    'events' => [],
    'notifications' => [],
    // The child's calendar from the student's record in the portal.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'calendar::module.portal_page', 'route' => '/portal/calendar/{record}'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
