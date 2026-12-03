<?php

// Trade schemes messages: errors (each says what to do next) and validation.
return [
    'errors' => [
        'not_company_unit' => 'Trade schemes belong to a company or one of its branches. Open a company, not a group.',
        'scheme_not_found' => 'This scheme was not found here. It may belong to another branch; open the list again.',
        'budget_not_found' => 'This trade budget was not found here. Pick a budget of this company or a unit above it.',
        'dealer_not_found' => 'This dealer was not found among the dealers you look after.',
        'tier_not_found' => 'This dealer tier was not found. Pick one from the list.',
        'territory_not_found' => 'This territory was not found. Pick one from the list.',
        'unit_not_found' => 'This unit is not under the one you have open.',
        'wrong_status' => 'This cannot be done while the record is ":status". Open it again to see what can be done now.',
        'unknown_step' => 'This step does not exist.',
        'version_conflict' => 'Someone changed this record while you were looking. Open it again and redo your change.',
        'own_approval' => 'You made or sent this scheme, so someone else must approve it.',
        'no_slabs' => 'Add at least one slab (from how much, and what the dealer gets) before sending the scheme for approval.',
        'no_currency' => 'The company has no currency yet. Set it in the company settings first.',
        'budget_closed' => 'This trade budget is closed or in another currency. Pick an open budget, or none.',
        'outside_budget' => 'The scheme must run inside its budget\'s period (:from to :to). Change the dates or pick another budget.',
        'below_accrued' => 'The schemes have already cost :accrued from this budget. The amount cannot be less than that.',
    ],
    'validation' => [
        'reason_needed' => 'Say why, so the maker knows what to change.',
        'ends_before_start' => 'The end date cannot be before the start date.',
        'item_unknown' => 'This item is not in the active item list.',
        'category_unknown' => 'This category is not in the active category list.',
        'combo_item' => 'Each item of a combo needs the least quantity the dealer must buy.',
        'combo_two' => 'A combo needs at least two items.',
        'reward_slab_discount' => 'Each slab of a slab discount gives a % off, and nothing else.',
        'reward_free_goods' => 'Each slab of a free goods scheme gives a free item and quantity, and nothing else.',
        'reward_cash_back' => 'Each slab of a cash-back scheme gives a % cash-back, and nothing else.',
        'reward_combo' => 'Each slab of a combo gives either a % off or a free item, not both.',
        'free_item' => 'Pick an active free item and a quantity above zero.',
        'over_cap' => 'A scheme may take at most :pct% off (rule "Highest scheme discount").',
        'threshold_twice' => 'Each slab needs its own "from" amount.',
        'item_twice' => 'Each item or category only once.',
    ],
];
