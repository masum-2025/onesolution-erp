<?php

return [
    'number_prefix' => [
        'label' => 'Project number prefix',
        'description' => 'Projects are numbered PREFIX-YEAR-0001 per company, e.g. PRJ-2026-0001. Capital letters and digits, up to 8.',
    ],
    'max_tasks' => [
        'label' => 'Tasks in one project',
        'description' => 'The most tasks one project may have (a template\'s steps included).',
    ],
    'max_assignees' => [
        'label' => 'People on one task',
        'description' => 'The most people one task may be for.',
    ],
    'overdue_alert' => [
        'label' => 'Tell about overdue tasks',
        'description' => 'Tell a task\'s people once when it passes its due day.',
    ],
    'portal_shows_tasks' => [
        'label' => 'Show task titles to clients in the portal',
        'description' => 'Clients following their projects in your portal see each task\'s title, status and due day. Off: only how many tasks are done.',
    ],
    'max_checklist_items' => [
        'label' => 'Checklist items in one task',
        'description' => 'The most checklist items one task may have.',
    ],
    'done_needs_checklist' => [
        'label' => 'Tick the checklist before a task is done',
        'description' => 'On: a task cannot be marked done while its checklist has open items.',
    ],
    'max_team_size' => [
        'label' => 'People on one project\'s team',
        'description' => 'The most people (managers, members and viewers) one project\'s team may have.',
    ],
    'max_milestones' => [
        'label' => 'Milestones in one project',
        'description' => 'The most milestones one project may have.',
    ],
    'max_template_tasks' => [
        'label' => 'Steps in one template',
        'description' => 'The most steps (tasks) one task or project template may have.',
    ],
    'starter_templates' => [
        'label' => 'Starter project templates',
        'description' => 'Ready-made project templates a company gets as its own (consultancy, website or app, construction, event). Choose none to start empty.',
    ],
    'portal_shows_milestones' => [
        'label' => 'Clients see milestones in the portal',
        'description' => 'On: a client sees their projects\' milestones with dates and progress in the portal (never the amounts).',
    ],
    'max_file_mb' => [
        'label' => 'Largest file (MB)',
        'description' => 'The largest file that can be added to a project or a task, in MB.',
    ],
    'max_files' => [
        'label' => 'Files on one project',
        'description' => 'The most files one project (with its tasks) may have.',
    ],
    'timesheet_edit_days' => [
        'label' => 'Days back to write time',
        'description' => 'How many days back a person may write or change their own time. 0: only today. Approved time is changed only after a manager unlocks it.',
    ],
    'timesheet_max_day_minutes' => [
        'label' => 'Most minutes in a day',
        'description' => 'The most time one person may write for one day, over all projects, in minutes (960 = 16 hours).',
    ],
    'portal_shows_files' => [
        'label' => 'Clients see shared files in the portal',
        'description' => 'On: a client sees and opens the files of their projects that are marked "share with client". Other files are never shown.',
    ],
    'budget_warn_percent' => [
        'label' => 'Warn when the budget is used up to (%)',
        'description' => 'When a project\'s cost reaches this share of its budget, the budget turns yellow and shows on the dashboard. Over 100% it turns red.',
    ],
    'max_budget_lines' => [
        'label' => 'Most lines in one budget',
        'description' => 'The most budget lines (categories with an amount) one project can have.',
    ],
    'max_task_links' => [
        'label' => 'Most task links in one project',
        'description' => 'The most "starts after" links between the tasks of one project, shown as arrows on the Gantt chart.',
    ],
];
