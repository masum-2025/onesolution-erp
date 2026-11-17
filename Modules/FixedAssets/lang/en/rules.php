<?php

// Rule labels, key = part after "fixed_assets.".
return [
    'depreciation_method' => ['label' => 'Depreciation method for new categories', 'description' => 'Straight line (the same amount each month) or reducing balance (a share of what is left). Each category can still choose its own.'],
    'capitalisation_threshold' => ['label' => 'Lowest cost of an asset', 'description' => 'Anything cheaper is an expense, not an asset, and cannot be registered. Check the amount with your accountant.'],
    'start_month' => ['label' => 'Depreciation starts', 'description' => 'From the month the asset was bought, or from the month after.'],
    'auto_depreciate' => ['label' => 'Post depreciation by itself', 'description' => 'On the 1st of each month, last month\'s depreciation is posted without anyone pressing the button.'],
    'default_categories' => ['label' => 'Usual asset categories', 'description' => 'What "Add the usual ones" adds: each kind with its life in months, yearly rate and account. Check the lives and rates with your accountant.'],
    'tag_prefix' => ['label' => 'Tag number starts with', 'description' => 'Put before the running number on each new asset tag, for example FA-00001.'],
    'disposal_needs_approval' => ['label' => 'Selling or writing off needs a second person', 'description' => 'One person asks, someone else approves. Off: it is done at once.'],
    'portal_shows_lent' => ['label' => 'Students see what is lent to them', 'description' => 'In the parent and student portal, the things handed to the student (a laptop, an instrument).'],
    'document_max_kb' => ['label' => 'Largest bill or photo (KB)', 'description' => 'The largest PDF, JPG, PNG or WebP kept with an asset.'],
    'categories' => [
        'depreciation' => 'Depreciation',
        'register' => 'Register',
    ],
];
