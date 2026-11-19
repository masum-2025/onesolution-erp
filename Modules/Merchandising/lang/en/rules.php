<?php

// Merchandising rule labels.
return [
    'quote_approval' => [
        'label' => 'Quotations need approval',
        'description' => 'A quotation waits for someone other than the merchandiser to approve it before it goes to the buyer. Off: sent straight away.',
    ],
    'amendment_approval' => [
        'label' => 'Order amendments need approval',
        'description' => 'A buyer\'s change to an order waits for someone else to approve it before the order changes. Off: applied straight away.',
    ],
    'quote_validity_days' => [
        'label' => 'Quotation valid for (days)',
        'description' => 'How many days a new quotation\'s price stays valid, unless a date is given.',
    ],
    'incoterms' => [
        'label' => 'Delivery terms',
        'description' => 'The delivery terms (incoterms) a quotation may use, e.g. FOB, CIF. The first is the default.',
    ],
    'tna_warning_days' => [
        'label' => 'Warn before a milestone (days)',
        'description' => 'How many days before its planned date a TNA milestone shows as due soon.',
    ],
    'default_tna_template' => [
        'label' => 'Default TNA template',
        'description' => 'The code of the TNA template a new order gets. Empty: chosen for each order.',
    ],
    'number_prefixes' => [
        'label' => 'Number prefixes',
        'description' => 'The letters before inquiry and quotation numbers, e.g. INQ-2026-00001.',
    ],
];
