<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Connects your company with its service providers or clients on the same platform.',
    'does' => [
        'Connects two companies with a one-time invitation code.',
        'Lets the client choose which factories or branches to share.',
        'Sends requests, quotations, invoices, results and files between the two.',
        'Keeps each company\'s data in its own place.',
        'Lets either side pause or end the connection.',
    ],
    'start' => [
        'Open Connections.',
        'If you serve others, press Invite a client and give them the code.',
        'If you are served, press Enter a code and type your provider\'s code.',
        'Tick the factories to share and save.',
        'Send requests from the module that uses the connection, such as Compliance.',
    ],
    'works_with' => [
        'compliance' => 'Sends renewal requests and receives audit results.',
        'projects' => 'Turns a client\'s request into a project.',
    ],
];
