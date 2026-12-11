<?php

return [
    'tag' => 'Demo',
    'back' => 'Back to the website',
    'read_only' => 'This is a demo: you can look at everything, but changes are not saved. Sign up free to use it for real.',
    'enter' => [
        'title' => 'Try :name',
        'text' => 'Look around the software as the owner of a demo company, with sample data already filled in. No password needed.',
        'point_data' => 'The names, students, patients and figures are made up.',
        'point_read_only' => 'You can open every screen; saving is turned off.',
        'button' => 'Demo login',
        'as_owner' => 'As the owner',
        'as' => 'Or see it as:',
        'more' => 'More people',
        'website' => 'See the website',
        'others' => 'More demos:',
        'inside' => 'One login, every company of the group. Inside it:',
    ],
    'bar' => [
        'text' => 'This is a demo website.',
        'app' => 'See the software behind it →',
    ],
    'missing' => [
        'title' => 'This demo is not ready yet',
        'text' => 'There is no demo for this product right now. Write to us from the website and we will show it to you live.',
    ],
    'busy' => [
        'title' => 'Too many tries',
        'text' => 'Please wait a minute, then open the demo again.',
    ],
    'console' => [
        'not_installed' => 'Install the app first (php artisan app:install or /install).',
        'no_owner' => 'No platform owner found. Finish the install first.',
        'done' => 'Demos are ready. Demo accounts can look but not change anything.',
    ],
    'errors' => [
        'house_only' => 'Only the platform makes demos. Its demos already show on your website and your own address.',
        'not_found' => 'This client or demo was not found in your account.',
        'not_top' => 'Choose a client itself (its top company or group), not a branch or a company inside a group.',
        'no_sector' => 'This company has no sector yet. Set its sector first, then make it a demo.',
        'not_active' => 'This client is suspended or archived. Make it active first.',
        'taken' => ':name is already the demo for this sector. Remove that demo first.',
        'already_demo' => 'This client is already one of your demos.',
    ],
    'messages' => [
        'chosen' => 'The demo is ready. Visitors can look around it, but cannot change anything.',
        'withdrawn' => 'The demo is closed. The client and all its data stay as they were.',
    ],
    'people' => [
        'staff' => 'Staff',
        'portal' => 'Portal',
        'portal_hint' => 'Sees only their own records in the portal.',
        'related' => ':relation (:kind)',
        'relations' => [
            'guardian' => 'Guardian',
        ],
    ],
    'partner' => [
        'all' => 'Groups of companies',
    ],
];
