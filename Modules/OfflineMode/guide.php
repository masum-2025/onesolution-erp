<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Lets people keep working when the internet drops, and sends their work when it is back.',
    'does' => [
        'Keeps chosen records encrypted on the person\'s own browser.',
        'Saves changes made offline and sends them later, each one once.',
        'Holds doubtful changes for a manager to decide.',
        'Lets you remove a lost device and clear its offline data.',
    ],
    'start' => [
        'Set the offline hours and the most records kept in the module\'s settings.',
        'Decide there whether payments may be taken offline.',
        'Each person opens My account, Offline devices, and presses Set up offline work.',
        'Check devices and held changes in Offline mode.',
    ],
    'works_with' => [
        'pos' => 'Sells at the counter without internet.',
        'attendance' => 'Takes check-ins without internet.',
    ],
];
