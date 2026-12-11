<?php

// The module's info guide (SHOW-2b), English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => 'Works out salaries every month, has them approved and gives each employee a payslip.',
    'does' => [
        'Works out earnings, deductions, overtime and income tax.',
        'Uses attendance for absent days, late days and overtime.',
        'Keeps loans, salary advances and the provident fund.',
        'Pays festival bonuses, increments and final settlements.',
        'Gives a bank file for paying salaries.',
    ],
    'start' => [
        'Set Pay components and Pay structures in the module\'s settings.',
        'Have your adviser check the tax and provident fund settings.',
        'Open Salaries and give each person a salary and an account.',
        'Open Payroll runs, press Start a month, then Calculate.',
        'Check the slips, send them for approval, pay and press Mark paid.',
        'Employees see their slips in My payslips.',
    ],
    'works_with' => [
        'hrm' => 'Gives the employees and their jobs.',
        'attendance' => 'Gives present, absent, late and overtime figures.',
        'accounting' => 'Posts approved salaries to the books.',
        'leave' => 'Adds leave taken as money.',
        'expenses' => 'Pays claims back with the salary.',
        'appraisals' => 'Increments can follow the appraisal band.',
    ],
];
