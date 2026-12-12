<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs projects for your clients with shared tasks, due days and templates.',
    'does' => [
        'Keeps each project\'s client, manager, dates and tasks.',
        'Gives one task to several people.',
        'Fills in the usual steps from a template.',
        'Tells people about overdue tasks.',
        'Makes a quote or draft invoice for the client.',
        'Splits a project into milestones and bills each one.',
        'Keeps whole projects as templates: tasks, checklists, milestones and team.',
        'Keeps everyone\'s time on tasks, approves it and bills the hours.',
        'Shows tasks on a Gantt chart, with which task starts after which.',
    ],
    'start' => [
        'Open Task and project templates in the module\'s settings and write your usual work.',
        'Open All projects and press New project.',
        'Choose the client, manager, dates and a template.',
        'Give each task its people and due day.',
        'People work through My tasks.',
    ],
    'works_with' => [
        'accounting' => 'Keeps the client and the invoice.',
        'crm' => 'Makes the quotation and gives the contacts.',
        'business_network' => 'Brings in requests from connected clients.',
        'client_portal' => 'Shows clients their own projects.',
    ],
];
