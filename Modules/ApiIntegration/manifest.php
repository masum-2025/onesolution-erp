<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; rules[] are declared in Phase 3.
*/

return [
    'key' => 'api_integration',
    'name' => 'api_integration::module.name',
    'description' => 'api_integration::module.description',
    'version' => '0.1.0',
    // No screens yet: shown as coming soon, not for sale. Remove this line when it is built.
    'status' => 'upcoming',
    'category' => 'platform',
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['*'],
    'permissions' => ['api_integration.manage'],
    'rules' => [],
    'menu' => [
        [
            'key' => 'api_integration',
            'label' => 'api_integration::module.menu',
            'route' => '/api_integration',
            'icon' => 'plug',
            'order' => 130,
        ],
    ],
    'events' => [],
    'is_core' => false,
    'requires_consent' => false,
    // Every module has a dashboard and a settings page; widgets and own setting
    // screens come with the module's business screens (its rules show already).
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
