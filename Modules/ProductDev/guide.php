<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Develops a style before production: tech packs, samples, cost sheets and real costs.',
    'does' => [
        'Keeps tech packs with measurements, files and versions.',
        'Follows samples and the buyer\'s answer, round by round.',
        'Works out the cost from materials, minutes and overhead.',
        'Needs approval for cost sheets.',
        'Compares planned cost with what was really used.',
    ],
    'start' => [
        'Open Setup and add a ready-made list for your industry.',
        'Set cost per minute, overhead and profit in the module\'s settings.',
        'Open Tech packs, choose a style and start its tech pack.',
        'Press New sample in Samples and record the buyer\'s answer.',
        'Start the costing from the style, then follow it in Cost sheets.',
    ],
    'works_with' => [
        'factory_erp' => 'Gives the styles, materials and orders.',
        'procurement' => 'Gives buying prices for the cost sheet.',
        'inventory' => 'Gives the materials.',
    ],
];
