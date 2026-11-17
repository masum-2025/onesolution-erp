<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

use Modules\Education\Dashboard\EducationWidgets;
use Modules\Education\Payments\AdmissionFeeCollectable;
use Modules\Education\Portal\StudentSubjects;

// Menu words of each kind of institution ("education::module.sector.university.menu_sections").
$sectorWords = fn (string $word, array $sectors) => array_combine($sectors, array_map(fn (string $sector) => "education::module.sector.{$sector}.{$word}", $sectors));
// A coaching centre moves no one up a class and issues no ID cards or certificates.
$withoutCoaching = ['school', 'college', 'university', 'madrasa'];

return [
    'key' => 'education',
    'name' => 'education::module.name',
    'description' => 'education::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Works alone; picks class teachers from HRM when it is on.
    'requires' => [],
    'sectors' => ['school', 'college', 'university', 'madrasa', 'coaching'],
    'plans' => ['*'],
    'permissions' => [
        'education.view', 'education.manage', 'education.admit', 'education.edit_students',
        'education.view_sensitive', 'education.promote', 'education.approve_promotion', 'education.issue_documents',
        'education.admission_rounds',
    ],
    'rules' => [
        [
            'key' => 'education.student_code_format',
            'type' => 'string',
            // {YYYY} {YY} year admitted, {PROGRAM} program code, {SEQ:n} number of n digits (one per year).
            'schema' => ['pattern' => '^(?=.*\\{SEQ(:[3-8])?\\})[A-Za-z0-9{}:\\-\\/]{4,40}$'],
            'default' => '{YYYY}{SEQ:4}',
            'label' => 'education::rules.student_code_format.label',
            'description' => 'education::rules.student_code_format.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 10,
        ],
        [
            'key' => 'education.number_prefixes',
            'type' => 'json',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'admission' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,6}$'],
                    'promotion' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,6}$'],
                    'id_card' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,6}$'],
                    'certificate' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,6}$'],
                    'letter' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,6}$'],
                    'admit_card' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,6}$'],
                ],
                'additionalProperties' => false,
            ],
            'default' => ['admission' => 'ADM', 'promotion' => 'PRM', 'id_card' => 'IDC', 'certificate' => 'CRT', 'letter' => 'LTR', 'admit_card' => 'ADC'],
            'label' => 'education::rules.number_prefixes.label',
            'description' => 'education::rules.number_prefixes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => 20,
        ],
        [
            'key' => 'education.section_capacity_default',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 2000],
            'default' => 40,
            'label' => 'education::rules.section_capacity_default.label',
            'description' => 'education::rules.section_capacity_default.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'sections',
            'sort_order' => 30,
        ],
        [
            'key' => 'education.roll_number_mode',
            'type' => 'enum',
            'schema' => ['enum' => ['manual', 'name', 'admission_order']],
            'default' => 'admission_order',
            'label' => 'education::rules.roll_number_mode.label',
            'description' => 'education::rules.roll_number_mode.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'sections',
            'sort_order' => 40,
        ],
        [
            'key' => 'education.promotion_approval',
            'type' => 'boolean',
            'default' => false,
            'label' => 'education::rules.promotion_approval.label',
            'description' => 'education::rules.promotion_approval.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'sensitive' => true,
            'category' => 'promotion',
            'sort_order' => 50,
        ],
        [
            'key' => 'education.promotion_undo_days',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 365],
            'default' => 30,
            'label' => 'education::rules.promotion_undo_days.label',
            'description' => 'education::rules.promotion_undo_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'promotion',
            'sort_order' => 60,
        ],
        [
            'key' => 'education.max_repeats',
            'type' => 'integer',
            'schema' => ['minimum' => 0, 'maximum' => 10],
            'default' => 2,
            'label' => 'education::rules.max_repeats.label',
            'description' => 'education::rules.max_repeats.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'country_specific' => true,
            'category' => 'promotion',
            'sort_order' => 70,
        ],
        [
            'key' => 'education.teacher_scope',
            'type' => 'enum',
            'schema' => ['enum' => ['own_sections', 'all']],
            'default' => 'own_sections',
            'label' => 'education::rules.teacher_scope.label',
            'description' => 'education::rules.teacher_scope.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'access',
            'sort_order' => 80,
        ],
        [
            'key' => 'education.crm_admission_pipelines',
            'type' => 'json',
            // CRM pipelines (by key) whose won deals become applications here.
            'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'], 'uniqueItems' => true, 'maxItems' => 10],
            'default' => ['admissions'],
            'label' => 'education::rules.crm_admission_pipelines.label',
            'description' => 'education::rules.crm_admission_pipelines.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'admissions',
            'sort_order' => 90,
        ],
        // EDU-3a: online admission from the website.
        [
            'key' => 'education.online_admission_open',
            'type' => 'boolean',
            // Off until the institution is ready; an open round takes applications only while on.
            'default' => false,
            'label' => 'education::rules.online_admission_open.label',
            'description' => 'education::rules.online_admission_open.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'admissions',
            'sort_order' => 91,
        ],
        [
            'key' => 'education.admission_verify_phone',
            'type' => 'boolean',
            // On: the guardian confirms an SMS code before the office sees the application.
            'default' => false,
            'label' => 'education::rules.admission_verify_phone.label',
            'description' => 'education::rules.admission_verify_phone.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'admissions',
            'sort_order' => 92,
        ],
        [
            'key' => 'education.admission_max_per_phone',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 20],
            'default' => 3,
            'label' => 'education::rules.admission_max_per_phone.label',
            'description' => 'education::rules.admission_max_per_phone.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'admissions',
            'sort_order' => 93,
        ],
        [
            'key' => 'education.id_card_valid_months',
            'type' => 'integer',
            // 0: until the end of the session the student is in.
            'schema' => ['minimum' => 0, 'maximum' => 120],
            'default' => 0,
            'label' => 'education::rules.id_card_valid_months.label',
            'description' => 'education::rules.id_card_valid_months.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'documents',
            'sort_order' => 100,
        ],
        [
            'key' => 'education.verify_shows',
            'type' => 'json',
            // What the public QR check shows besides the institution, the document and whether it is valid.
            'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['student_name', 'level', 'issued_on', 'valid_until']], 'uniqueItems' => true, 'maxItems' => 4],
            'default' => ['student_name', 'level', 'issued_on', 'valid_until'],
            'label' => 'education::rules.verify_shows.label',
            'description' => 'education::rules.verify_shows.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'sensitive' => true,
            'category' => 'documents',
            'sort_order' => 110,
        ],
    ],
    'menu' => [
        [
            'key' => 'education',
            'label' => 'education::module.menu',
            'sector_labels' => $sectorWords('menu_top', ['school', 'madrasa', 'college', 'university', 'coaching']),
            'route' => '/education',
            'icon' => 'graduation-cap',
            // Only education institutions have it on: their main work comes first.
            'order' => 5,
            'section' => 'education',
            // Its home is the "Overview" line (with the family's widgets).
            'dashboard' => false,
            // EDU-0: each page sits in the group of the job it is for.
            'children' => [
                ['key' => 'overview', 'label' => 'education::module.menu_overview', 'route' => '/education', 'permission' => 'education.view', 'group' => 'education.today'],
                ['key' => 'admissions', 'label' => 'education::module.menu_admissions', 'sector_labels' => $sectorWords('menu_admissions', ['university']), 'route' => '/education/admissions', 'permission' => 'education.admit', 'group' => 'education.admission'],
                // EDU-3b: online admission rounds (seen by the admission desk; made with education.admission_rounds).
                ['key' => 'admission_rounds', 'label' => 'education::module.menu_admission_rounds', 'route' => '/education/admission-rounds', 'permission' => 'education.admit', 'group' => 'education.admission'],
                ['key' => 'students', 'label' => 'education::module.menu_students', 'route' => '/education/students', 'permission' => 'education.view', 'group' => 'education.students'],
                // Approvers (who may not make lists) reach waiting lists from the overview.
                ['key' => 'promotions', 'label' => 'education::module.menu_promotions', 'sectors' => $withoutCoaching, 'route' => '/education/promotions', 'permission' => 'education.promote', 'group' => 'education.students'],
                ['key' => 'documents', 'label' => 'education::module.menu_documents', 'sectors' => $withoutCoaching, 'route' => '/education/documents', 'permission' => 'education.issue_documents', 'group' => 'education.students'],
                ['key' => 'sections', 'label' => 'education::module.menu_sections', 'sector_labels' => $sectorWords('menu_sections', ['school', 'madrasa', 'college', 'university', 'coaching']), 'route' => '/education/sections', 'permission' => 'education.view', 'group' => 'education.classes'],
                // EDU-16: the one reports page (every module's reports), and the students-by-class count.
                ['key' => 'reports', 'label' => 'education::module.menu_reports', 'route' => '/reports', 'permission' => 'education.view', 'group' => 'education.reports'],
                ['key' => 'student_counts', 'label' => 'education::module.report_student_counts', 'route' => '/education/reports/student-counts', 'permission' => 'education.view', 'group' => 'education.reports'],
            ],
        ],
    ],
    /*
     * EDU-0: the education menu by the job people do, in the order of a school day. The
     * education modules put their pages in these groups; a group with nothing in it (a
     * module off, or not built yet) does not show. "Settings" gathers each module's settings.
     */
    'menu_groups' => [
        ['key' => 'education.today', 'label' => 'education::module.group_today', 'icon' => 'sun', 'order' => 5, 'section' => 'education'],
        ['key' => 'education.admission', 'label' => 'education::module.group_admission', 'icon' => 'user-plus', 'order' => 6, 'section' => 'education'],
        ['key' => 'education.students', 'label' => 'education::module.group_students', 'icon' => 'graduation-cap', 'order' => 7, 'section' => 'education'],
        ['key' => 'education.classes', 'label' => 'education::module.group_classes', 'sector_labels' => $sectorWords('group_classes', ['college', 'university', 'coaching']), 'icon' => 'calendar-clock', 'order' => 8, 'section' => 'education'],
        ['key' => 'education.attendance', 'label' => 'education::module.group_attendance', 'icon' => 'user-check', 'order' => 9, 'section' => 'education'],
        ['key' => 'education.lessons', 'label' => 'education::module.group_lessons', 'icon' => 'book', 'order' => 10, 'section' => 'education'],
        ['key' => 'education.exams', 'label' => 'education::module.group_exams', 'icon' => 'clipboard', 'order' => 11, 'section' => 'education'],
        ['key' => 'education.fees', 'label' => 'education::module.group_fees', 'icon' => 'wallet', 'order' => 12, 'section' => 'education'],
        ['key' => 'education.notices', 'label' => 'education::module.group_notices', 'icon' => 'megaphone', 'order' => 13, 'section' => 'education'],
        ['key' => 'education.library', 'label' => 'education::module.group_library', 'icon' => 'library', 'order' => 14, 'section' => 'education'],
        ['key' => 'education.transport', 'label' => 'education::module.group_transport', 'icon' => 'bus', 'order' => 15, 'section' => 'education'],
        ['key' => 'education.hostel', 'label' => 'education::module.group_hostel', 'icon' => 'bed', 'order' => 16, 'section' => 'education'],
        ['key' => 'education.front_desk', 'label' => 'education::module.group_front_desk', 'icon' => 'door-open', 'order' => 17, 'section' => 'education'],
        ['key' => 'education.feedback', 'label' => 'education::module.group_feedback', 'icon' => 'star', 'order' => 18, 'section' => 'education'],
        ['key' => 'education.website', 'label' => 'education::module.group_website', 'icon' => 'globe', 'order' => 19, 'section' => 'education'],
        ['key' => 'education.reports', 'label' => 'education::module.group_reports', 'icon' => 'chart', 'order' => 20, 'section' => 'education'],
        ['key' => 'education.settings', 'label' => 'education::module.group_settings', 'icon' => 'settings', 'order' => 21, 'section' => 'education', 'settings' => true],
    ],
    // The header "New" menu.
    'quick_actions' => [
        ['key' => 'admission', 'label' => 'education::module.new_admission', 'route' => '/education/admissions?new=1', 'permission' => 'education.admit', 'icon' => 'file-plus'],
        ['key' => 'student', 'label' => 'education::module.new_student', 'route' => '/education/students?new=1', 'permission' => 'education.admit', 'icon' => 'user-plus'],
    ],
    // Other modules (fees, attendance, exams) listen to these; payloads carry ids only.
    // Its reports on the one reports page (EDU-16).
    'reports' => [
        ['key' => 'student_counts', 'label' => 'education::module.report_student_counts', 'description' => 'education::module.report_student_counts_text', 'route' => '/education/reports/student-counts', 'permission' => 'education.view'],
    ],
    'events' => ['education.student_admitted', 'education.student_left', 'education.enrollment_changed', 'education.document_issued', 'education.document_revoked', 'education.admission_decided'],
    // EDU-3a: SMS to online applicants (wording in education::notifications). The code is never editable.
    'notifications' => [
        'education.admission_code' => ['channels' => ['sms'], 'placeholders' => ['product', 'organization', 'number', 'name', 'code', 'minutes'], 'audience' => 'person', 'path' => '/', 'editable' => false],
        'education.admission_received' => ['channels' => ['sms'], 'placeholders' => ['product', 'organization', 'number', 'name'], 'audience' => 'person', 'path' => '/'],
        'education.admission_decided' => ['channels' => ['sms'], 'placeholders' => ['product', 'organization', 'number', 'name', 'status'], 'audience' => 'person', 'path' => '/'],
    ],
    // EDU-3a: the online application fee, paid by the applicant through a signed link.
    'payment_collectables' => [AdmissionFeeCollectable::class],
    'portal_subjects' => [StudentSubjects::class],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'students', 'label' => 'education::dashboard.students', 'type' => 'stat', 'provider' => EducationWidgets::class, 'permission' => 'education.view', 'overview' => true],
    ]],
    'attention' => [EducationWidgets::class],
    'settings' => ['pages' => [
        ['key' => 'structure', 'label' => 'education::module.menu_structure', 'route' => '/education/structure', 'permission' => 'education.manage'],
        ['key' => 'fields', 'label' => 'education::module.menu_fields', 'route' => '/education/fields', 'permission' => 'education.manage'],
        ['key' => 'designs', 'label' => 'education::module.menu_designs', 'route' => '/education/documents/designs', 'permission' => 'education.manage'],
    ]],
];
