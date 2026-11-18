<?php

use Modules\EducationFees\Dashboard\FeesOwed;
use Modules\EducationFees\Dashboard\FeeTakings;
use Modules\EducationFees\Dashboard\FeeWidgets;
use Modules\EducationFees\Payments\FeeBillCollectable;

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

return [
    'key' => 'education_fees',
    'name' => 'education_fees::module.name',
    'description' => 'education_fees::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Students, sessions, classes and sections come from Education (its AcademicDirectory).
    'requires' => ['education'],
    'sectors' => ['school', 'college', 'university', 'madrasa', 'coaching'],
    'plans' => ['*'],
    'permissions' => [
        'education_fees.view', 'education_fees.configure', 'education_fees.bill', 'education_fees.concede',
        'education_fees.approve', 'education_fees.collect', 'education_fees.void', 'education_fees.scholarships',
    ],
    'rules' => [
        [
            'key' => 'education_fees.due_day',
            'type' => 'integer',
            // Day of the month a monthly bill is due when the run names no date.
            'schema' => ['minimum' => 1, 'maximum' => 28],
            'default' => 10,
            'label' => 'education_fees::rules.due_day.label',
            'description' => 'education_fees::rules.due_day.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'billing',
            'sort_order' => 10,
        ],
        [
            'key' => 'education_fees.bill_number_format',
            'type' => 'string',
            // Placeholders: {YYYY} {YY} {SEQ:n}; counted per year.
            'schema' => ['minLength' => 3, 'maxLength' => 40, 'pattern' => '^[A-Za-z0-9{}:_/-]*\{SEQ(:\d+)?\}[A-Za-z0-9{}:_/-]*$'],
            'default' => 'FEE-{YYYY}-{SEQ:6}',
            'label' => 'education_fees::rules.bill_number_format.label',
            'description' => 'education_fees::rules.bill_number_format.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'billing',
            'sort_order' => 20,
        ],
        [
            'key' => 'education_fees.auto_monthly_billing',
            'type' => 'json',
            // Bill every campus's monthly fees on this day without the office (off: the office runs it).
            'schema' => [
                'type' => 'object', 'required' => ['enabled', 'day'], 'additionalProperties' => false,
                'properties' => ['enabled' => ['type' => 'boolean'], 'day' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 28]],
            ],
            'default' => ['enabled' => false, 'day' => 1],
            'label' => 'education_fees::rules.auto_monthly_billing.label',
            'description' => 'education_fees::rules.auto_monthly_billing.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'billing',
            'sort_order' => 30,
        ],
        [
            'key' => 'education_fees.bill_on_admission',
            'type' => 'boolean',
            // A newly admitted student is billed the "on admission" heads at once.
            'default' => true,
            'label' => 'education_fees::rules.bill_on_admission.label',
            'description' => 'education_fees::rules.bill_on_admission.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'billing',
            'sort_order' => 40,
        ],
        [
            'key' => 'education_fees.fees_include_tax',
            'type' => 'boolean',
            // Only for heads with a tax code: the fee already contains the tax (else it is added on top).
            'default' => true,
            'label' => 'education_fees::rules.fees_include_tax.label',
            'description' => 'education_fees::rules.fees_include_tax.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'country_specific' => true,
            'category' => 'billing',
            'sort_order' => 50,
        ],
        [
            'key' => 'education_fees.sibling_discount_percent',
            'type' => 'integer',
            // Off heads that allow it, for the second and later brothers and sisters studying here (0: none).
            'schema' => ['minimum' => 0, 'maximum' => 100],
            'default' => 0,
            'label' => 'education_fees::rules.sibling_discount_percent.label',
            'description' => 'education_fees::rules.sibling_discount_percent.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'discounts',
            'sort_order' => 60,
        ],
        [
            'key' => 'education_fees.concession_approval_above_percent',
            'type' => 'integer',
            // A discount above this percent (or any fixed amount) waits for another person; empty: never.
            'schema' => ['minimum' => 0, 'maximum' => 100],
            'nullable' => true,
            'default' => 0,
            'label' => 'education_fees::rules.concession_approval_above_percent.label',
            'description' => 'education_fees::rules.concession_approval_above_percent.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'sensitive' => true,
            'category' => 'discounts',
            'sort_order' => 70,
        ],
        [
            'key' => 'education_fees.late_fine',
            'type' => 'json',
            // Off by default. once: one fine; per_day / per_month: each day or month late, up to the most (0: no most).
            'schema' => [
                'type' => 'object', 'required' => ['enabled', 'mode', 'amount_minor', 'grace_days', 'max_minor'], 'additionalProperties' => false,
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'mode' => ['enum' => ['once', 'per_day', 'per_month']],
                    'amount_minor' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000000],
                    'grace_days' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 365],
                    'max_minor' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000000000],
                ],
            ],
            'default' => ['enabled' => false, 'mode' => 'once', 'amount_minor' => 0, 'grace_days' => 7, 'max_minor' => 0],
            'label' => 'education_fees::rules.late_fine.label',
            'description' => 'education_fees::rules.late_fine.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'sensitive' => true,
            'category' => 'fines',
            'sort_order' => 80,
        ],
        [
            'key' => 'education_fees.payment_methods',
            'type' => 'multi_enum',
            // How the counter takes fees (mobile: bKash, Nagad… recorded with their reference; online payments come from the portal).
            'schema' => ['items' => ['enum' => ['cash', 'bank', 'mobile']], 'minItems' => 1],
            'default' => ['cash', 'bank', 'mobile'],
            'label' => 'education_fees::rules.payment_methods.label',
            'description' => 'education_fees::rules.payment_methods.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'collection',
            'sort_order' => 90,
        ],
        [
            'key' => 'education_fees.allow_partial_payment',
            'type' => 'boolean',
            // Off: a bill is paid in full or not at all.
            'default' => true,
            'label' => 'education_fees::rules.allow_partial_payment.label',
            'description' => 'education_fees::rules.allow_partial_payment.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'collection',
            'sort_order' => 100,
        ],
        [
            'key' => 'education_fees.receipt_number_format',
            'type' => 'string',
            // Placeholders: {YYYY} {YY} {SEQ:n}; counted per year.
            'schema' => ['minLength' => 3, 'maxLength' => 40, 'pattern' => '^[A-Za-z0-9{}:_/-]*\{SEQ(:\d+)?\}[A-Za-z0-9{}:_/-]*$'],
            'default' => 'RCT-{YYYY}-{SEQ:6}',
            'label' => 'education_fees::rules.receipt_number_format.label',
            'description' => 'education_fees::rules.receipt_number_format.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'collection',
            'sort_order' => 110,
        ],
        [
            'key' => 'education_fees.void_needs_second_person',
            'type' => 'boolean',
            // Voiding a receipt or paying an advance back waits for someone other than who took or asked.
            'default' => true,
            'label' => 'education_fees::rules.void_needs_second_person.label',
            'description' => 'education_fees::rules.void_needs_second_person.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'sensitive' => true,
            'category' => 'collection',
            'sort_order' => 120,
        ],
        [
            'key' => 'education_fees.scholarship_needs_approval',
            'type' => 'boolean',
            // A student chosen for a scholarship waits for someone other than who chose them.
            'default' => true,
            'label' => 'education_fees::rules.scholarship_needs_approval.label',
            'description' => 'education_fees::rules.scholarship_needs_approval.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'sensitive' => true,
            'category' => 'collection',
            'sort_order' => 125,
        ],
        [
            'key' => 'education_fees.scholarship_pays_on_issue',
            'type' => 'boolean',
            // A new bill of a student on a fund scholarship is paid its share from the donor's fund at once.
            'default' => true,
            'label' => 'education_fees::rules.scholarship_pays_on_issue.label',
            'description' => 'education_fees::rules.scholarship_pays_on_issue.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'collection',
            'sort_order' => 126,
        ],
        [
            'key' => 'education_fees.apply_advance_automatically',
            'type' => 'boolean',
            // A new bill is met from the student's advance as soon as it is issued.
            'default' => true,
            'label' => 'education_fees::rules.apply_advance_automatically.label',
            'description' => 'education_fees::rules.apply_advance_automatically.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'collection',
            'sort_order' => 130,
        ],
        [
            'key' => 'education_fees.reminders',
            'type' => 'json',
            // Off by default. Days before and after a bill's due date, the local hour, and how (SMS, mail).
            'schema' => [
                'type' => 'object', 'required' => ['enabled', 'before_days', 'after_days', 'hour', 'channels'], 'additionalProperties' => false,
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'before_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 60], 'maxItems' => 5, 'uniqueItems' => true],
                    'after_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 180], 'maxItems' => 5, 'uniqueItems' => true],
                    'hour' => ['type' => 'integer', 'minimum' => 6, 'maximum' => 21],
                    'channels' => ['type' => 'array', 'items' => ['enum' => ['sms', 'mail']], 'minItems' => 1, 'uniqueItems' => true],
                ],
            ],
            'default' => ['enabled' => false, 'before_days' => [3], 'after_days' => [1, 7], 'hour' => 10, 'channels' => ['sms', 'mail']],
            'label' => 'education_fees::rules.reminders.label',
            'description' => 'education_fees::rules.reminders.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'reminders',
            'sort_order' => 140,
        ],
        [
            'key' => 'education_fees.notify_payment',
            'type' => 'boolean',
            // Tell the family when money is received (SMS or mail, on the reminders' channels).
            'default' => false,
            'label' => 'education_fees::rules.notify_payment.label',
            'description' => 'education_fees::rules.notify_payment.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'reminders',
            'sort_order' => 150,
        ],
    ],
    'menu' => [
        [
            'key' => 'education_fees',
            'label' => 'education_fees::module.menu',
            'route' => '/fees',
            'icon' => 'wallet',
            'order' => 7,
            'section' => 'education',
            'group' => 'education.fees',
            // Its widgets are on the education home; the menu keeps only its settings.
            'dashboard' => false,
            'children' => [
                ['key' => 'counter', 'label' => 'education_fees::module.menu_counter', 'route' => '/fees', 'permission' => 'education_fees.view'],
                // Daily work first; billing runs once a month; heads, structures and books are on the settings page.
                ['key' => 'dues', 'label' => 'education_fees::module.menu_dues', 'route' => '/fees/dues', 'permission' => 'education_fees.view'],
                ['key' => 'bills', 'label' => 'education_fees::module.menu_bills', 'route' => '/fees/bills', 'permission' => 'education_fees.view'],
                ['key' => 'takings', 'label' => 'education_fees::module.menu_takings', 'route' => '/fees/takings', 'permission' => 'education_fees.view'],
                ['key' => 'approvals', 'label' => 'education_fees::module.menu_approvals', 'route' => '/fees/approvals', 'permission' => 'education_fees.view'],
                ['key' => 'runs', 'label' => 'education_fees::module.menu_runs', 'route' => '/fees/runs', 'permission' => 'education_fees.view'],
                ['key' => 'scholarships', 'label' => 'education_fees::module.menu_scholarships', 'route' => '/fees/scholarships', 'permission' => 'education_fees.view'],
                ['key' => 'donors', 'label' => 'education_fees::module.menu_donors', 'route' => '/fees/donors', 'permission' => 'education_fees.view'],
            ],
        ],
    ],
    // Where fees reach the books (Accounting on): the income each head names, and the accounts of owing, paying and holding.
    'ledger_accounts' => [
        'education_fees.tuition_income' => ['label' => 'education_fees::fees.posting_keys.tuition_income', 'type' => 'income'],
        'education_fees.admission_income' => ['label' => 'education_fees::fees.posting_keys.admission_income', 'type' => 'income'],
        'education_fees.exam_income' => ['label' => 'education_fees::fees.posting_keys.exam_income', 'type' => 'income'],
        'education_fees.transport_income' => ['label' => 'education_fees::fees.posting_keys.transport_income', 'type' => 'income'],
        'education_fees.other_income' => ['label' => 'education_fees::fees.posting_keys.other_income', 'type' => 'income'],
        'education_fees.receivable' => ['label' => 'education_fees::fees.posting_keys.receivable', 'type' => 'asset'],
        'education_fees.advance' => ['label' => 'education_fees::fees.posting_keys.advance', 'type' => 'liability'],
        // A contra income (a debit balance under income): what was given away is seen apart.
        'education_fees.discounts' => ['label' => 'education_fees::fees.posting_keys.discounts', 'type' => 'income'],
        'education_fees.fine_income' => ['label' => 'education_fees::fees.posting_keys.fine_income', 'type' => 'income'],
        'education_fees.tax_output' => ['label' => 'education_fees::fees.posting_keys.tax_output', 'type' => 'liability'],
        'education_fees.cash' => ['label' => 'education_fees::fees.posting_keys.cash', 'type' => 'asset'],
        'education_fees.bank' => ['label' => 'education_fees::fees.posting_keys.bank', 'type' => 'asset'],
        'education_fees.mobile' => ['label' => 'education_fees::fees.posting_keys.mobile', 'type' => 'asset'],
        'education_fees.online' => ['label' => 'education_fees::fees.posting_keys.online', 'type' => 'asset'],
        // Donors' scholarship money held until it pays bills or stipends.
        'education_fees.fund' => ['label' => 'education_fees::fees.posting_keys.fund', 'type' => 'liability'],
    ],
    // Families pay a bill online from the portal (online_payments, the institution's merchant account).
    'payment_collectables' => [FeeBillCollectable::class],
    // A family opens the student's fees from the student's record in the portal.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'education_fees::module.portal_page', 'route' => '/portal/fees/{record}'],
    ],
    // Collections (FEE-2) and the portal listen to these; payloads carry ids only.
    // To families (wording in education_fees::notifications); the link opens the portal.
    'notifications' => [
        'education_fees.due_soon' => ['channels' => ['mail', 'sms'], 'placeholders' => ['product', 'organization', 'student', 'amount', 'number', 'due', 'link'], 'audience' => 'person', 'path' => '/portal'],
        'education_fees.overdue' => ['channels' => ['mail', 'sms'], 'placeholders' => ['product', 'organization', 'student', 'amount', 'number', 'due', 'link'], 'audience' => 'person', 'path' => '/portal'],
        'education_fees.dues_reminder' => ['channels' => ['mail', 'sms'], 'placeholders' => ['product', 'organization', 'student', 'amount', 'bills', 'due', 'link'], 'audience' => 'person', 'path' => '/portal'],
        'education_fees.payment_received' => ['channels' => ['mail', 'sms'], 'placeholders' => ['product', 'organization', 'student', 'amount', 'number', 'link'], 'audience' => 'person', 'path' => '/portal'],
    ],
    // Its reports on the one reports page (EDU-16).
    'reports' => [
        ['key' => 'dues', 'label' => 'education_fees::module.menu_dues', 'route' => '/fees/dues', 'permission' => 'education_fees.view'],
        ['key' => 'takings', 'label' => 'education_fees::module.menu_takings', 'route' => '/fees/takings', 'permission' => 'education_fees.view'],
        ['key' => 'scholarships', 'label' => 'education_fees::module.menu_scholarship_report', 'route' => '/fees/scholarship-report', 'permission' => 'education_fees.view'],
    ],
    'events' => ['education_fees.bill_issued', 'education_fees.bill_cancelled', 'education_fees.fee_paid', 'education_fees.receipt_voided'],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'takings', 'label' => 'education_fees::dashboard.takings', 'type' => 'stat', 'provider' => FeeTakings::class, 'permission' => 'education_fees.view', 'overview' => true],
        ['key' => 'owed', 'label' => 'education_fees::dashboard.owed', 'type' => 'stat', 'provider' => FeesOwed::class, 'permission' => 'education_fees.view', 'overview' => true],
        ['key' => 'waiting', 'label' => 'education_fees::dashboard.waiting', 'type' => 'stat', 'provider' => FeeWidgets::class, 'permission' => 'education_fees.view'],
    ]],
    'attention' => [FeeWidgets::class],
    'settings' => ['pages' => [
        ['key' => 'heads', 'label' => 'education_fees::module.menu_heads', 'route' => '/fees/heads', 'permission' => 'education_fees.view'],
        ['key' => 'structures', 'label' => 'education_fees::module.menu_structures', 'route' => '/fees/structures', 'permission' => 'education_fees.view'],
        ['key' => 'books', 'label' => 'education_fees::module.menu_books', 'route' => '/fees/books', 'permission' => 'education_fees.view'],
    ]],
];
