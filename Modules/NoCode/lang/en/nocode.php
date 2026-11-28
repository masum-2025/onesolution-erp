<?php

// No-code apps: messages and errors.
return [
    'messages' => [
        'installed' => 'App installed. Give people its permissions in Roles so they can use it.',
        'upgraded' => 'App moved to version :version. Every record was kept.',
        'switched_on' => 'App switched on.',
        'switched_off' => 'App switched off. Its records are kept; switch it on again at any time.',
    ],
    'errors' => [
        'not_company' => 'Apps are installed by a company. Choose a company (or one of its branches) first.',
        'app_not_offered' => 'This app is not offered now. Reload the list of apps.',
        'install_not_found' => 'This app is not installed here. Reload the list of apps.',
        'already_installed' => 'This app is already installed for your company.',
        'changed_meanwhile' => 'Someone changed this app meanwhile. Reload the list, then try again.',
        'up_to_date' => 'This app already runs the newest version.',
        'needs_modules' => 'This app needs these modules switched on first: :modules. Ask your administrator to switch them on.',
    ],
];
