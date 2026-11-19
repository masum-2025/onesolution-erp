<?php

// Production planning messages: errors (with what to do next) and validation.
return [
    'errors' => [
        'not_company_unit' => 'Choose a company, branch or department; a group does not plan production.',
        'no_currency' => 'The company has no currency yet. Set its country or currency first.',
        'line_not_found' => 'Line not found here. Choose one of this unit\'s lines.',
        'plan_not_found' => 'Plan not found. Reload the board.',
        'order_not_found' => 'Order not found here, or it has no plan. Reload the list.',
        'curve_not_found' => 'Learning curve not found. Reload the setup.',
        'capacity_not_found' => 'Capacity row not found. Reload the setup.',
        'calendar_day_not_found' => 'Calendar day not found. Reload the calendar.',
        'unit_not_found' => 'Branch or department not found here. Choose another one.',
        'preset_not_found' => 'That ready-made list does not exist. Choose one from the list.',
        'wrong_status' => 'This cannot be done while the plan is ":status". Reload to see where it stands.',
        'unknown_step' => 'Unknown action. Reload the page.',
        'version_conflict' => 'Someone changed this meanwhile. Reload and try again.',
        'inactive' => '":code" is switched off. Switch it on in setup or choose another one.',
        'order_not_open' => 'Order :number is not confirmed or running. Confirm it first, then plan it.',
        'over_planned' => 'That is more than is left to plan of this order (:open pieces). Plan fewer pieces.',
        'no_minutes' => 'This style has no minutes per piece yet. Add its operations in the factory, or type the minutes on the plan.',
        'no_capacity' => 'Line :line has no working time for this plan. Give the line people and minutes in setup, or check its calendar.',
        'firm_would_move' => 'This would push firm plan :number later. Unfirm that plan first, or choose another line or day.',
        'day_taken' => 'That day already has an entry here. Change that entry instead.',
        'procurement_off' => 'Purchasing is switched off, so no requisition can be raised. Ask an admin to switch on Purchasing.',
        'nothing_short' => 'Nothing is short for this order. No requisition is needed.',
    ],
    'validation' => [
        'code_used' => 'This code is already used. Choose another one.',
        'capacity_day_used' => 'This line already has a capacity row from that day. Change that row instead.',
        'minutes_needed' => 'Give the working minutes for a short day or overtime.',
    ],
    'requisition_purpose' => 'Materials for order :number (production plan)',
];
