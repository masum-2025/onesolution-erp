<?php

use Database\Seeders\DemoHealthSeeder;

/*
|--------------------------------------------------------------------------
| Sector packages (data, not code)
|--------------------------------------------------------------------------
|
| What a new company of a sector starts with. Applied once when the company
| is created (ApplySectorPackage), as ordinary company-level data, so all of
| it stays editable:
|
| group:          the sector it belongs to on the website and in the add-on
|                 store (SHOW-1): education has school, college, madrasa…
|                 Names in lang/{locale}/packaging.php "sector_groups.{key}".
| modules:        turned on at the company when the plan includes them;
|                 the rest are shown as "available on a higher plan".
| rules:          company-level rule values [key, value, mode = set].
| role_templates: roles cloned from database/seeders/data/role-templates.php.
| demo_seeder:    optional seeder class for local demo data.
|
| The keys are the only valid `sector_key` values. A new sector = a new entry
| here + its names in lang/{locale}/packaging.php "sectors.{key}".
|
*/

return [
    [
        'key' => 'general',
        'group' => 'general',
        // What the website's "Any business" card promises (SHOW-5e): HR, attendance, leave, payroll, books, CRM, projects.
        'modules' => ['hrm', 'attendance', 'leave', 'payroll', 'accounting', 'crm', 'projects', 'fixed_assets'],
        'rules' => [],
        'role_templates' => ['administrator', 'manager', 'staff', 'sales_person', 'sales_manager'],
    ],
    [
        'key' => 'school',
        'group' => 'education',
        'modules' => ['education', 'education_exams', 'education_fees', 'education_lectures', 'timetable', 'online_exam', 'lesson_plans', 'library', 'notices', 'calendar', 'recognition', 'student_attendance', 'hrm', 'attendance', 'payroll', 'accounting', 'fixed_assets'],
        'rules' => [
            // School days start early and buses run late: a short grace period.
            ['key' => 'attendance.late_grace_minutes', 'value' => 10],
            ['key' => 'hrm.probation_days', 'value' => 180],
            ['key' => 'accounting.chart_template', 'value' => 'school'],
            // Children are young: their guardians rate the teachers.
            ['key' => 'teacher_feedback.who_rates', 'value' => 'guardians'],
        ],
        'role_templates' => ['principal', 'teacher', 'office_staff', 'accountant', 'finance_approver'],
    ],
    // Other education institutions: the same module, their own structure from a preset
    // (Education > presets); the school chart of accounts fits them (fees, salaries).
    [
        'key' => 'college',
        'group' => 'education',
        'modules' => ['education', 'education_exams', 'education_fees', 'education_lectures', 'timetable', 'online_exam', 'lesson_plans', 'library', 'notices', 'calendar', 'recognition', 'student_attendance', 'course_registration', 'hrm', 'attendance', 'payroll', 'accounting', 'fixed_assets'],
        'rules' => [
            ['key' => 'hrm.probation_days', 'value' => 180],
            ['key' => 'accounting.chart_template', 'value' => 'school'],
            // A campus look for the website, with the academic calendar on its home page.
            ['key' => 'edu_website.default_template', 'value' => 'campus'],
            ['key' => 'edu_website.starter_blocks', 'value' => ['hero', 'notices', 'calendar', 'contact']],
        ],
        'role_templates' => ['principal', 'teacher', 'office_staff', 'accountant', 'finance_approver'],
    ],
    [
        'key' => 'university',
        'group' => 'education',
        'modules' => ['education', 'education_exams', 'education_fees', 'education_lectures', 'timetable', 'online_exam', 'lesson_plans', 'library', 'notices', 'calendar', 'recognition', 'student_attendance', 'course_registration', 'hrm', 'attendance', 'payroll', 'accounting', 'fixed_assets'],
        'rules' => [
            // Each lecturer takes their own class's attendance.
            ['key' => 'student_attendance.by_period', 'value' => true],
            ['key' => 'hrm.probation_days', 'value' => 180],
            ['key' => 'accounting.chart_template', 'value' => 'school'],
            // Lecturers see every student of their campus; there are no class teachers.
            ['key' => 'education.teacher_scope', 'value' => 'all'],
            // Credit-weighted grade points, no merit positions.
            ['key' => 'education_exams.gpa_by_credits', 'value' => true],
            ['key' => 'education_exams.show_rank', 'value' => false],
            ['key' => 'edu_website.default_template', 'value' => 'campus'],
            ['key' => 'edu_website.starter_blocks', 'value' => ['hero', 'notices', 'calendar', 'contact']],
        ],
        'role_templates' => ['registrar', 'teacher', 'office_staff', 'accountant', 'finance_approver'],
    ],
    [
        'key' => 'madrasa',
        'group' => 'education',
        'modules' => ['education', 'education_exams', 'education_fees', 'education_lectures', 'timetable', 'online_exam', 'lesson_plans', 'library', 'notices', 'calendar', 'recognition', 'student_attendance', 'hrm', 'attendance', 'payroll', 'accounting', 'fixed_assets'],
        'rules' => [
            ['key' => 'attendance.late_grace_minutes', 'value' => 10],
            ['key' => 'accounting.chart_template', 'value' => 'school'],
            ['key' => 'teacher_feedback.who_rates', 'value' => 'guardians'],
            // The Hijri date beside the Bangla date in the calendar (EDU-10).
            ['key' => 'calendar.extra_dates', 'value' => ['bangla', 'hijri']],
            // The madrasa look, with the head's message on the home page.
            ['key' => 'edu_website.default_template', 'value' => 'madrasa'],
            ['key' => 'edu_website.starter_blocks', 'value' => ['hero', 'message', 'notices', 'contact']],
        ],
        'role_templates' => ['principal', 'teacher', 'office_staff', 'accountant', 'finance_approver'],
    ],
    [
        'key' => 'coaching',
        'group' => 'education',
        'modules' => ['education', 'education_exams', 'education_fees', 'education_lectures', 'timetable', 'online_exam', 'lesson_plans', 'library', 'notices', 'calendar', 'recognition', 'student_attendance', 'hrm', 'attendance', 'accounting', 'fixed_assets'],
        'rules' => [
            ['key' => 'accounting.chart_template', 'value' => 'school'],
            ['key' => 'education.teacher_scope', 'value' => 'all'],
            ['key' => 'edu_website.default_template', 'value' => 'minimal'],
        ],
        'role_templates' => ['administrator', 'teacher', 'office_staff', 'accountant'],
    ],
    [
        'key' => 'factory',
        'group' => 'manufacturing',
        'modules' => ['hrm', 'attendance', 'payroll', 'inventory', 'crm', 'factory_erp', 'accounting', 'fixed_assets'],
        'rules' => [
            ['key' => 'attendance.late_grace_minutes', 'value' => 5],
            ['key' => 'accounting.chart_template', 'value' => 'factory'],
        ],
        'role_templates' => ['administrator', 'manager', 'hr_officer', 'accountant', 'finance_approver', 'staff', 'merchandiser', 'production_manager', 'line_supervisor', 'qc_inspector', 'packing_supervisor', 'commercial_officer', 'store_keeper'],
    ],
    [
        // A factory that makes to buyers' orders, with the modules for that on from the start.
        'key' => 'garments',
        'group' => 'manufacturing',
        'modules' => ['hrm', 'attendance', 'payroll', 'inventory', 'crm', 'procurement', 'factory_erp', 'merchandising', 'product_dev', 'production_planning', 'accounting', 'fixed_assets'],
        'rules' => [
            ['key' => 'attendance.late_grace_minutes', 'value' => 5],
            ['key' => 'accounting.chart_template', 'value' => 'factory'],
        ],
        'role_templates' => ['administrator', 'manager', 'hr_officer', 'accountant', 'finance_approver', 'staff', 'merchandiser', 'production_manager', 'line_supervisor', 'qc_inspector', 'packing_supervisor', 'commercial_officer', 'store_keeper'],
    ],
    [
        'key' => 'retail',
        'group' => 'trade',
        'modules' => ['inventory', 'pos', 'crm', 'accounting', 'hrm', 'fixed_assets'],
        'rules' => [
            ['key' => 'accounting.chart_template', 'value' => 'retail'],
        ],
        'role_templates' => ['administrator', 'manager', 'accountant', 'staff', 'store_keeper', 'cashier', 'shop_supervisor', 'sales_person', 'sales_manager'],
    ],
    [
        'key' => 'pharmacy',
        'group' => 'healthcare',
        'modules' => ['inventory', 'pos', 'pharmacy', 'crm', 'accounting', 'fixed_assets'],
        'rules' => [
            ['key' => 'accounting.chart_template', 'value' => 'pharmacy'],
        ],
        'role_templates' => ['administrator', 'manager', 'accountant', 'pharmacist', 'cashier', 'store_keeper'],
    ],
    [
        'key' => 'diagnostic',
        'group' => 'healthcare',
        'modules' => ['patients', 'patient_billing', 'diagnostics', 'accounting', 'hrm', 'attendance', 'fixed_assets'],
        'rules' => [
            ['key' => 'accounting.chart_template', 'value' => 'diagnostic'],
        ],
        'role_templates' => ['administrator', 'manager', 'accountant', 'receptionist', 'billing_officer', 'lab_technician', 'pathologist', 'hr_officer'],
        'demo_seeder' => DemoHealthSeeder::class,
    ],
    [
        'key' => 'hospital',
        'group' => 'healthcare',
        'modules' => ['patients', 'patient_billing', 'diagnostics', 'outpatient', 'inpatient', 'inventory', 'pos', 'pharmacy', 'accounting', 'hrm', 'attendance', 'payroll', 'fixed_assets'],
        'rules' => [
            ['key' => 'accounting.chart_template', 'value' => 'hospital'],
            // Doctors see the patients they care for; the desk and the admins see all.
            ['key' => 'patients.doctor_sees', 'value' => 'own'],
        ],
        'role_templates' => ['administrator', 'manager', 'accountant', 'hr_officer', 'store_keeper', 'doctor', 'nurse', 'receptionist', 'billing_officer', 'lab_technician', 'pathologist', 'ward_incharge', 'pharmacist'],
        'demo_seeder' => DemoHealthSeeder::class,
    ],
    [
        // A company selling through distributors, dealers and retailers (FMCG, cement, paint, agro inputs …).
        'key' => 'distribution',
        'group' => 'trade',
        'modules' => ['inventory', 'crm', 'accounting', 'dealer_network', 'dealer_sales', 'trade_schemes', 'hrm', 'attendance', 'field_force', 'fixed_assets'],
        'rules' => [
            ['key' => 'accounting.chart_template', 'value' => 'retail'],
        ],
        'role_templates' => ['administrator', 'manager', 'accountant', 'staff', 'store_keeper', 'sales_manager', 'sales_person', 'distribution_manager', 'territory_officer', 'field_sales_rep', 'credit_controller'],
    ],
    [
        // A vehicle or electronics brand / showroom with sub-dealers (serials, warranty and service come in later steps).
        'key' => 'vehicle_dealer',
        'group' => 'trade',
        'modules' => ['inventory', 'pos', 'crm', 'accounting', 'dealer_network', 'dealer_sales', 'trade_schemes', 'hrm', 'fixed_assets'],
        'rules' => [
            ['key' => 'accounting.chart_template', 'value' => 'retail'],
        ],
        'role_templates' => ['administrator', 'manager', 'accountant', 'staff', 'store_keeper', 'cashier', 'sales_manager', 'sales_person', 'distribution_manager', 'territory_officer', 'credit_controller'],
    ],
];
