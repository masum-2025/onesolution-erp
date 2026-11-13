<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

return [
    'key' => 'timetable',
    'name' => 'timetable::module.name',
    'description' => 'timetable::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Sections, subjects, who teaches what and the teachers come from Education (its AcademicDirectory).
    'requires' => ['education'],
    'sectors' => ['school', 'college', 'university', 'madrasa', 'coaching'],
    'plans' => ['*'],
    'permissions' => ['timetable.view', 'timetable.manage'],
    'rules' => [
        [
            'key' => 'timetable.working_days',
            'type' => 'multi_enum',
            'schema' => ['items' => ['enum' => ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri']], 'minItems' => 1],
            // Days a routine has classes (country values in database/seeders/data/rule-values.php).
            'default' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'label' => 'timetable::rules.working_days.label',
            'description' => 'timetable::rules.working_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'country_specific' => true,
            'category' => 'week',
            'sort_order' => 10,
        ],
        [
            'key' => 'timetable.default_period_minutes',
            'type' => 'integer',
            'schema' => ['minimum' => 10, 'maximum' => 180],
            // A new period without an end time lasts this long.
            'default' => 45,
            'label' => 'timetable::rules.default_period_minutes.label',
            'description' => 'timetable::rules.default_period_minutes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'week',
            'sort_order' => 20,
        ],
        [
            'key' => 'timetable.max_periods_per_teacher_day',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 20],
            // 0: no limit.
            'default' => 6,
            'label' => 'timetable::rules.max_periods_per_teacher_day.label',
            'description' => 'timetable::rules.max_periods_per_teacher_day.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'clashes',
            'sort_order' => 30,
        ],
        [
            'key' => 'timetable.allow_teacher_double_booking',
            'type' => 'boolean',
            // On: a teacher may take two sections at once (a combined class).
            'default' => false,
            'label' => 'timetable::rules.allow_teacher_double_booking.label',
            'description' => 'timetable::rules.allow_teacher_double_booking.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'clashes',
            'sort_order' => 40,
        ],
        [
            'key' => 'timetable.allow_room_double_booking',
            'type' => 'boolean',
            // On: two sections may share a room at once (a hall).
            'default' => false,
            'label' => 'timetable::rules.allow_room_double_booking.label',
            'description' => 'timetable::rules.allow_room_double_booking.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'clashes',
            'sort_order' => 50,
        ],
    ],
    'menu' => [
        [
            'key' => 'timetable',
            'label' => 'timetable::module.menu',
            'route' => '/timetable',
            'icon' => 'calendar-clock',
            'order' => 7,
            'section' => 'education',
            'group' => 'education.classes',
            'dashboard' => false,
            'children' => [
                // Daily use first; bells and rooms are set up once.
                ['key' => 'routine', 'label' => 'timetable::module.menu_routine', 'route' => '/timetable', 'permission' => 'timetable.view'],
                ['key' => 'mine', 'label' => 'timetable::module.menu_mine', 'route' => '/timetable/mine', 'permission' => 'timetable.view'],
                ['key' => 'clashes', 'label' => 'timetable::module.menu_clashes', 'route' => '/timetable/clashes', 'permission' => 'timetable.manage'],
                ['key' => 'bells', 'label' => 'timetable::module.menu_bells', 'route' => '/timetable/bells', 'permission' => 'timetable.manage'],
                ['key' => 'rooms', 'label' => 'timetable::module.menu_rooms', 'route' => '/timetable/rooms', 'permission' => 'timetable.manage'],
            ],
        ],
    ],
    // Payloads carry ids only (Notices will tell families of a new routine).
    'events' => ['timetable.published'],
    // A student's (or their child's) routine from their record in the portal.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'timetable::module.portal_page', 'route' => '/portal/timetable/{record}'],
    ],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
