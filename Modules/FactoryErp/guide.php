<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Runs a garments factory\'s orders from style and materials to shipping and export money.',
    'does' => [
        'Keeps buyers\' orders by size and colour, and each style\'s bill of materials.',
        'Follows pieces through cutting, bundles, sewing and finishing.',
        'Records line output, line stops, work in progress and job work.',
        'Checks quality: incoming goods, inline, final and corrective actions.',
        'Makes packing lists and export documents.',
        'Follows letters of credit, BTB L/Cs, export money and cash incentive.',
    ],
    'start' => [
        'Set Products, stages and words and Sewing lines in the module\'s settings.',
        'Open Styles and BOM, add a style, its materials and its operations.',
        'Open Orders, press New order, write the pieces and confirm it.',
        'Give materials and write the cutting on the order\'s page.',
        'Write sewing in Line output and checks in Quality (QC).',
        'Pack in Packing lists and prepare the papers in Export documents.',
    ],
    'works_with' => [
        'inventory' => 'Keeps fabric, trims and finished goods.',
        'accounting' => 'Posts stock, export money and incentive to the books.',
        'crm' => 'Keeps the buyers.',
        'procurement' => 'Goods received from suppliers come to incoming inspection.',
        'payroll' => 'Pays piece tickets with the salary.',
        'merchandising' => 'Brings in orders from buyers\' inquiries.',
    ],
];
