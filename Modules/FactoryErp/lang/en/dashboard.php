<?php

// Factory widgets and what needs attention.
return [
    'open' => 'Pieces in open orders',
    'open_hint' => '{0} No order is open.|{1} In the one confirmed or running order.|[2,*] In :count confirmed or running orders.',
    'shipping' => 'Shipping soon',
    'pieces' => ':count pcs',
    'attention_ship_soon' => 'Orders shipping soon, not in production yet',
    'today' => 'Sewn today',
    'today_hint' => ':rate% rejects',
    'lines' => 'Lines today',
    'line_bar' => ':line (:rate% rejects)',
    'wip' => 'Work in progress',
    'wip_hint' => '{0} No order is open.|{1} In the one open order.|[2,*] In :count open orders.',
    'attention_rejects' => 'Lines with many rejects today',
    'efficiency' => 'Line efficiency today (%)',
    'efficiency_hint' => 'Target :target%',
    'quality' => 'Defects found today',
    'quality_hint' => 'DHU :dhu · :checked pieces checked',
    'attention_dhu' => 'Lines with a high DHU today',
    'attention_capa' => 'Corrective actions past due',
    'attention_lc_expiring' => 'Letters of credit expiring soon',
    'attention_btb_maturing' => 'BTB L/C payments due soon',
    'attention_lc_amendments' => 'L/C amendments waiting for approval',
    'attention_export_due' => 'Export payments due soon',
];
