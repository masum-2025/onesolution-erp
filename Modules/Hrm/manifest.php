<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules (Rules::get('hrm.*')).
*/

use Modules\Hrm\Dashboard\ByDepartment;
use Modules\Hrm\Dashboard\ByPosition;
use Modules\Hrm\Dashboard\ExpiringDocuments;
use Modules\Hrm\Dashboard\Headcount;
use Modules\Hrm\Dashboard\Joiners;
use Modules\Hrm\Dashboard\OnProbation;
use Modules\Hrm\Dashboard\RecentChanges;
use Modules\Hrm\Portal\EmployeeSubjects;

return [
    'key' => 'hrm',
    'name' => 'hrm::module.name',
    'description' => 'hrm::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['*'],
    'permissions' => [
        'hrm.view',
        'hrm.manage',
        // Full national and tax ids (masked otherwise); every look is audited.
        'hrm.view_sensitive',
        // Notice and exit: ends someone's employment.
        'hrm.exit',
        // Extra employee fields: what the organization asks about everyone.
        'hrm.configure',
        // Download or print HRM pages (people's details; others only see them on screen).
        'hrm.export',
    ],
    'rules' => [
        [
            'key' => 'hrm.probation_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 365],
            'default' => 90,
            'label' => 'hrm::rules.probation_days.label',
            'description' => 'hrm::rules.probation_days.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company', 'branch'],
            'category' => 'employment',
            'sort_order' => 10,
        ],
        [
            'key' => 'hrm.notice_period_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 180],
            'default' => 30,
            'label' => 'hrm::rules.notice_period_days.label',
            'description' => 'hrm::rules.notice_period_days.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company', 'branch'],
            'country_specific' => true,
            'category' => 'employment',
            'sort_order' => 20,
        ],
        [
            'key' => 'hrm.employee_code_format',
            'type' => 'string',
            // Placeholders: {UNIT} {YYYY} {YY} {SEQ:n}
            'schema' => ['minLength' => 3, 'maxLength' => 50, 'pattern' => '^[A-Za-z0-9{}:_/-]+$'],
            'default' => 'EMP-{YYYY}-{SEQ:4}',
            'label' => 'hrm::rules.employee_code_format.label',
            'description' => 'hrm::rules.employee_code_format.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 30,
        ],
        [
            // Whether the hire form and the import may set a code by hand (else the format alone).
            'key' => 'hrm.employee_code_manual',
            'type' => 'boolean',
            'default' => true,
            'label' => 'hrm::rules.employee_code_manual.label',
            'description' => 'hrm::rules.employee_code_manual.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 31,
        ],
        [
            'key' => 'hrm.employment_types',
            'type' => 'multi_enum',
            'schema' => ['items' => ['enum' => ['permanent', 'contract', 'part_time', 'intern', 'daily_wage', 'consultant']], 'minItems' => 1],
            'default' => ['permanent', 'contract', 'part_time', 'intern', 'daily_wage'],
            'label' => 'hrm::rules.employment_types.label',
            'description' => 'hrm::rules.employment_types.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'country_specific' => true,
            'category' => 'employment',
            'sort_order' => 40,
        ],
        [
            'key' => 'hrm.national_id_kind',
            'type' => 'enum',
            'schema' => ['enum' => ['national_id', 'nid', 'iqama', 'passport', 'ssn']],
            'default' => 'national_id',
            'label' => 'hrm::rules.national_id_kind.label',
            'description' => 'hrm::rules.national_id_kind.description',
            'overridable_levels' => ['platform', 'partner'],
            'country_specific' => true,
            'category' => 'personal',
            'sort_order' => 50,
        ],
        [
            'key' => 'hrm.required_fields',
            'type' => 'multi_enum',
            'schema' => ['items' => ['enum' => ['date_of_birth', 'gender', 'phone', 'email', 'national_id', 'address', 'emergency_contact']]],
            'default' => ['phone'],
            'label' => 'hrm::rules.required_fields.label',
            'description' => 'hrm::rules.required_fields.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'country_specific' => true,
            'category' => 'personal',
            'sort_order' => 60,
        ],
        [
            'key' => 'hrm.document_types',
            'type' => 'multi_enum',
            'schema' => ['items' => ['enum' => ['national_id', 'certificate', 'contract', 'photo', 'cv', 'medical', 'other']], 'minItems' => 1],
            'default' => ['national_id', 'certificate', 'contract', 'photo', 'cv', 'other'],
            'label' => 'hrm::rules.document_types.label',
            'description' => 'hrm::rules.document_types.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'documents',
            'sort_order' => 70,
        ],
        [
            'key' => 'hrm.document_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 20480],
            'default' => 5120,
            'label' => 'hrm::rules.document_max_kb.label',
            'description' => 'hrm::rules.document_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'documents',
            'sort_order' => 80,
        ],
        [
            'key' => 'hrm.custom_fields_max',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 100],
            'default' => 20,
            'label' => 'hrm::rules.custom_fields_max.label',
            'description' => 'hrm::rules.custom_fields_max.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'personal',
            'sort_order' => 65,
        ],
        [
            'key' => 'hrm.import_max_rows',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 5000],
            'default' => 500,
            'label' => 'hrm::rules.import_max_rows.label',
            'description' => 'hrm::rules.import_max_rows.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'import',
            'sort_order' => 90,
        ],
        [
            'key' => 'hrm.import_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 10, 'maximum' => 10240],
            'default' => 1024,
            'label' => 'hrm::rules.import_max_kb.label',
            'description' => 'hrm::rules.import_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan'],
            'category' => 'import',
            'sort_order' => 100,
        ],
        [
            'key' => 'hrm.max_reporting_depth',
            'type' => 'integer',
            // Longest chain of managers above anyone (keeps the org chart a readable tree).
            'schema' => ['minimum' => 2, 'maximum' => 100],
            'default' => 20,
            'label' => 'hrm::rules.max_reporting_depth.label',
            'description' => 'hrm::rules.max_reporting_depth.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'structure',
            'sort_order' => 110,
        ],
        [
            'key' => 'hrm.document_expiry_alert_days',
            'type' => 'json',
            // Days before a document expires when HR is told (each once), e.g. [30, 7, 1].
            'schema' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 365], 'uniqueItems' => true, 'maxItems' => 5],
            'default' => [30, 7, 1],
            'label' => 'hrm::rules.document_expiry_alert_days.label',
            'description' => 'hrm::rules.document_expiry_alert_days.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'documents',
            'sort_order' => 75,
        ],
        [
            'key' => 'hrm.initial_password_days',
            'type' => 'integer',
            // Days a first password given to an employee works before they must ask HR again.
            'schema' => ['minimum' => 1, 'maximum' => 90],
            'default' => 7,
            'label' => 'hrm::rules.initial_password_days.label',
            'description' => 'hrm::rules.initial_password_days.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'logins',
            'sort_order' => 120,
        ],
    ],
    'menu' => [
        [
            'key' => 'hrm',
            'label' => 'hrm::module.menu',
            'route' => '/hrm',
            'icon' => 'users',
            'order' => 10,
            'section' => 'people',
            'children' => [
                ['key' => 'employees', 'label' => 'hrm::module.menu_employees', 'route' => '/hrm', 'permission' => 'hrm.view'],
                ['key' => 'departments', 'label' => 'hrm::module.menu_departments', 'route' => '/hrm/departments', 'permission' => 'hrm.view'],
                ['key' => 'positions', 'label' => 'hrm::module.menu_positions', 'route' => '/hrm/positions', 'permission' => 'hrm.view'],
                ['key' => 'org_chart', 'label' => 'hrm::module.menu_org_chart', 'route' => '/hrm/org-chart', 'permission' => 'hrm.view'],
                ['key' => 'fields', 'label' => 'hrm::module.menu_fields', 'route' => '/hrm/fields', 'permission' => 'hrm.configure'],
                ['key' => 'import', 'label' => 'hrm::module.menu_import', 'route' => '/hrm/import', 'permission' => 'hrm.manage'],
            ],
        ],
    ],
    // The module's dashboard; `overview` widgets also show on the main overview.
    'dashboard' => ['widgets' => [
        ['key' => 'headcount', 'label' => 'hrm::dashboard.headcount', 'type' => 'stat', 'provider' => Headcount::class, 'permission' => 'hrm.view', 'overview' => true],
        ['key' => 'joiners', 'label' => 'hrm::dashboard.joiners', 'type' => 'stat', 'provider' => Joiners::class, 'permission' => 'hrm.view', 'overview' => true],
        ['key' => 'probation', 'label' => 'hrm::dashboard.probation', 'type' => 'stat', 'provider' => OnProbation::class, 'permission' => 'hrm.view', 'overview' => true],
        ['key' => 'by_position', 'label' => 'hrm::dashboard.by_position', 'type' => 'bars', 'provider' => ByPosition::class, 'permission' => 'hrm.view', 'size' => 2],
        ['key' => 'by_department', 'label' => 'hrm::dashboard.by_department', 'type' => 'bars', 'provider' => ByDepartment::class, 'permission' => 'hrm.view', 'size' => 2],
        ['key' => 'recent', 'label' => 'hrm::dashboard.recent', 'type' => 'list', 'provider' => RecentChanges::class, 'permission' => 'hrm.view', 'size' => 1],
        ['key' => 'expiring', 'label' => 'hrm::dashboard.expiring', 'type' => 'list', 'provider' => ExpiringDocuments::class, 'permission' => 'hrm.view', 'overview' => true],
    ]],
    // Work waiting in the header bell: documents to renew (for people who manage employees).
    'attention' => [ExpiringDocuments::class],
    // Messages HRM sends (wording in hrm::notifications; partners may reword them).
    'notifications' => [
        'hrm.document_expiring' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'count', 'documents', 'link'],
            'audience' => 'client',
            'path' => '/m/hrm',
        ],
    ],
    // Setup screens shown on the module's settings page (next to its rules).
    'settings' => ['pages' => [
        ['key' => 'departments', 'label' => 'hrm::module.menu_departments', 'route' => '/hrm/departments', 'permission' => 'hrm.view'],
        ['key' => 'positions', 'label' => 'hrm::module.menu_positions', 'route' => '/hrm/positions', 'permission' => 'hrm.view'],
        ['key' => 'fields', 'label' => 'hrm::module.menu_fields', 'route' => '/hrm/fields', 'permission' => 'hrm.configure'],
        // The first password and roles employees' logins are given with.
        ['key' => 'logins', 'label' => 'hrm::module.menu_logins', 'route' => '/hrm/logins', 'permission' => 'hrm.manage'],
    ]],
    // The header "New" menu.
    'quick_actions' => [
        ['key' => 'hire', 'label' => 'hrm::module.new_employee', 'route' => '/hrm/new', 'permission' => 'hrm.manage', 'icon' => 'user-plus'],
    ],
    // Other modules listen to these (Attendance, Payroll); payloads carry ids only.
    'events' => [
        'hrm.employee.hired',
        'hrm.employee.confirmed',
        'hrm.employee.transferred',
        'hrm.employee.promoted',
        'hrm.employee.notice_given',
        'hrm.employee.exited',
        'hrm.employee.rehired',
    ],
    // An employee sees their own record in the client's portal.
    'portal_subjects' => [EmployeeSubjects::class],
    'is_core' => false,
    'requires_consent' => false,
];
