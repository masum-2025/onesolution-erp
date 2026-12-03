<?php

// Messages Trade schemes sends (NotificationCatalog: module notifications).
return [
    'templates' => [
        'trade_schemes_flash_offer' => [
            'subject' => 'Flash offer from {{ organization }}: {{ offer }}',
            'body' => '{{ organization }} has a new flash offer: {{ offer }}.

It ends on {{ ends }}, and the quantity is limited: first come, first served. Claim your share before it runs out.',
            'action' => 'See the offer',
        ],
    ],
    'catalog' => [
        'trade_schemes_flash_offer' => ['name' => 'Flash offer live', 'description' => 'To the dealers a flash offer is for (in the portal) and the staff who look after them, when the offer is approved.'],
    ],
];
