<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Sells through your Facebook pages: posts, replies to comments and orders in Messenger.',
    'does' => [
        'Posts products with price and photos, now or at a set time.',
        'Needs approval before a post goes out, if you want it.',
        'Puts comments and messages in one inbox.',
        'Answers usual questions such as price, stock and delivery by itself.',
        'Takes orders in Messenger.',
    ],
    'start' => [
        'Open Pages and press Connect Facebook.',
        'Choose the branch and warehouse for each page\'s orders.',
        'Write your answers in Automatic replies and try them there.',
        'Open New post, add products and send it.',
        'Answer customers in Inbox.',
    ],
    'works_with' => [
        'inventory' => 'Gives the products, prices and stock.',
        'online_orders' => 'Keeps and delivers the orders.',
        'ai_assistant' => 'Reads messages that the keywords miss.',
    ],
];
