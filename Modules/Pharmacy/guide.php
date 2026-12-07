<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs a medicine shop: selling, buying, expiry dates and controlled medicines.',
    'does' => [
        'Keeps medicines by brand, generic and manufacturer.',
        'Sells by piece, strip or box, never above the MRP unless you allow it.',
        'Stops the sale of expired batches and warns before they expire.',
        'Sends medicines back to suppliers before they expire.',
        'Keeps the controlled-drug register.',
    ],
    'start' => [
        'Open Medicines and add your medicines with their packs and MRP.',
        'Open Purchases and enter what you bought, with batch and expiry.',
        'Open a POS shift, then sell from Sell (POS).',
        'Check Stock and expiry every week.',
        'Send near-expiry batches back in Returns.',
    ],
    'works_with' => [
        'inventory' => 'Keeps the stock, batches and expiry dates.',
        'pos' => 'Keeps the counter\'s shifts, cash and sales.',
        'outpatient' => 'Doctors\' prescriptions are found at the counter.',
    ],
];
