<?php

// Procurement messages: errors (with what to do next) and validation.
return [
    'errors' => [
        'not_company_unit' => 'Choose a company, branch or department; a group does not buy.',
        'no_currency' => 'The company has no currency yet. Set its country or currency first.',
        'requisition_not_found' => 'Requisition not found. Reload the list.',
        'rfq_not_found' => 'Request for quotation not found. Reload the list.',
        'quote_not_found' => 'Quote not found. Reload the quotation.',
        'order_not_found' => 'Purchase order not found. Reload the list.',
        'receipt_not_found' => 'Delivery not found. Reload the purchase order.',
        'supplier_not_found' => 'Supplier not found. Add them as a vendor in Accounting first.',
        'warehouse_not_found' => 'Warehouse not found, or not one you work in. Choose another warehouse.',
        'unit_not_found' => 'Branch or department not found, or not one you work in.',
        'module_not_found' => 'Purchasing is off for this company. Turn the module on first.',
        'wrong_status' => 'This cannot be done while it is ":status". Reload to see where it stands.',
        'own_record' => 'Someone else must do this: you cannot approve what you wrote or asked for.',
        'unknown_step' => 'Unknown action.',
        'supplier_not_approved' => ':name is not on the approved supplier list. Ask an approver to add them, or choose another supplier.',
        'supplier_inactive' => ':name is no longer in use as a vendor. Choose another supplier.',
        'quotes_needed' => 'This order needs quotes from :needed suppliers (it has :have). Ask for quotations and award one first.',
        'over_receipt' => 'Too much of :item: at most :most more can be received on this order.',
        'nothing_received' => 'Enter what came in or what was rejected on at least one line.',
        'not_billable' => 'This delivery is already billed, or nothing of it went into stock.',
        'bills_unavailable' => 'Bills cannot be made now: turn Accounting on and set up its books first.',
        'version_conflict' => 'Someone changed this meanwhile. Reload and try again.',
    ],
    // PJ-7: how a purchase order shows in a project's budget.
    'project_cost_label' => 'Purchase order',
    'validation' => [
        'project' => 'Choose an open project you work on, or leave the project empty.',
        'item' => 'Choose an item in use from the item list.',
        'decimals' => 'This item\'s unit allows at most :decimals decimals.',
        'lines' => 'Add at least one line, or choose an approved requisition with items still to order.',
        'price' => 'Give this supplier\'s price for every line.',
        'price_line' => 'This line is not on the request for quotation.',
        'order_line' => 'This line is not on the purchase order.',
        'requisition_line' => 'Choose a line of an approved requisition for the same item.',
        'warehouse_inactive' => 'This warehouse is not in use. Choose another warehouse.',
    ],
];
