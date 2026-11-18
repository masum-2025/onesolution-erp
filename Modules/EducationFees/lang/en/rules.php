<?php

// Rule labels (manifest "rules"), key = part after "education_fees.".
return [
    'due_day' => [
        'label' => 'Monthly fees due on day',
        'description' => 'The day of the month a monthly bill is due when the run names no date (the last day in shorter months).',
    ],
    'bill_number_format' => [
        'label' => 'Bill number format',
        'description' => 'For example FEE-{YYYY}-{SEQ:6} makes the first bill FEE-2026-000001. {YYYY} = year, {YY} = its last two digits, {SEQ:6} = a 6-digit running number; starts at 1 each year.',
    ],
    'auto_monthly_billing' => [
        'label' => 'Bill each month automatically',
        'description' => 'On: every campus\'s monthly fees are billed and made final on this day without the office. Off: the office bills each month.',
    ],
    'bill_on_admission' => [
        'label' => 'Bill admission fees on admitting',
        'description' => 'A newly admitted student is billed the "on admission" heads at once.',
    ],
    'fees_include_tax' => [
        'label' => 'Fees include tax',
        'description' => 'Only for heads with a tax code. On: the fee already contains the tax. Off: the tax is added on top.',
    ],
    'sibling_discount_percent' => [
        'label' => 'Sibling discount (%)',
        'description' => 'On heads with "Sibling discount applies", the second and later brothers and sisters studying here get this percent off. 0: no discount.',
    ],
    'concession_approval_above_percent' => [
        'label' => 'Discounts needing approval above (%)',
        'description' => 'A higher discount, or any fixed amount, waits for another person to approve it. Empty: never; 0: always.',
    ],
    'late_fine' => [
        'label' => 'Late fine',
        'description' => 'Off by default. After the due date and the grace days, a fine is added: once, per day or per month, up to a limit (0 = no limit). Type amounts in paisa: 50 taka = 5000.',
    ],
    'categories' => [
        'billing' => 'Billing',
        'discounts' => 'Discounts',
        'fines' => 'Late fines',
        'collection' => 'Collecting',
        'reminders' => 'Reminders',
    ],
    'payment_methods' => [
        'label' => 'Ways the counter takes fees',
        'description' => 'Cash, bank, mobile money (bKash, Nagad… with their reference). Online payments come from the portal.',
    ],
    'allow_partial_payment' => [
        'label' => 'Part payments',
        'description' => 'On: a bill may be paid in parts. Off: a bill is paid in full or not at all.',
    ],
    'receipt_number_format' => [
        'label' => 'Receipt number format',
        'description' => 'For example RCT-{YYYY}-{SEQ:6} makes the first receipt RCT-2026-000001. {YYYY} = year, {YY} = its last two digits, {SEQ:6} = a 6-digit running number; starts at 1 each year.',
    ],
    'void_needs_second_person' => [
        'label' => 'Voids and refunds need a second person',
        'description' => 'On: voiding a receipt or paying an advance back waits for someone other than who took the money or asked.',
    ],
    'scholarship_needs_approval' => [
        'label' => 'Scholarships need a second person',
        'description' => 'On: a student chosen for a scholarship starts only when someone other than who chose them approves it on the approvals page.',
    ],
    'scholarship_pays_on_issue' => [
        'label' => 'Pay new bills from scholarship funds',
        'description' => 'On: a new bill of a student on a donor\'s fund scholarship is paid its share from the fund at once (as far as the fund holds). Off: the office presses "Pay due bills".',
    ],
    'apply_advance_automatically' => [
        'label' => 'Use advances on new bills',
        'description' => 'On: a new bill is met from the student\'s advance as soon as it is issued.',
    ],
    'reminders' => [
        'label' => 'Fee reminders',
        'description' => 'Off by default. Families get an SMS or mail some days before a bill is due and some days after, at this hour in the institution\'s time. Each bill\'s reminder goes once; paid bills get none.',
    ],
    'notify_payment' => [
        'label' => 'Tell families when money is received',
        'description' => 'An SMS or mail with the amount and receipt number after each payment.',
    ],
];
