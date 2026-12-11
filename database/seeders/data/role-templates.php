<?php

/*
|--------------------------------------------------------------------------
| Role templates (data, not code)
|--------------------------------------------------------------------------
|
| Organizations clone these into their own roles and adjust them. Patterns:
| "payroll.*", "*.view", "!payroll.approve" (remove). Permissions of modules
| that do not exist yet are simply skipped. A template never holds both
| permissions of a separation-of-duties pair (checked when cloning).
|
| sector: null = every sector; otherwise a sector key (e.g. school).
| Names and descriptions: lang/{locale}/access.php "templates.{key}".
|
*/

return [

    // ── Every sector ─────────────────────────────────────────────────────
    [
        'key' => 'administrator',
        'sector' => null,
        'permissions' => [
            'organizations.*', 'members.manage', 'roles.manage', 'modules.manage', 'rules.edit.*', 'addons.buy',
            '*.view', '*.manage', '*.use', '*.export',
            // Phase 8-1: ask for / approve a member's two-step sign-in reset (two different admins).
            'security.mfa_reset',
            // Letters: design, issue, salary in letters (not covered by *.manage).
            'letters.*',
            // Fixed assets (EDU-15): hand over, depreciate, ask and approve disposals (never one's own).
            'fixed_assets.assign', 'fixed_assets.depreciate', 'fixed_assets.dispose', 'fixed_assets.approve',
            // Recognition (EDU-16): approve someone else's cash award (not covered by *.manage).
            'recognition.approve',
            // Field force: the visits of the sales representatives.
            'field_force.supervise',
        ],
    ],
    [
        'key' => 'manager',
        'sector' => null,
        'permissions' => ['*.view', '*.manage', '*.use', '*.export', 'leave.approve', 'leave.request', 'expenses.approve', 'expenses.claim', 'recruitment.interview', 'appraisals.review', 'appraisals.self', '!appraisals.view', '!appraisals.manage', '!letters.view', 'field_force.supervise', '!modules.manage', '!roles.manage', '!members.manage', '!organizations.manage'],
    ],
    [
        'key' => 'staff',
        'sector' => null,
        // Staff work on the project tasks they are given (SHOW-5e).
        'permissions' => ['*.view', '*.use', 'leave.request', 'expenses.claim', 'appraisals.self', 'projects.work', '!recruitment.view', '!appraisals.view', '!letters.view'],
    ],
    [
        'key' => 'accountant',
        'sector' => null,
        'permissions' => ['accounting.view', 'accounting.post', 'accounting.manage', 'accounting.sell', 'accounting.buy', 'accounting.tax', 'accounting.reconcile', 'payroll.view', 'payroll.run', 'payroll.export', 'custom_reports.view', 'education_fees.view', 'education_fees.bill', 'education_fees.collect', 'expenses.pay', 'expenses.claim', 'fixed_assets.view', 'fixed_assets.depreciate', 'fixed_assets.dispose'],
    ],
    [
        'key' => 'finance_approver',
        'sector' => null,
        'permissions' => ['accounting.view', 'accounting.approve', 'accounting.close', 'payroll.view', 'payroll.approve', 'inventory.view', 'inventory.approve', 'rules.approve', 'custom_reports.view', 'education_fees.view', 'education_fees.approve', 'education_fees.void', 'expenses.pay', 'fixed_assets.view', 'fixed_assets.approve'],
    ],
    [
        'key' => 'hr_officer',
        'sector' => null,
        'permissions' => ['hrm.*', 'attendance.*', 'leave.*', 'zkteco.*', 'recruitment.*', 'appraisals.*', 'letters.*', 'payroll.view', 'members.manage'],
    ],
    [
        'key' => 'store_keeper',
        'sector' => null,
        // In a factory the store keeper also gives materials to orders on the floor (nothing where Factory ERP is off).
        'permissions' => ['inventory.view', 'inventory.manage', 'factory_erp.view', 'factory_erp.issue', 'fixed_assets.view', 'fixed_assets.manage', 'fixed_assets.assign', 'fixed_assets.dispose',
            // Receives purchase orders at the gate (goods received notes).
            'procurement.view', 'procurement.receive'],
    ],
    // ── Factory ──────────────────────────────────────────────────────────
    [
        'key' => 'merchandiser',
        'sector' => 'factory',
        // Buyers live in CRM; styles, bills of materials and orders in Factory ERP; inquiries, quotations
        // and TNA in Merchandising; samples, tech packs and cost sheets in Product development (SHOW-5d).
        'permissions' => ['factory_erp.view', 'factory_erp.merchandise', 'crm.view', 'crm.manage', 'inventory.view',
            'merchandising.view', 'merchandising.manage', 'merchandising.tna', 'product_dev.view', 'product_dev.manage', 'product_dev.cost',
            'procurement.view', 'procurement.request', 'production_planning.view'],
    ],
    [
        'key' => 'production_manager',
        'sector' => 'factory',
        // Also plans the lines and asks for the materials a plan is short of (SHOW-5d).
        'permissions' => ['factory_erp.view', 'factory_erp.produce', 'factory_erp.subcontract', 'factory_erp.pack', 'factory_erp.manage', 'inventory.view', 'hrm.view', 'attendance.view',
            'production_planning.view', 'production_planning.plan', 'production_planning.manage', 'merchandising.view', 'merchandising.tna', 'product_dev.view', 'procurement.view', 'procurement.request'],
    ],
    [
        'key' => 'line_supervisor',
        'sector' => 'factory',
        // Writes a sewing line's output from a phone on the floor, without a network too.
        'permissions' => ['factory_erp.view', 'factory_erp.produce', 'offline_mode.use'],
    ],
    [
        'key' => 'qc_inspector',
        'sector' => 'factory',
        // Checks pieces at the end of lines and does final inspections.
        'permissions' => ['factory_erp.view', 'factory_erp.qc'],
    ],
    [
        'key' => 'packing_supervisor',
        'sector' => 'factory',
        // Makes packing lists, packs and labels cartons (finishing), from a tablet on the floor too.
        'permissions' => ['factory_erp.view', 'factory_erp.pack', 'offline_mode.use'],
    ],
    [
        'key' => 'commercial_officer',
        'sector' => 'factory',
        // Export desk: buyers' L/Cs, BTB L/Cs for suppliers (Accounting vendors), amendments, permits.
        // Also buys: quotes from suppliers, purchase orders and the suppliers' bills (SHOW-5d).
        'permissions' => ['factory_erp.view', 'factory_erp.merchandise', 'factory_erp.commercial', 'crm.view', 'procurement.view', 'accounting.view',
            'procurement.manage', 'merchandising.view', 'accounting.buy'],
    ],

    // ── Dealer and distribution network ───────────────────────────────────
    [
        'key' => 'distribution_manager',
        'sector' => null,
        // Runs the whole network: territories, tiers, staff on territories; approves dealers.
        'permissions' => ['dealer_network.view', 'dealer_network.view_all', 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage', 'dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'trade_schemes.view', 'trade_schemes.approve', 'field_force.supervise', 'crm.view'],
    ],
    [
        'key' => 'trade_marketing_manager',
        'sector' => null,
        // Makes trade schemes and keeps the trade budgets; someone else approves the schemes.
        'permissions' => ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'trade_schemes.view', 'trade_schemes.edit', 'trade_schemes.budget', 'inventory.view'],
    ],
    [
        'key' => 'territory_officer',
        'sector' => null,
        // Adds and looks after the dealers and outlets of their own territories; takes their orders and returns; sees the visits made there.
        'permissions' => ['dealer_network.view', 'dealer_network.edit', 'dealer_sales.view', 'dealer_sales.edit', 'field_force.visit', 'field_force.supervise', 'crm.view'],
    ],
    [
        'key' => 'field_sales_rep',
        'sector' => null,
        // Visits the outlets of their own territories, on the timer, also without a network. Cannot change an outlet (or its saved point).
        'permissions' => ['dealer_network.view', 'attendance.punch', 'field_force.visit', 'offline_mode.use'],
    ],
    [
        'key' => 'depot_keeper',
        'sector' => null,
        // Sends confirmed dealer orders out of the depot.
        'permissions' => ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'dealer_sales.deliver', 'inventory.view'],
    ],
    [
        'key' => 'credit_controller',
        'sector' => null,
        // Watches dealer credit: asks for limits and holds, approves others' requests, keeps security deposits, collects and clears dealer money.
        'permissions' => ['dealer_network.view', 'dealer_network.view_all', 'dealer_sales.view', 'dealer_sales.edit', 'dealer_sales.approve', 'dealer_sales.deposits', 'dealer_sales.collect', 'dealer_sales.clear', 'trade_schemes.view', 'trade_schemes.settle', 'accounting.view'],
    ],
    [
        'key' => 'cashier',
        'sector' => null,
        'permissions' => ['pos.view', 'pos.sell', 'inventory.view'],
    ],
    [
        'key' => 'shop_supervisor',
        'sector' => null,
        'permissions' => ['pos.view', 'pos.supervise', 'pos.manage', 'inventory.view', 'crm.view'],
    ],
    [
        'key' => 'sales_person',
        'sector' => null,
        'permissions' => ['crm.view', 'crm.edit', 'inventory.view'],
    ],
    [
        'key' => 'sales_manager',
        'sector' => null,
        'permissions' => ['crm.view', 'crm.edit', 'crm.manage', 'crm.export', 'inventory.view'],
    ],

    // ── Health (pharmacy, diagnostic centre, hospital) ───────────────────
    // Used by more than one health sector, so not tied to one.
    [
        'key' => 'doctor',
        'sector' => null,
        // Sees and treats patients, writes prescriptions and round notes, orders tests.
        'permissions' => ['patients.view', 'patients.treat', 'outpatient.view', 'outpatient.consult', 'inpatient.view', 'inpatient.round', 'diagnostics.view', 'diagnostics.order', 'pharmacy.view'],
    ],
    [
        'key' => 'nurse',
        'sector' => null,
        'permissions' => ['patients.view', 'inpatient.view', 'inpatient.nurse', 'outpatient.view'],
    ],
    [
        'key' => 'receptionist',
        'sector' => null,
        // The front desk: registers patients, books serials, admits, orders tests and takes the money for them.
        'permissions' => ['patients.view', 'patients.register', 'outpatient.view', 'outpatient.book', 'inpatient.view', 'inpatient.admit', 'diagnostics.view', 'diagnostics.order', 'patient_billing.view', 'patient_billing.collect'],
    ],
    [
        'key' => 'billing_officer',
        'sector' => null,
        'permissions' => ['patient_billing.view', 'patient_billing.collect', 'patient_billing.close_day', 'patients.view', 'outpatient.view', 'inpatient.view', 'diagnostics.view'],
    ],
    [
        'key' => 'lab_technician',
        'sector' => null,
        'permissions' => ['diagnostics.view', 'diagnostics.collect', 'diagnostics.result', 'patients.view'],
    ],
    [
        'key' => 'pathologist',
        'sector' => null,
        // Checks and signs reports, then hands them over.
        'permissions' => ['diagnostics.view', 'diagnostics.result', 'diagnostics.verify', 'diagnostics.deliver', 'patients.view', 'patients.treat'],
    ],
    [
        'key' => 'ward_incharge',
        'sector' => null,
        'permissions' => ['inpatient.view', 'inpatient.admit', 'inpatient.nurse', 'inpatient.discharge', 'patients.view', 'patient_billing.view'],
    ],
    [
        'key' => 'pharmacist',
        'sector' => null,
        // Sells and dispenses, keeps the medicine list and stock and the controlled-drug register; approvals stay with a manager.
        'permissions' => ['pharmacy.view', 'pharmacy.sell', 'pharmacy.manage', 'pharmacy.controlled', 'pos.view', 'pos.sell', 'inventory.view', 'inventory.manage', 'patients.view'],
    ],

    // ── School ───────────────────────────────────────────────────────────
    [
        'key' => 'principal',
        'sector' => 'school',
        'permissions' => [
            '*.view', 'hrm.manage', 'attendance.manage', 'leave.manage', 'leave.approve', 'zkteco.manage', 'members.manage', 'rules.approve', 'payroll.approve', 'accounting.approve',
            'education.manage', 'education.view_sensitive', 'education.approve_promotion', 'education.issue_documents',
            'course_registration.manage', 'course_registration.approve', 'course_registration.record_outcome',
            'education_fees.configure', 'education_fees.approve',
            'education_exams.manage', 'education_exams.moderate', 'education_exams.publish', 'education_exams.correct',
            'education_lectures.manage', 'teacher_feedback.manage', 'teacher_feedback.view_results', 'student_attendance.take', 'student_attendance.manage',
            'online_exam.manage', 'online_exam.mark', 'lesson_plans.manage', 'calendar.manage', 'calendar.holidays', 'library.manage', 'library.desk', 'library.waive',
            'fixed_assets.manage', 'fixed_assets.assign', 'fixed_assets.approve',
            'recognition.manage', 'recognition.approve',
            'edu_website.manage', 'edu_website.publish', 'edu_website.enquiries',
            'expenses.approve', 'expenses.manage', 'expenses.claim',
            'recruitment.manage', 'recruitment.interview', 'recruitment.hire',
            'appraisals.manage', 'appraisals.review', 'appraisals.self',
            'letters.design', 'letters.issue',
        ],
    ],
    [
        'key' => 'teacher',
        'sector' => 'school',
        // Students of their own sections only (rule education.teacher_scope).
        'permissions' => ['attendance.view', 'attendance.manage', 'hrm.view', 'education.view', 'course_registration.view', 'education_exams.view', 'education_exams.enter_marks', 'education_lectures.view', 'education_lectures.post', 'online_exam.view', 'online_exam.write', 'lesson_plans.view', 'lesson_plans.plan', 'calendar.view', 'teacher_feedback.view_own', 'student_attendance.view', 'student_attendance.take', 'leave.request', 'expenses.claim', 'appraisals.self'],
    ],
    [
        'key' => 'office_staff',
        'sector' => 'school',
        'permissions' => ['*.view', 'crm.manage', 'inventory.manage', 'accounting.post', 'accounting.sell', 'education.admit', 'education.edit_students', 'education.promote', 'education.issue_documents', 'course_registration.register', 'education_fees.bill', 'education_fees.concede', 'education_fees.scholarships', 'education_fees.collect', 'library.desk', 'library.manage', 'fixed_assets.manage', 'fixed_assets.assign', 'fixed_assets.dispose', 'leave.request', 'edu_website.manage', 'edu_website.enquiries', 'expenses.claim', 'appraisals.self', '!recruitment.view', '!appraisals.view', '!letters.view'],
    ],

    // ── University ───────────────────────────────────────────────────────
    [
        'key' => 'registrar',
        'sector' => 'university',
        'permissions' => [
            '*.view', '!recruitment.view', '!appraisals.view', '!letters.view', 'appraisals.self', 'members.manage', 'education.manage', 'education.admit', 'education.edit_students',
            'education.view_sensitive', 'education.promote', 'education.issue_documents', 'crm.manage',
            'course_registration.manage', 'course_registration.register', 'course_registration.approve', 'course_registration.record_outcome',
            'education_fees.configure', 'education_fees.bill', 'education_fees.concede', 'education_fees.scholarships',
            'education_exams.manage', 'education_exams.publish', 'education_lectures.manage', 'teacher_feedback.manage', 'teacher_feedback.view_results',
            'online_exam.manage', 'online_exam.mark', 'lesson_plans.manage', 'calendar.manage', 'calendar.holidays', 'library.manage', 'library.desk', 'library.waive',
            'fixed_assets.manage', 'fixed_assets.assign', 'fixed_assets.approve',
            'recognition.manage', 'recognition.approve',
            'student_attendance.take', 'student_attendance.manage',
        ],
    ],

];
