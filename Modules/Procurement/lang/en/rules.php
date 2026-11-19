<?php

// Procurement rule labels.
return [
    'requisition_approval' => [
        'label' => 'Requisitions need approval',
        'description' => 'A requisition waits for someone else to approve it before anything is bought. Off: approved when sent.',
    ],
    'po_approval_above' => [
        'label' => 'Purchase orders needing approval above',
        'description' => 'A purchase order worth more than this waits for someone other than the buyer to approve it. Empty: never.',
    ],
    'min_quotes' => [
        'label' => 'Quotes needed',
        'description' => 'How many suppliers must quote before a big purchase order is sent for approval. 0: none.',
    ],
    'min_quotes_above' => [
        'label' => 'Quotes needed for orders above',
        'description' => 'Quotes are needed only for purchase orders worth more than this. Empty: every order.',
    ],
    'over_receipt_percent' => [
        'label' => 'Receive more than ordered (%)',
        'description' => 'How much more than ordered may be received, in percent. 0: never more than ordered.',
    ],
    'approved_suppliers_only' => [
        'label' => 'Buy only from approved suppliers',
        'description' => 'A purchase order can go only to a supplier on the approved supplier list.',
    ],
    'number_prefixes' => [
        'label' => 'Number prefixes',
        'description' => 'The letters before requisition, quotation and purchase order numbers (PR-2026-00001).',
    ],
];
