<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Reads customers\' messages for your other modules and shows how much it is used.',
    'does' => [
        'Understands messages that your keywords miss.',
        'Fills in order details from one customer message.',
        'Works only after your company has given its consent.',
        'Stops at the monthly limit and shows how many readings are left.',
    ],
    'start' => [
        'Turn the module on and give the consent it asks for.',
        'Set the data it may use and the readings per month in the module\'s settings.',
        'Turn on the AI settings of the module that will use it, such as Facebook selling.',
        'Open AI assistant to see readings per day and per module.',
    ],
    'works_with' => [
        'social_commerce' => 'Reads comments and Messenger messages that the keywords miss.',
    ],
];
