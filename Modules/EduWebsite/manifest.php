<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules (Rules::get('edu_website.*')).
*/

use Modules\EduWebsite\Dashboard\EnquiriesWaiting;
use Modules\EduWebsite\Dashboard\NoticesThisMonth;
use Modules\EduWebsite\Dashboard\UnpublishedChanges;
use Modules\EduWebsite\Services\BlockTypes;
use Modules\EduWebsite\Services\Sites;

return [
    'key' => 'edu_website',
    'name' => 'edu_website::module.name',
    'description' => 'edu_website::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Programs come from Education; attendance numbers from Attendance and
    // StudentAttendance when they are on (not required).
    'requires' => ['education'],
    'sectors' => ['school', 'college', 'university', 'madrasa', 'coaching'],
    'plans' => ['*'],
    'permissions' => [
        // See the website's settings, pages, notices and files.
        'edu_website.view',
        // Change pages, blocks, notices, pictures and files (the draft).
        'edu_website.manage',
        // Start the website, change its address, publish, take it offline.
        'edu_website.publish',
        // See and handle admission enquiries from the website (names and numbers), and download them.
        'edu_website.enquiries',
    ],
    'rules' => [
        [
            // Templates offered (school, minimal, premium, campus, madrasa: Sites::TEMPLATES); a level above turns some off
            // (the allowed list) for everyone below. Manifests are cached by file time: change this file with the list.
            'key' => 'edu_website.templates',
            'type' => 'multi_enum',
            'schema' => ['items' => ['enum' => Sites::TEMPLATES], 'minItems' => 1],
            'default' => Sites::TEMPLATES,
            'label' => 'edu_website::rules.templates.label',
            'description' => 'edu_website::rules.templates.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'website',
            'sort_order' => 10,
        ],
        [
            'key' => 'edu_website.max_pages',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 200],
            'default' => 12,
            'label' => 'edu_website::rules.max_pages.label',
            'description' => 'edu_website::rules.max_pages.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'website',
            'sort_order' => 20,
        ],
        [
            'key' => 'edu_website.max_media_mb',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 50],
            'default' => 5,
            'label' => 'edu_website::rules.max_media_mb.label',
            'description' => 'edu_website::rules.max_media_mb.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'website',
            'sort_order' => 30,
        ],
        [
            // The template a new website starts with (per sector: sector-packages.php); any offered one can be chosen.
            'key' => 'edu_website.default_template',
            'type' => 'enum',
            'schema' => ['enum' => Sites::TEMPLATES],
            'default' => 'school',
            'label' => 'edu_website::rules.default_template.label',
            'description' => 'edu_website::rules.default_template.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'website',
            'sort_order' => 15,
        ],
        [
            // The blocks of a new website's home page, in order (per sector).
            'key' => 'edu_website.starter_blocks',
            'type' => 'multi_enum',
            'schema' => ['items' => ['enum' => BlockTypes::TYPES], 'minItems' => 1],
            'default' => ['hero', 'notices', 'contact'],
            'label' => 'edu_website::rules.starter_blocks.label',
            'description' => 'edu_website::rules.starter_blocks.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'website',
            'sort_order' => 16,
        ],
        [
            // The website on the school's own domain (www.abcschool.edu.bd), proven by DNS; per plan or partner.
            'key' => 'edu_website.own_domain',
            'type' => 'boolean',
            'default' => false,
            'label' => 'edu_website::rules.own_domain.label',
            'description' => 'edu_website::rules.own_domain.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'website',
            'sort_order' => 40,
        ],
        [
            // Admission enquiries (names, numbers) are removed after this many days.
            'key' => 'edu_website.enquiry_retention_days',
            'type' => 'integer',
            'schema' => ['minimum' => 30, 'maximum' => 1095],
            'default' => 180,
            'label' => 'edu_website::rules.enquiry_retention_days.label',
            'description' => 'edu_website::rules.enquiry_retention_days.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'website',
            'sort_order' => 50,
        ],
        [
            // Enquiries one mobile number may send a day (against spam).
            'key' => 'edu_website.enquiry_per_phone_day',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 20],
            'default' => 3,
            'label' => 'edu_website::rules.enquiry_per_phone_day.label',
            'description' => 'edu_website::rules.enquiry_per_phone_day.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'website',
            'sort_order' => 60,
        ],
        [
            // A mail to the people who handle enquiries when one comes (no names or numbers in it).
            'key' => 'edu_website.enquiry_notify_email',
            'type' => 'boolean',
            'default' => true,
            'label' => 'edu_website::rules.enquiry_notify_email.label',
            'description' => 'edu_website::rules.enquiry_notify_email.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'website',
            'sort_order' => 70,
        ],
    ],
    'menu' => [
        [
            'key' => 'website',
            'label' => 'edu_website::module.menu',
            'route' => '/website',
            'icon' => 'globe',
            'order' => 40,
            'section' => 'education',
            'group' => 'education.website',
            // Its home is the "Overview" line (the site at a glance); the notices count shows on the main dashboard.
            'dashboard' => false,
            'children' => [
                ['key' => 'overview', 'label' => 'edu_website::module.menu_overview', 'route' => '/website', 'permission' => 'edu_website.view'],
                // Daily work first (notices, enquiries); pages and pictures change less often.
                ['key' => 'notices', 'label' => 'edu_website::module.menu_notices', 'route' => '/website/notices', 'permission' => 'edu_website.view'],
                ['key' => 'enquiries', 'label' => 'edu_website::module.menu_enquiries', 'route' => '/website/enquiries', 'permission' => 'edu_website.enquiries', 'group' => 'education.admission'],
                ['key' => 'pages', 'label' => 'edu_website::module.menu_pages', 'route' => '/website/pages', 'permission' => 'edu_website.view'],
                ['key' => 'media', 'label' => 'edu_website::module.menu_media', 'route' => '/website/media', 'permission' => 'edu_website.view'],
            ],
        ],
    ],
    // The header "New" menu: a notice on the website from anywhere.
    'quick_actions' => [
        ['key' => 'notice', 'label' => 'edu_website::module.new_notice', 'route' => '/website/notices?new=1', 'permission' => 'edu_website.manage', 'icon' => 'globe'],
    ],
    'events' => [],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'notices', 'label' => 'edu_website::dashboard.notices', 'type' => 'stat', 'provider' => NoticesThisMonth::class, 'permission' => 'edu_website.view', 'overview' => true],
        ['key' => 'enquiries', 'label' => 'edu_website::dashboard.enquiries', 'type' => 'stat', 'provider' => EnquiriesWaiting::class, 'permission' => 'edu_website.enquiries', 'overview' => true],
    ]],
    'attention' => [UnpublishedChanges::class, EnquiriesWaiting::class],
    'notifications' => [
        // To the people who handle enquiries; the class only (names and numbers stay in the app).
        'edu_website.enquiry_received' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'level', 'link'],
            'audience' => 'client',
            'path' => '/website/enquiries',
        ],
    ],
    'settings' => ['pages' => [
        ['key' => 'settings', 'label' => 'edu_website::module.menu_settings', 'route' => '/website/settings', 'permission' => 'edu_website.view'],
    ]],
];
