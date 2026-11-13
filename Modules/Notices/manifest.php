<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

return [
    'key' => 'notices',
    'name' => 'notices::module.name',
    'description' => 'notices::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Every sector: staff and roles always; classes, sections, students and guardians where Education is on.
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['*'],
    'permissions' => ['notices.view', 'notices.send', 'notices.send_all', 'notices.templates'],
    'rules' => [
        [
            'key' => 'notices.sms_daily_limit',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 1000000],
            // SMS an institution may send in one local day; 0: no limit.
            'default' => 500,
            'label' => 'notices::rules.sms_daily_limit.label',
            'description' => 'notices::rules.sms_daily_limit.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'sms',
            'sort_order' => 10,
        ],
        [
            'key' => 'notices.sms_price_minor',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 100000],
            // Price of one SMS part in the company's currency (minor units), for the estimate before sending; 0: not shown.
            'default' => 0,
            'label' => 'notices::rules.sms_price_minor.label',
            'description' => 'notices::rules.sms_price_minor.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'country_specific' => true,
            'category' => 'sms',
            'sort_order' => 20,
        ],
        [
            'key' => 'notices.quiet_hours',
            'type' => 'json',
            // No SMS between these local times: a notice sent then waits until the quiet hours end.
            'schema' => [
                'type' => 'object', 'required' => ['enabled', 'from', 'to'], 'additionalProperties' => false,
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'from' => ['type' => 'string', 'pattern' => '^([01][0-9]|2[0-3]):[0-5][0-9]$'],
                    'to' => ['type' => 'string', 'pattern' => '^([01][0-9]|2[0-3]):[0-5][0-9]$'],
                ],
            ],
            'default' => ['enabled' => true, 'from' => '21:00', 'to' => '08:00'],
            'label' => 'notices::rules.quiet_hours.label',
            'description' => 'notices::rules.quiet_hours.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'sms',
            'sort_order' => 30,
        ],
    ],
    'menu' => [
        [
            'key' => 'notices',
            'label' => 'notices::module.menu',
            'route' => '/notices',
            'icon' => 'megaphone',
            'order' => 30,
            'section' => 'business',
            // In Education's menu where the sector fits; elsewhere its own entry.
            'group' => 'education.notices',
            'dashboard' => false,
            'children' => [
                ['key' => 'board', 'label' => 'notices::module.menu_board', 'route' => '/notices/board'],
                ['key' => 'sent', 'label' => 'notices::module.menu_sent', 'route' => '/notices', 'permission' => 'notices.send'],
                ['key' => 'templates', 'label' => 'notices::module.menu_templates', 'route' => '/notices/templates', 'permission' => 'notices.templates'],
            ],
        ],
    ],
    // Payloads carry ids only (EduWebsite puts "show on website" notices on the site's notice board).
    'events' => ['notices.sent'],
    'notifications' => [
        // The sender's own words (title and body), so partners do not reword it.
        'notices.notice' => ['channels' => ['mail', 'sms'], 'placeholders' => ['product', 'organization', 'title', 'body', 'link'], 'audience' => 'person', 'path' => '/notices/board', 'editable' => false],
    ],
    'portal_pages' => [],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
