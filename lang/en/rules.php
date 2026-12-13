<?php

return [

    'errors' => [
        'unknown_rule' => 'This rule does not exist. Check the rule name.',
        'level_not_allowed' => '":rule" cannot be changed at :level level.',
        'invalid_value' => 'The value for ":rule" is not valid. Check the allowed format and range.',
        'invalid_bounds' => 'The limits for ":rule" are not valid. Use min, max and/or allowed.',
        'locked_by_parent' => '":rule" is locked by :by. Ask them to change it.',
        'violates_constraint' => 'The value for ":rule" is outside the limits set by :by. Choose a value inside those limits.',
        'bounds_wider_than_parent' => 'The limits for ":rule" can only be narrower than those set by :by.',
        'not_country_specific' => '":rule" is the same in every country; remove the country.',
        'module_disabled' => 'Turn on the module of ":rule" before changing it.',
        'self_approval' => 'You cannot approve your own change. Ask someone else with the approval permission.',
        'platform_only' => 'This setting is decided for your account by the platform. Contact the platform team to change it.',
        'not_pending' => 'This change is not waiting for approval any more.',
        'value_not_found' => 'That rule change was not found.',
        'nothing_to_reset' => 'This level has no own value to reset; it already uses the inherited value.',
    ],

    'core_module_name' => 'Platform',

    'levels' => [
        'platform' => 'platform',
        'partner' => 'partner',
        'plan' => 'plan',
        'group' => 'group',
        'company' => 'company',
        'branch' => 'branch',
        'department' => 'department',
        'role' => 'role',
        'user' => 'user',
    ],

    'messages' => [
        'pending_approval' => 'Change saved. It takes effect after another owner approves it.',
        'saved' => 'Change saved.',
        'reset' => 'This level now uses the inherited value.',
    ],

    'core' => [
        'ui_shell_template' => [
            'label' => 'App look (sidebar and header)',
            'description' => 'classic = dark sidebar, light = light sidebar. Lock it to give everyone below the same look; otherwise each person can choose their own.',
            'options' => ['classic' => 'Classic (dark sidebar)', 'light' => 'Light (light sidebar)'],
        ],
        'ui_dialog_style' => [
            'label' => 'Window style',
            'description' => 'How forms and details open: center = a box in the middle, panel = a large panel from the side (for long forms), premium = a modern card in the brand colour. Confirmations always open in the middle. Lock it to give everyone below the same style.',
            'options' => ['center' => 'Center box', 'panel' => 'Side panel', 'premium' => 'Premium'],
        ],
        'ui_page_tone' => [
            'label' => 'Page colours (header and body)',
            'description' => 'Colours of the page body and the header above it. Use the allowed list to turn templates on or off for everyone below; lock it to give everyone the same.',
            'options' => ['soft' => 'Light grey', 'white' => 'White', 'slate' => 'Slate', 'brand_wash' => 'Brand tint', 'brand_header' => 'Brand header', 'mint' => 'Green and white'],
        ],
        'ui_dialog_band' => [
            'label' => 'Brand band in side-panel forms',
            'description' => 'The brand band (the colours under the header) below the title of side-panel forms. Shown only when the brand has band colours. Lock it to give everyone the same.',
            'options' => ['on' => 'On', 'off' => 'Off'],
        ],
        'ui_dialog_tone' => [
            'label' => 'Form colours',
            'description' => 'Colours of forms in the side panel: brand tint = a faint wash of the brand colour around a white card, light grey = grey around the card, grey card = white around a light grey card, green and white = light green around the card, one colour = no card. Use the allowed list to turn templates on or off for everyone below; lock it to give everyone the same.',
            'options' => ['brand_wash' => 'Brand tint', 'soft' => 'Light grey', 'grey_card' => 'Grey card', 'mint' => 'Green and white', 'plain' => 'One colour'],
        ],
        'ui_export_formats' => [
            'label' => 'Export formats',
            'description' => 'Which files people may download from module pages: PDF (through printing), Excel (XLSX), CSV, Word (DOCX). Empty: no export.',
        ],
        'ui_print_enabled' => [
            'label' => 'Print',
            'description' => 'Whether module pages offer a print button.',
        ],
        'ui_export_modules_off' => [
            'label' => 'Modules without export',
            'description' => 'Module keys (for example payroll) whose pages offer no export or print; also a platform page (core.roles) or a partner console page (partner.billing).',
        ],
        'ui_export_max_rows' => [
            'label' => 'Rows in one export',
            'description' => 'The most rows one export may hold.',
        ],
        'billing_addons_enabled' => [
            'label' => 'Add-on store open',
            'description' => 'Whether accounts can see and buy modules beyond their plan.',
        ],
        'billing_addon_self_purchase' => [
            'label' => 'Clients buy add-ons themselves',
            'description' => 'Off: only the provider starts add-ons for its clients.',
        ],
        'billing_addon_trial_days' => [
            'label' => 'Add-on trial days',
            'description' => 'How long an add-on can be tried free, once per module (0 = no trial).',
        ],
        'ui_accent' => [
            'label' => 'Highlight color',
            'description' => 'Color of buttons and the selected page. brand = your brand color. Lock it to keep it the same for everyone below.',
            'options' => ['brand' => 'Brand color', 'indigo' => 'Indigo', 'blue' => 'Blue', 'teal' => 'Teal', 'green' => 'Green', 'violet' => 'Violet', 'rose' => 'Rose', 'orange' => 'Orange', 'slate' => 'Slate'],
        ],
        'tenancy_max_depth' => [
            'label' => 'Maximum organization levels',
            'description' => 'How many levels deep an organization tree can go.',
        ],
        'tenancy_allowed_parents' => [
            'label' => 'Allowed organization structure',
            'description' => 'Which type of unit can be placed under which.',
        ],
        'tenancy_token_ttl_minutes' => [
            'label' => 'Sign-in session length (minutes)',
            'description' => 'How long a sign-in stays valid before signing in again.',
        ],
        'modules_purge_delay_days' => [
            'label' => 'Waiting period before deleting module data (days)',
            'description' => 'Days between confirming a data deletion and the deletion itself.',
        ],
        'access_separation_of_duties' => [
            'label' => 'Separation of duties',
            'description' => 'Pairs of permissions one person may not hold together, such as running and approving payroll. Changes need a second person\'s approval.',
        ],
        'plans_max_users' => [
            'label' => 'Staff users included',
            'description' => 'How many owners and staff the whole subscription may have. Portal users do not count. Empty means unlimited.',
        ],
        'plans_max_branches' => [
            'label' => 'Branches included',
            'description' => 'How many branches the whole subscription may have. Empty means unlimited.',
        ],
        'plans_max_storage_mb' => [
            'label' => 'Storage included (MB)',
            'description' => 'File storage for the whole subscription. Empty means unlimited.',
        ],
        'partners_max_clients' => [
            'label' => 'Maximum clients',
            'description' => 'How many client accounts the partner may have. Empty means unlimited.',
        ],
        'partners_allowed_modules' => [
            'label' => 'Modules the partner may offer',
            'description' => 'Module keys the partner may sell to its clients. Empty means every module.',
        ],
        'partners_allowed_countries' => [
            'label' => 'Countries the partner may serve',
            'description' => 'Country codes where the partner\'s clients may be. Empty means every country.',
        ],
        'partners_sub_resellers_allowed' => [
            'label' => 'Sub-resellers allowed',
            'description' => 'Whether the partner may have resellers of its own.',
        ],
        'branding_powered_by_removable' => [
            'label' => '"Powered by" may be hidden',
            'description' => 'Whether the partner may hide the "Powered by" badge.',
        ],
        'branding_show_powered_by' => [
            'label' => 'Show "Powered by"',
            'description' => 'Shows the platform\'s "Powered by" badge in the partner\'s app.',
        ],
        'partners_suspension_grace_days' => [
            'label' => 'Grace period after suspension (days)',
            'description' => 'While a partner is suspended, its clients can still read and export their data for this many days; after that, export only.',
        ],
        'support_max_duration_minutes' => [
            'label' => 'Longest support access (minutes)',
            'description' => 'How long an approved support access may last before it ends by itself.',
        ],
        'support_auto_approve_severities' => [
            'label' => 'Support requests approved without a person',
            'description' => 'Support requests of these urgency levels are let in at once. Empty means someone always approves.',
            'options' => ['critical' => 'Critical', 'high' => 'High', 'normal' => 'Normal', 'low' => 'Low'],
        ],
        'exports_retention_days' => [
            'label' => 'Keep data exports for (days)',
            'description' => 'How long a finished data export stays available to download.',
        ],
        'billing_partner_currency' => [
            'label' => 'Partner billing currency',
            'description' => 'The currency wholesale invoices and commission payouts to this partner are in (ISO code, e.g. USD).',
        ],
        'partners_revenue_share_bp' => [
            'label' => 'Partner revenue share (basis points)',
            'description' => 'The partner\'s share of each revenue-share invoice, before tax. 3000 = 30%.',
        ],
        'billing_tax_rate_bp' => [
            'label' => 'Tax on invoices (basis points)',
            'description' => 'VAT or sales tax added to invoices. 1500 = 15%. Set per country.',
        ],
        'billing_payment_terms_days' => [
            'label' => 'Payment terms (days)',
            'description' => 'How many days after issue an invoice is due.',
        ],
        'billing_payment_gateways' => [
            'label' => 'Online payment gateways',
            'description' => 'Which gateways people can pay through, per country.',
        ],
        'billing_checkout_expiry_minutes' => [
            'label' => 'Unfinished payment expires after (minutes)',
            'description' => 'A payment not completed at the gateway within this time is given up.',
        ],
        'billing_renewal_notice_days' => [
            'label' => 'Renewal invoice before period end (days)',
            'description' => 'How many days before a self-serve period ends its renewal invoice is issued.',
        ],
        'billing_overdue_reminder_days' => [
            'label' => 'Overdue reminders (days after due date)',
            'description' => 'On which days after the due date a payment reminder is sent.',
        ],
        'billing_overdue_grace_days' => [
            'label' => 'Grace period before read-only (days)',
            'description' => 'How many days after the due date an unpaid self-serve workspace keeps working before it becomes read-only. Data is never deleted.',
        ],
        'mail_custom_domain_allowed' => [
            'label' => 'Own sending domain allowed',
            'description' => 'Whether the partner may send email from its own domain once its DNS records check out.',
        ],
        'mail_company_smtp_allowed' => [
            'label' => 'Own mail server for companies allowed',
            'description' => 'Whether a client company may send its notices (attendance, leave, pay…) through its own mail server, from its own address.',
        ],
        'notifications_sms_enabled' => [
            'label' => 'Send SMS',
            'description' => 'Send text messages as well as email. Each message costs money.',
        ],
        'sms_sender_id_requires_approval' => [
            'label' => 'SMS sender ID needs approval',
            'description' => 'Where operators register sender IDs, the platform approves a partner\'s sender ID before it is used.',
        ],
        'partners_transfer_code_days' => [
            'label' => 'Transfer codes are valid for (days)',
            'description' => 'How long a code you give a client that wants to move to you stays valid.',
        ],
        'legal_acceptance_required' => [
            'label' => 'Clients accept terms and the DPA',
            'description' => 'Account owners are asked to accept the terms of service and the data processing agreement in force.',
        ],
        'branding_client_sub_brands_allowed' => [
            'label' => 'Clients may use their own brand',
            'description' => 'Clients can show their own name, logo and color to their own people (app, their own address, emails).',
        ],
        'partners_api_rate_per_minute' => [
            'label' => 'API requests per minute per key',
            'description' => 'How many requests one API key may make each minute.',
        ],
        'partners_api_key_days' => [
            'label' => 'API keys are valid for (days)',
            'description' => 'A new API key stops working after this many days.',
        ],
        'b2c_self_signup_allowed' => [
            'label' => 'Individuals can sign up by themselves',
            'description' => 'Anyone can create their own account and personal workspace at your address, with an email or phone code.',
        ],
        'b2c_default_plan' => [
            'label' => 'Plan for new individuals',
            'description' => 'The personal plan a self-signed-up person starts on.',
        ],
        'identity_allowed_phone_countries' => [
            'label' => 'Countries that get SMS codes',
            'description' => 'Phone numbers from other countries cannot sign up by SMS. Keeps SMS costs and abuse down.',
        ],
        'identity_block_disposable_email' => [
            'label' => 'Refuse throwaway email addresses',
            'description' => 'Sign-up with a temporary inbox (e.g. mailinator) is refused.',
        ],
        'identity_recovery_cooldown_hours' => [
            'label' => 'Wait after a password reset (hours)',
            'description' => 'After someone resets their password, their email and phone cannot be changed for this long.',
        ],
        'identity_otp_per_hour_per_destination' => [
            'label' => 'Codes per hour to one address',
            'description' => 'How many one-time codes one email or phone number can get in an hour.',
        ],
        'identity_otp_per_hour_per_ip' => [
            'label' => 'Codes per hour from one network',
            'description' => 'How many one-time codes can be asked for from one IP address in an hour.',
        ],
        'b2c_trial_days' => [
            'label' => 'Free trial (days)',
            'description' => 'How long a free trial of a paid personal plan lasts. 0 turns trials off.',
        ],
        'b2c_trial_plan' => [
            'label' => 'Trial plan',
            'description' => 'The personal plan a free trial gives.',
        ],
        'b2c_trial_reminder_days' => [
            'label' => 'Trial ending reminder (days before)',
            'description' => 'How many days before a trial ends the person is reminded.',
        ],
        'b2c_upgrade_allowed' => [
            'label' => 'Personal workspaces may become companies',
            'description' => 'Whether a person can turn their personal workspace into a company themselves, keeping all data.',
        ],
        'b2c_upgrade_plan' => [
            'label' => 'Plan offered on upgrade',
            'description' => 'The business plan suggested first when a personal workspace becomes a company.',
        ],
        'privacy_account_deletion_grace_days' => [
            'label' => 'Account deletion waiting period (days)',
            'description' => 'Days between a person asking to delete their account and the erasure. They can cancel until then.',
        ],
        'regional_registration_labels' => [
            'label' => 'Registration numbers on papers',
            'description' => 'The registration numbers a company is asked for in its general settings, such as BIN and TIN. They print on invoices and receipts.',
        ],
        'regional_week_start' => [
            'label' => 'First day of the week',
            'description' => 'The day calendars and weekly reports start on. Comes from the country; you can change it.',
        ],
        'regional_date_format' => [
            'label' => 'Date format in documents',
            'description' => 'How dates are written on invoices, reports and exports. Comes from the country; you can change it.',
        ],
        'identity_mfa_required' => [
            'label' => 'Two-step sign-in required',
            'description' => 'Staff must confirm each sign-in with an authenticator app or a passkey. Can be set per role.',
        ],
        'identity_mfa_required_portal' => [
            'label' => 'Two-step sign-in for portal users',
            'description' => 'Parents, customers and other portal users must also use a second step.',
        ],
        'identity_mfa_required_partner_staff' => [
            'label' => 'Two-step sign-in for partner staff',
            'description' => 'Partner staff reach many clients, so they must use a second step.',
        ],
        'identity_mfa_grace_days' => [
            'label' => 'Days to set up two-step sign-in',
            'description' => 'How long people can keep working after it is first required. 0 means at once.',
        ],
        'identity_step_up_minutes' => [
            'label' => 'Confirm again after (minutes)',
            'description' => 'Sensitive actions ask for the second step again if the last one is older than this.',
        ],
        'i18n_allow_overrides' => [
            'label' => 'Clients may use their own wording',
            'description' => 'When on, groups and companies can change words of the app for their own people (for example "Grade" instead of "Class"). Turn it off to keep one wording for every client.',
        ],
        'i18n_languages' => [
            'label' => 'Languages offered',
            'description' => 'Language codes people may choose here, for example ["en", "bn"]. Empty means every published language.',
        ],
        'i18n_publish_min_percent' => [
            'label' => 'Translated share needed to publish a language (%)',
            'description' => 'A new language is offered to people only when at least this share of its texts is translated. Missing texts show in its fallback language.',
        ],
        'marketing_max_media_mb' => [
            'label' => 'Largest website picture (MB)',
            'description' => 'The biggest picture a partner may upload for its company website. Pictures are made smaller (WebP) after upload.',
        ],
        'marketing_max_media_count' => [
            'label' => 'Website pictures per partner',
            'description' => 'How many pictures one company website may keep. Remove unused ones to make room.',
        ],
    ],

    'categories' => [
        'language' => 'Language and wording',
        'website' => 'Company website',
        'appearance' => 'Look and feel',
        'exports' => 'Export and print',
        'organization' => 'Organization',
        'security' => 'Security',
        'data' => 'Data',
        'access' => 'Access',
        'plan' => 'Plan limits',
        'partner' => 'Partner account',
        'billing' => 'Billing',
        'messages' => 'Email and SMS',
        'identity' => 'Sign-up and sign-in',
        'payments' => 'Online payments',
        'regional' => 'Country and region',
        'audit' => 'Audit log',
    ],

    // Header bell.
    'attention' => [
        'approvals' => 'Rule changes to approve',
    ],
];
