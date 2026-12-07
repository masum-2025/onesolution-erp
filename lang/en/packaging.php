<?php

return [

    'unlimited' => 'unlimited',

    'errors' => [
        'users_limit_reached' => 'Your :plan plan includes :max staff users, and all of them are in use.:upgrade Or suspend someone who no longer needs access.',
        'branches_limit_reached' => 'Your :plan plan includes :max branches, and all of them are in use.:upgrade Or archive a branch you no longer use.',
        'storage_mb_limit_reached' => 'Your :plan plan includes :max MB of storage, and it is full.:upgrade Or delete files you no longer need.',
        'upgrade_to' => 'The :plan plan includes :max.',
        'unknown_plan' => 'This plan does not exist. Choose one from the list.',
        'same_plan' => 'This client is already on that plan.',
        'wrong_audience_personal' => 'A personal workspace takes a personal plan. Choose one of those, or upgrade the workspace to a company first.',
        'wrong_audience_business' => 'Personal plans are for individuals. Choose a business plan for this organization.',
        'not_top_level' => 'A plan belongs to the whole subscription. Change it at the top organization.',
        'no_package' => 'This organization has no sector package. Set its sector first.',
        'no_price' => 'This plan has no price in :currency per :period. Add one to the plan, or choose another currency or period.',
        'plan_in_use' => 'Clients are on this plan, so its base plan and modules are fixed. Make a new plan instead.',
        'module_not_in_base' => 'The module ":module" is not in the base plan, or you do not offer it.',
        'module_needs' => '":module" needs ":required"; include both.',
    ],

    'periods' => [
        'monthly' => 'month',
        'yearly' => 'year',
    ],

    'messages' => [
        'applied' => 'The sector package was applied.',
        'already_applied' => 'This sector package was applied before; nothing changed.',
        'plan_changed' => 'The plan is now :plan.',
    ],

    'plans' => [
        'starter' => [
            'name' => 'Starter',
            'description' => 'The essentials for a small organization: people, attendance, payroll, stock and accounts.',
        ],
        'business' => [
            'name' => 'Business',
            'description' => 'Every module, more users and branches, reports and AI tools.',
        ],
        'enterprise' => [
            'name' => 'Enterprise',
            'description' => 'Every module with no fixed limits, for groups of companies.',
        ],
        'personal_free' => [
            'name' => 'Personal Free',
            'description' => 'For one person: accounts, customers and stock, free.',
        ],
        'personal_plus' => [
            'name' => 'Personal Plus',
            'description' => 'For one person who needs more: attendance, other currencies and offline work.',
        ],
    ],

    // The sectors of the website and the add-on store (SHOW-1); "sectors" below are their categories.
    'sector_groups' => [
        'education' => 'Education',
        'healthcare' => 'Healthcare',
        'trade' => 'Trade',
        'manufacturing' => 'Manufacturing',
        'general' => 'General business',
    ],

    'sectors' => [
        'general' => [
            'name' => 'General business',
            'description' => 'Any kind of organization: people, attendance and accounts.',
        ],
        'school' => [
            'name' => 'School',
            'description' => 'Staff, attendance, payroll and accounts, with principal, teacher and office roles.',
        ],
        'factory' => [
            'name' => 'Factory',
            'description' => 'Workers, shifts, payroll, stock and production.',
        ],
        'garments' => [
            'name' => 'Garments factory',
            'description' => "Buyers' orders, samples, planning, production, workers and payroll.",
        ],
        'retail' => [
            'name' => 'Retail shop',
            'description' => 'Stock, customers and accounts for shops and stores.',
        ],
        'pharmacy' => [
            'name' => 'Pharmacy',
            'description' => 'Medicine sales with batches and expiry, stock, the controlled-drug register and accounts.',
        ],
        'diagnostic' => [
            'name' => 'Diagnostic centre',
            'description' => 'Patients, bills, lab tests and reports, referral commission and accounts.',
        ],
        'hospital' => [
            'name' => 'Hospital or clinic',
            'description' => 'Outdoor serials and prescriptions, admissions and beds, lab, pharmacy, bills, staff and accounts.',
        ],
        'distribution' => [
            'name' => 'Distribution and dealer network',
            'description' => 'Sales territories, distributors, dealers and retailers, stock, customers and accounts.',
        ],
        'vehicle_dealer' => [
            'name' => 'Vehicle or electronics dealer',
            'description' => 'Showrooms and sub-dealers, counter sales, stock, customers and accounts.',
        ],
        'college' => [
            'name' => 'College',
            'description' => 'Higher secondary and degree classes: students, admissions, staff and accounts.',
        ],
        'university' => [
            'name' => 'University',
            'description' => 'Faculties, semesters and credits: students, admissions, staff and accounts.',
        ],
        'madrasa' => [
            'name' => 'Madrasa',
            'description' => 'Ebtedayee to Alim: students, admissions, staff and accounts.',
        ],
        'coaching' => [
            'name' => 'Coaching centre',
            'description' => 'Courses in terms and batches: students, admissions and accounts.',
        ],
    ],

];
