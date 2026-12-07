<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Buys from suppliers step by step: requisition, quotations, purchase order and goods received.',
    'does' => [
        'Takes requisitions from departments, with approval.',
        'Compares suppliers\' quotes and marks the lowest.',
        'Makes purchase orders; large ones need approval.',
        'Receives goods into stock, also in parts.',
        'Makes the supplier\'s bill from the delivery.',
    ],
    'start' => [
        'Open Suppliers and approve the ones you buy from.',
        'Set the approval limits and quotes needed in the module\'s settings.',
        'Write what is needed in Requisitions and have it approved.',
        'Ask for prices in Quotations and award one.',
        'Send the order from Purchase orders and press Receive goods on arrival.',
    ],
    'works_with' => [
        'accounting' => 'Keeps the vendors and their bills.',
        'inventory' => 'Puts received goods into stock.',
        'factory_erp' => 'Received materials can be inspected.',
        'merchandising' => 'Sends requisitions for an order\'s materials.',
    ],
];
