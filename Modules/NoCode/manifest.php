<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| The apps themselves are data (published blueprints), never code.
*/

return [
    'key' => 'nocode',
    'name' => 'nocode::module.name',
    'description' => 'nocode::module.description',
    'version' => '1.0.0',
    'category' => 'platform',
    'requires' => [],
    'sectors' => ['*'],
    // Sold with the larger plans and as an add-on (addon.sellable, a price set by the partner).
    'plans' => ['business', 'enterprise'],
    'addon' => ['sellable' => true],
    'permissions' => ['nocode.view', 'nocode.manage'],
    'rules' => [],
    'menu' => [
        [
            'key' => 'nocode',
            'label' => 'nocode::module.menu',
            'route' => '/no-code',
            'icon' => 'package',
            'order' => 90,
            'section' => 'business',
            'dashboard' => false,
            'children' => [
                ['key' => 'apps', 'label' => 'nocode::module.menu_apps', 'route' => '/no-code', 'permission' => 'nocode.view'],
            ],
        ],
    ],
    // Payloads carry ids, keys and versions only.
    'events' => ['nocode.app_installed', 'nocode.app_upgraded', 'nocode.record_posted'],
    // VB-5d-3: an app's notify automation (the app's own wording in {{ message }}).
    'notifications' => [
        'nocode.automation' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'app', 'record', 'message', 'link'],
            'audience' => 'client',
            'path' => '/no-code',
        ],
    ],
    'portal_pages' => [],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
