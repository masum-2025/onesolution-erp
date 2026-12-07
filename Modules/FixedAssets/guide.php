<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'A register of furniture, computers, machines, vehicles and buildings, from buying to selling.',
    'does' => [
        'Keeps each asset with its cost, place, bill and photo.',
        'Prints QR tags you can scan to open an asset.',
        'Follows who holds what and what is late coming back.',
        'Records moves between branches, repairs and services.',
        'Works out monthly depreciation.',
        'Handles selling or writing off, with a second person\'s approval.',
    ],
    'start' => [
        'Open Asset categories in the module\'s settings and add the usual ones.',
        'Open Asset register and press New asset for each thing you own.',
        'Print the tags and stick them on.',
        'Hand assets over from their page and follow them in Who holds what.',
        'Post each finished month in Depreciation.',
    ],
    'works_with' => [
        'accounting' => 'Posts purchases, depreciation and sales to the books.',
        'hrm' => 'Assets can be handed to employees.',
        'education' => 'Assets can be lent to students.',
    ],
];
