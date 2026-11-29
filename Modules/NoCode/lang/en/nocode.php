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
        'not_installed' => 'This app is not installed for your company. Install it from No-code apps first.',
        'app_off' => 'This app is switched off for your company. Its records are kept; ask your administrator to switch it on.',
        'unknown_entity' => 'This app has no such list. Open it again from the menu.',
        'record_not_found' => 'This record was not found. It may have been removed.',
        'version_conflict' => 'Someone changed this record a moment ago. The latest is shown now; make your change again.',
        'in_use' => 'Other records link to this one, so it stays. Remove or change those first.',
        'no_currency' => 'Your company has no currency set. Set it in the company settings first.',
        'op_id_used' => 'This save was already used for another record. Try again.',
        'bad_link' => 'Choose one of the records offered in the list.',
        'taken' => 'Another record already has this value. Use a different one.',
        'needs_modules' => 'This app needs these modules switched on first: :modules. Ask your administrator to switch them on.',
        'unknown_step' => 'This record has no such step. Reload the page to see the steps it offers.',
        'wrong_status' => 'This step does not fit the record\'s status now. Reload the page to see where it stands.',
        'locked' => 'This record is closed for changes in its status. Nothing was changed.',
        'not_by_maker' => 'The person who made this record cannot take this step. Ask someone else to do it.',
        'not_by_submitter' => 'The person who sent this record for approval cannot decide on it. Ask another approver.',
        'note_required' => 'Write why it is turned down, so the maker knows what to fix.',
    ],
];
