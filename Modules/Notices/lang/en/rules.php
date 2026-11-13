<?php

// Rule labels, key = part after "notices.".
return [
    'sms_daily_limit' => [
        'label' => 'SMS a day',
        'description' => 'How many SMS the institution may send in one day (its own time). 0: no limit. A notice that needs more is stopped before sending.',
    ],
    'sms_price_minor' => [
        'label' => 'Price of one SMS part',
        'description' => 'In the company\'s currency, smallest unit (paisa). Used for the cost shown before sending. 0: no cost shown.',
    ],
    'quiet_hours' => [
        'label' => 'No SMS at night',
        'description' => 'Between these local times no SMS goes out; a notice sent then is held and goes when the quiet hours end.',
    ],
    'categories' => [
        'sms' => 'SMS',
    ],
];
