<?php

use Modules\Projects\Connections\PaymentAdviceHandler;
use Modules\Projects\Connections\QuoteReplyHandler;
use Modules\Projects\Connections\RenewalCancelledHandler;
use Modules\Projects\Connections\RenewalRequestHandler;
use Modules\Projects\Dashboard\MyTasks;
use Modules\Projects\Dashboard\ProjectsAttention;
use Modules\Projects\Dashboard\ProjectsByStatus;
use Modules\Projects\Portal\ClientSubjects;

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Projects (PRJ-1): a company's or branch's projects for its clients (CRM
| contacts when CRM is on, else a name), with tasks for one or more people,
| templates of the usual steps and everyone's own task list. Works on its
| own: no business connection is needed. Numbers here are rules.
*/

$rule = fn (string $key, string $type, mixed $default, array $extra = []) => [
    'key' => "projects.{$key}",
    'type' => $type,
    'default' => $default,
    'label' => "projects::rules.{$key}.label",
    'description' => "projects::rules.{$key}.description",
    'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company'],
    'category' => 'projects',
    ...$extra,
];

return [
    'key' => 'projects',
    'name' => 'projects::module.name',
    'description' => 'projects::module.description',
    'version' => '0.1.0',
    'category' => 'operations',
    'requires' => [],
    'sectors' => ['*'],
    'plans' => ['business', 'enterprise'],
    // work: change the status of one's own tasks and add notes; manage: projects and all their tasks;
    // bill: quotes (CRM) and invoices (Accounting) for a project (PRJ-2).
    'permissions' => ['projects.view', 'projects.manage', 'projects.work', 'projects.configure', 'projects.bill'],
    // Invoices made from a project are income on the account mapped to this key.
    'ledger_accounts' => [
        'projects.services' => ['label' => 'projects::projects.posting_keys.services', 'type' => 'income'],
    ],
    'rules' => [
        // Project numbers: PREFIX-YEAR-0001, per company.
        $rule('number_prefix', 'string', 'PRJ', ['schema' => ['minLength' => 1, 'maxLength' => 8, 'pattern' => '^[A-Z0-9]{1,8}$'], 'sort_order' => 10]),
        $rule('max_tasks', 'integer', 300, ['schema' => ['minimum' => 10, 'maximum' => 2000], 'sort_order' => 20]),
        $rule('max_assignees', 'integer', 10, ['schema' => ['minimum' => 1, 'maximum' => 50], 'sort_order' => 30]),
        // The people of a task are told once when it passes its due day.
        $rule('overdue_alert', 'boolean', true, ['sort_order' => 40]),
        // In the client portal: whether a client sees the task titles of their projects (else only the counts).
        $rule('portal_shows_tasks', 'boolean', true, ['sort_order' => 50]),
        // PJ-1: a task's checklist; on: a task with open items cannot be marked done.
        $rule('max_checklist_items', 'integer', 50, ['schema' => ['minimum' => 1, 'maximum' => 200], 'sort_order' => 60]),
        $rule('done_needs_checklist', 'boolean', false, ['sort_order' => 70]),
        // PJ-2: the most people on one project's team.
        $rule('max_team_size', 'integer', 50, ['schema' => ['minimum' => 1, 'maximum' => 200], 'sort_order' => 80]),
        // PJ-3: milestones of one project; in the client portal, whether a client sees them and their dates (never amounts).
        $rule('max_milestones', 'integer', 50, ['schema' => ['minimum' => 1, 'maximum' => 200], 'sort_order' => 90]),
        $rule('portal_shows_milestones', 'boolean', true, ['sort_order' => 100]),
        // PJ-4: steps in one template.
        $rule('max_template_tasks', 'integer', 200, ['schema' => ['minimum' => 10, 'maximum' => 500], 'sort_order' => 110]),
        // PJ-4c: the starter project templates (database/data/project-templates.php) a company gets; empty: none.
        $rule('starter_templates', 'multi_enum', ['consultancy', 'it_agency', 'construction', 'event'], [
            'schema' => ['items' => ['enum' => ['consultancy', 'it_agency', 'construction', 'event']]], 'sort_order' => 120,
        ]),
        // PJ-5: files on projects and tasks: the largest file, the most files on one project; whether a client sees the shared ones.
        $rule('max_file_mb', 'integer', 10, ['schema' => ['minimum' => 1, 'maximum' => 50], 'sort_order' => 130]),
        $rule('max_files', 'integer', 200, ['schema' => ['minimum' => 10, 'maximum' => 2000], 'sort_order' => 140]),
        $rule('portal_shows_files', 'boolean', true, ['sort_order' => 150]),
        // PJ-6: timesheets: how many days back a person may write or change their own time; the most minutes one person writes in a day (all projects).
        $rule('timesheet_edit_days', 'integer', 7, ['schema' => ['minimum' => 0, 'maximum' => 90], 'sort_order' => 160]),
        $rule('timesheet_max_day_minutes', 'integer', 960, ['schema' => ['minimum' => 60, 'maximum' => 1440], 'sort_order' => 170]),
        // PJ-7: budget: the % of the budget used at which it warns (over 100: over); the most lines in one budget.
        $rule('budget_warn_percent', 'integer', 80, ['schema' => ['minimum' => 1, 'maximum' => 100], 'sort_order' => 180]),
        $rule('max_budget_lines', 'integer', 50, ['schema' => ['minimum' => 5, 'maximum' => 200], 'sort_order' => 190]),
        // PJ-8: the most task links ("starts after") in one project.
        $rule('max_task_links', 'integer', 300, ['schema' => ['minimum' => 1, 'maximum' => 2000], 'sort_order' => 200]),
    ],
    // A client (CRM contact) following their projects in the company's portal.
    'portal_subjects' => [ClientSubjects::class],
    'menu' => [
        [
            'key' => 'projects',
            'label' => 'projects::module.menu',
            'route' => '/projects',
            'icon' => 'kanban',
            'order' => 45,
            'section' => 'business',
            // PJ-2: anyone with a Projects permission (a team member may hold only projects.work);
            // the list shows only the projects they may see.
            'children' => [
                ['key' => 'list', 'label' => 'projects::module.menu_projects', 'route' => '/projects'],
                ['key' => 'mine', 'label' => 'projects::module.menu_mine', 'route' => '/projects/my-tasks', 'permission' => 'projects.work'],
                // PJ-6: one's own week of time, and time waiting for approval.
                ['key' => 'timesheet', 'label' => 'projects::module.menu_timesheet', 'route' => '/projects/timesheet', 'permission' => 'projects.work'],
                // PJ-7: people's cost rates for budgets.
                ['key' => 'cost_rates', 'label' => 'projects::module.menu_cost_rates', 'route' => '/projects/cost-rates', 'permission' => 'projects.bill'],
            ],
        ],
    ],
    'events' => [],
    // Optional, over a business connection: a connected client's Compliance asks for renewals here.
    'connection_kinds' => [RenewalRequestHandler::class, RenewalCancelledHandler::class, QuoteReplyHandler::class, PaymentAdviceHandler::class],
    'is_core' => false,
    'requires_consent' => false,
    'attention' => [ProjectsAttention::class],
    'dashboard' => ['widgets' => [
        ['key' => 'by_status', 'label' => 'projects::dashboard.by_status', 'type' => 'bars', 'provider' => ProjectsByStatus::class, 'permission' => 'projects.view', 'overview' => true],
        ['key' => 'my_tasks', 'label' => 'projects::dashboard.my_tasks', 'type' => 'list', 'provider' => MyTasks::class, 'permission' => 'projects.work', 'overview' => true],
    ]],
    'settings' => ['pages' => [
        ['key' => 'templates', 'label' => 'projects::module.menu_templates', 'route' => '/projects/templates', 'permission' => 'projects.configure'],
    ]],
    'notifications' => [
        'projects.task_assigned' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'project', 'task', 'due', 'by', 'link'],
            'audience' => 'client',
            'path' => '/projects/my-tasks',
        ],
        'projects.team_added' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'project', 'role', 'by', 'link'],
            'audience' => 'client',
            'path' => '/projects',
        ],
        'projects.payment_advised' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'project', 'other', 'amount', 'link'],
            'audience' => 'client',
            'path' => '/projects',
        ],
        'projects.quote_answered' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'project', 'other', 'answer', 'link'],
            'audience' => 'client',
            'path' => '/projects',
        ],
        'projects.task_overdue' => [
            'channels' => ['mail'],
            'placeholders' => ['product', 'organization', 'project', 'task', 'due', 'link'],
            'audience' => 'client',
            'path' => '/projects/my-tasks',
        ],
    ],
];
