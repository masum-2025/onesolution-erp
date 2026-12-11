<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'A register of your factories\' audits and certificates, with reminders before they expire.',
    'does' => [
        'Keeps every audit with its service, provider, last day and expiry day.',
        'Shows the days left and marks what is expiring or expired.',
        'Reminds you before an audit expires.',
        'Sends renewal requests to connected providers and takes their results in.',
        'Brings in your old list from Excel or CSV.',
    ],
    'start' => [
        'Open Services, kinds and providers in the module\'s settings and add the usual ones.',
        'Bring your list in with Import, or press Add an audit in Audit register.',
        'Check the days left in Audit register.',
        'Ask for a renewal from an audit, and follow it in Renewals.',
    ],
    'works_with' => [
        'business_network' => 'Connects you with the providers who do the audits.',
        'accounting' => 'Takes a provider\'s invoice into the books.',
        'client_portal' => 'Shows people the audits shared with them.',
    ],
];
