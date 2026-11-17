<?php

use Modules\Library\Offline\DeskSync;

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

return [
    'key' => 'library',
    'name' => 'library::module.name',
    'description' => 'library::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    // Works on its own in any sector. With Education on, students (and their classes for e-books)
    // are members; with HRM on, staff are; anyone else is an "other" member kept here.
    // With Student fees on, a student's fine is billed there (its public FeeCharges service).
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['*'],
    // view: catalogue, members, loans, reports; desk: issue, return, renew, take a fine in cash;
    // manage: books, copies, members, e-books; waive: let a fine go (with a reason).
    'permissions' => ['library.view', 'library.desk', 'library.manage', 'library.waive'],
    'rules' => [
        [
            'key' => 'library.loan_days',
            'type' => 'integer',
            // Days a student or other member keeps a book.
            'schema' => ['minimum' => 1, 'maximum' => 365],
            'default' => 14,
            'label' => 'library::rules.loan_days.label',
            'description' => 'library::rules.loan_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'loans',
            'sort_order' => 10,
        ],
        [
            'key' => 'library.loan_days_staff',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 365],
            'default' => 30,
            'label' => 'library::rules.loan_days_staff.label',
            'description' => 'library::rules.loan_days_staff.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'loans',
            'sort_order' => 20,
        ],
        [
            'key' => 'library.max_books_per_member',
            'type' => 'integer',
            // Books a student or other member may hold at once.
            'schema' => ['minimum' => 1, 'maximum' => 50],
            'default' => 3,
            'label' => 'library::rules.max_books_per_member.label',
            'description' => 'library::rules.max_books_per_member.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'loans',
            'sort_order' => 30,
        ],
        [
            'key' => 'library.max_books_staff',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 50],
            'default' => 5,
            'label' => 'library::rules.max_books_staff.label',
            'description' => 'library::rules.max_books_staff.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'loans',
            'sort_order' => 40,
        ],
        [
            'key' => 'library.max_renewals',
            'type' => 'integer',
            // Times a loan may be renewed before the book must come back (0: never).
            'schema' => ['minimum' => 0, 'maximum' => 10],
            'default' => 1,
            'label' => 'library::rules.max_renewals.label',
            'description' => 'library::rules.max_renewals.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'loans',
            'sort_order' => 50,
        ],
        [
            'key' => 'library.block_when_overdue',
            'type' => 'boolean',
            // A member with a late book gets no new book until it is back.
            'default' => true,
            'label' => 'library::rules.block_when_overdue.label',
            'description' => 'library::rules.block_when_overdue.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'loans',
            'sort_order' => 60,
        ],
        [
            // Fine for each late day, in minor units and the company's currency; empty: no fine.
            'key' => 'library.fine_per_day',
            'type' => 'money',
            'schema' => ['properties' => ['amount' => ['minimum' => 0]]],
            'nullable' => true,
            'default' => null,
            'label' => 'library::rules.fine_per_day.label',
            'description' => 'library::rules.fine_per_day.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'fines',
            'sort_order' => 70,
        ],
        [
            // The most one late book is fined; empty: no limit.
            'key' => 'library.fine_cap',
            'type' => 'money',
            'schema' => ['properties' => ['amount' => ['minimum' => 0]]],
            'nullable' => true,
            'default' => null,
            'label' => 'library::rules.fine_cap.label',
            'description' => 'library::rules.fine_cap.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'fines',
            'sort_order' => 80,
        ],
        [
            'key' => 'library.lost_book_charge',
            'type' => 'enum',
            // A lost book: charge its price, or nothing.
            'schema' => ['enum' => ['price', 'none']],
            'default' => 'price',
            'label' => 'library::rules.lost_book_charge.label',
            'description' => 'library::rules.lost_book_charge.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'fines',
            'sort_order' => 90,
        ],
        [
            'key' => 'library.bill_fines_to_fees',
            'type' => 'boolean',
            // With Student fees on, a student's fine goes on a fee bill; otherwise it is taken at the desk.
            'default' => true,
            'label' => 'library::rules.bill_fines_to_fees.label',
            'description' => 'library::rules.bill_fines_to_fees.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'fines',
            'sort_order' => 100,
        ],
        [
            'key' => 'library.fee_head_code',
            'type' => 'string',
            // The fee head a fine is billed under (made by itself the first time).
            'schema' => ['minLength' => 1, 'maxLength' => 20],
            'default' => 'LIBRARY',
            'label' => 'library::rules.fee_head_code.label',
            'description' => 'library::rules.fee_head_code.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'fines',
            'sort_order' => 110,
        ],
        [
            'key' => 'library.overdue_reminders',
            'type' => 'boolean',
            // A mail (and SMS where the partner has it on) the day after the due date and each week after.
            'default' => false,
            'label' => 'library::rules.overdue_reminders.label',
            'description' => 'library::rules.overdue_reminders.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'reminders',
            'sort_order' => 120,
        ],
        [
            'key' => 'library.image_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 5120],
            'default' => 1024,
            'label' => 'library::rules.image_max_kb.label',
            'description' => 'library::rules.image_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 130,
        ],
        [
            'key' => 'library.ebook_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 512, 'maximum' => 102400],
            'default' => 20480,
            'label' => 'library::rules.ebook_max_kb.label',
            'description' => 'library::rules.ebook_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
            'category' => 'files',
            'sort_order' => 140,
        ],
    ],
    'menu' => [
        [
            'key' => 'library',
            'label' => 'library::module.menu',
            'route' => '/library',
            'icon' => 'library',
            'order' => 35,
            'section' => 'business',
            // In Education's menu where the sector fits; elsewhere its own entry.
            'group' => 'education.library',
            'dashboard' => false,
            'children' => [
                ['key' => 'desk', 'label' => 'library::module.menu_desk', 'route' => '/library', 'permission' => 'library.desk'],
                ['key' => 'books', 'label' => 'library::module.menu_books', 'route' => '/library/books', 'permission' => 'library.view'],
                ['key' => 'members', 'label' => 'library::module.menu_members', 'route' => '/library/members', 'permission' => 'library.view'],
                ['key' => 'loans', 'label' => 'library::module.menu_loans', 'route' => '/library/loans', 'permission' => 'library.view'],
                ['key' => 'fines', 'label' => 'library::module.menu_fines', 'route' => '/library/fines', 'permission' => 'library.view'],
                ['key' => 'ebooks', 'label' => 'library::module.menu_ebooks', 'route' => '/library/ebooks', 'permission' => 'library.view'],
                ['key' => 'reports', 'label' => 'library::module.menu_reports', 'route' => '/library/reports', 'permission' => 'library.view'],
            ],
        ],
    ],
    'quick_actions' => [
        ['key' => 'book', 'label' => 'library::module.new_book', 'route' => '/library/books?new=1', 'permission' => 'library.manage', 'icon' => 'library'],
    ],
    // Payloads carry ids only.
    // Its reports on the one reports page (EDU-16).
    'reports' => [
        ['key' => 'library', 'label' => 'library::module.menu_reports', 'route' => '/library/reports', 'permission' => 'library.view'],
    ],
    'events' => ['library.loan_issued', 'library.loan_returned', 'library.fine_charged'],
    'notifications' => [
        'library.overdue' => [
            'channels' => ['mail', 'sms'],
            'placeholders' => ['product', 'organization', 'member', 'title', 'due', 'days', 'link'],
            'audience' => 'person',
            'path' => '/portal',
        ],
    ],
    // A student (and a guardian, for the child) sees loans, fines and the class's e-books in the portal.
    'portal_pages' => [
        ['subject' => 'education.student', 'label' => 'library::module.portal_page', 'route' => '/portal/library/{record}'],
    ],
    // Issue and return at the desk on a phone without a network: codes only, nothing personal kept.
    'sync_records' => [DeskSync::class],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];
