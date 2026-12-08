<?php

return [

    'errors' => [
        'role_not_found' => 'Role not found. It may have been deleted, or it belongs to another unit.',
        'template_not_found' => 'This role template is not available for your sector. Choose another template.',
        'cannot_grant' => 'You cannot give permissions you do not hold yourself: :permissions. Ask someone who holds them.',
        'module_disabled' => 'These permissions belong to a module that is turned off here: :permissions. Turn the module on first.',
        'separation_of_duties' => 'One person cannot hold both ":first" and ":second". Give them to different people.',
        'separation_of_duties_members' => 'This change would give :count member(s) both ":first" and ":second". Change their roles first.',
        'role_in_use' => 'This role is still given to :count member(s). Remove it from them first, then delete it.',
        'version_conflict' => 'Someone else changed this role while you were editing. Reload it to see their changes, then apply yours again.',
        'role_not_usable' => 'One of the roles cannot be used here. Only roles of this unit or the units above it can be given.',
        'portal_membership' => 'Portal members (parents, customers, patients) cannot hold staff roles.',
        'own_roles' => 'You cannot change your own roles. Ask another administrator to do it.',
        'owner_only' => 'Only an owner can make someone an owner or change an owner.',
    ],

    // Why an action was refused (SHOW-4).
    'refused' => [
        'missing' => 'You need the permission :permissions. Ask an owner or administrator to add it to your role in "Roles & permissions".',
        'missing_any' => 'You need one of these permissions: :permissions. Ask an owner or administrator to add one to your role in "Roles & permissions".',
        'outside_unit' => 'This belongs to a unit outside :organization, where you are working now. Ask an administrator of that unit, or switch to it if you work there too.',
        'separated' => 'You cannot use ":permission": one person may not hold both it and ":other". Ask an owner or administrator to give them to different people.',
        'separated_owner' => 'You cannot use ":permission": one person may not hold both it and ":other", so an owner does not get them automatically. Give them to two different people in "Roles & permissions".',
    ],

    'validation' => [
        'name_required' => 'Enter a name for the role in at least one language.',
        'unknown_permission' => 'This permission does not exist. Reload the page and choose again.',
        'permissions_or_template' => 'Choose the permissions for the role, or start from a template.',
    ],

    'messages' => [
        'role_created' => 'Role created.',
        'role_saved' => 'Role saved.',
        'role_deleted' => 'Role deleted.',
    ],

    // Permission groups of the platform itself (modules use their own names).
    'groups' => [
        'organization' => 'Organization',
        'people' => 'People and roles',
        'setup' => 'Setup',
        'security' => 'Security and data',
        'billing' => 'Billing',
    ],

    'permissions' => [
        'organizations_manage' => 'Add and edit units',
        'organizations_move' => 'Move units in the structure',
        'members_manage' => 'Add members and give roles',
        'roles_manage' => 'Create and edit roles',
        'modules_manage' => 'Turn modules on and off',
        'rules_approve' => 'Approve setting changes',
        'rules_edit' => 'Edit :module settings',
        'support_approve' => 'Approve support access',
        'security_mfa_reset' => 'Reset members\' two-step sign-in',
        'audit_view' => 'View the audit log',
        'data_export' => 'Export all data',
        'billing_view' => 'See plan and invoices',
        'billing_manage' => 'Buy and pay for the plan',
        'addons_buy' => 'Try, buy and cancel add-on modules',
        'branding_manage' => 'Change the organization\'s brand',
    ],

    'templates' => [
        'administrator' => [
            'name' => 'Administrator',
            'description' => 'Runs the unit: structure, people, roles, modules and settings.',
        ],
        'manager' => [
            'name' => 'Manager',
            'description' => 'Works with every module, without changing people, roles or modules.',
        ],
        'staff' => [
            'name' => 'Staff',
            'description' => 'Views information and uses everyday tools.',
        ],
        'accountant' => [
            'name' => 'Accountant',
            'description' => 'Posts journals and runs payroll. Someone else approves them.',
        ],
        'finance_approver' => [
            'name' => 'Finance approver',
            'description' => 'Approves journals, payroll, stock adjustments and setting changes prepared by others.',
        ],
        'hr_officer' => [
            'name' => 'HR officer',
            'description' => 'Manages employees and attendance, and adds members.',
        ],
        'store_keeper' => [
            'name' => 'Store keeper',
            'description' => 'Keeps the item list, receives, issues, transfers and counts stock.',
        ],
        'merchandiser' => [
            'name' => 'Merchandiser',
            'description' => 'Keeps buyers (CRM), styles with their bills of materials, and buyers\' orders.',
        ],
        'production_manager' => [
            'name' => 'Production manager',
            'description' => 'Follows orders, materials and the floor.',
        ],
        'line_supervisor' => [
            'name' => 'Line supervisor',
            'description' => 'Writes what a sewing line makes every hour.',
        ],
        'qc_inspector' => [
            'name' => 'QC inspector',
            'description' => 'Checks pieces at the end of lines and does final inspections.',
        ],
        'packing_supervisor' => [
            'name' => 'Packing supervisor',
            'description' => 'Makes packing lists, packs cartons and prints their labels.',
        ],
        'commercial_officer' => [
            'name' => 'Commercial officer',
            'description' => 'Handles buyers\' L/Cs, opens back-to-back L/Cs for suppliers, asks for amendments and keeps export permits.',
        ],
        'distribution_manager' => [
            'name' => 'Distribution manager',
            'description' => 'Sets up territories and dealer tiers, puts staff on territories and approves dealers.',
        ],
        'territory_officer' => [
            'name' => 'Territory officer',
            'description' => 'Adds and looks after the dealers and outlets of their own territories, sends them for approval, takes their orders and returns, and sees the visits made there.',
        ],
        'field_sales_rep' => [
            'name' => 'Field sales representative',
            'description' => 'Visits the outlets of their own territories with the attendance timer running, also without a network.',
        ],
        'trade_marketing_manager' => [
            'name' => 'Trade marketing manager',
            'description' => 'Makes trade schemes (discounts, free goods, cash-back) and keeps the trade budgets; someone else approves the schemes.',
        ],
        'depot_keeper' => [
            'name' => 'Depot keeper',
            'description' => 'Sends confirmed dealer orders out of the depot: stock goes out and the invoice is written.',
        ],
        'credit_controller' => [
            'name' => 'Credit controller',
            'description' => "Watches dealers' credit: asks for limits, days and holds, approves others' requests and keeps security deposits.",
        ],
        'doctor' => [
            'name' => 'Doctor',
            'description' => 'Sees patients, writes prescriptions and round notes, orders tests.',
        ],
        'nurse' => [
            'name' => 'Nurse',
            'description' => 'Writes vitals, nursing notes and medicines given on the ward.',
        ],
        'receptionist' => [
            'name' => 'Receptionist',
            'description' => 'Registers patients, books serials, admits and takes payment at the desk.',
        ],
        'billing_officer' => [
            'name' => 'Billing officer',
            'description' => 'Takes payments on patients\' bills and closes the cash day.',
        ],
        'lab_technician' => [
            'name' => 'Lab technician',
            'description' => 'Collects samples and enters test results.',
        ],
        'pathologist' => [
            'name' => 'Pathologist',
            'description' => 'Checks and signs lab reports, then hands them over.',
        ],
        'ward_incharge' => [
            'name' => 'Ward in-charge',
            'description' => 'Runs the ward: beds, admissions, nursing and discharge.',
        ],
        'pharmacist' => [
            'name' => 'Pharmacist',
            'description' => 'Sells and dispenses medicines, keeps stock and the controlled-drug register.',
        ],
        'cashier' => [
            'name' => 'Cashier',
            'description' => 'Opens and closes a till shift and sells at the counter.',
        ],
        'shop_supervisor' => [
            'name' => 'Shop supervisor',
            'description' => 'Sets up counters, approves returns, big discounts and cash differences.',
        ],
        'sales_person' => [
            'name' => 'Sales person',
            'description' => 'Adds contacts and deals, follows up, makes estimates and quotations.',
        ],
        'sales_manager' => [
            'name' => 'Sales manager',
            'description' => 'Runs the sales team: pipelines, extra fields, the follow-ups of everyone, contact exports.',
        ],
        'principal' => [
            'name' => 'Principal',
            'description' => 'Oversees the school and approves payroll, accounts and settings.',
        ],
        'teacher' => [
            'name' => 'Teacher',
            'description' => 'Takes attendance, sees staff information and the students of their own sections.',
        ],
        'office_staff' => [
            'name' => 'Office staff',
            'description' => 'Takes admissions, keeps student records, stock and day-to-day account entries.',
        ],
        'registrar' => [
            'name' => 'Registrar',
            'description' => 'Runs programs, admissions and student records; sees private details.',
        ],
    ],

];
