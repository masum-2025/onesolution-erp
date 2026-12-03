<?php

// Permission labels (manifest "permissions"), key = part after "dealer_sales.".
return [
    'view' => 'View dealer price lists, dealer prices, credit and deposits (only dealers of the territories you look after)',
    'edit' => 'Make and change price lists, send them for approval, and ask for credit changes and holds',
    'approve' => 'Approve or send back price lists and credit changes, and archive active price lists',
    'deposits' => 'Record and undo dealer security deposits',
    'deliver' => 'Deliver confirmed dealer orders from the depot (stock goes out, the invoice is written)',
    'collect' => 'Record money collected from dealers (cash, cheque, mobile wallet, bank deposit)',
    'clear' => 'Deposit, clear, bounce or cancel dealer cheques (never the ones you collected yourself)',
];
