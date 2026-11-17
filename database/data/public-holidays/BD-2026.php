<?php

/*
| Bangladesh, public holidays of 2026. Data, not code: the Calendar module
| lists these for an institution to import into its own holidays (students
| and/or staff), where every day can still be changed. Days that follow the
| moon ('moon' => true) are estimates until the government confirms them;
| check the government's yearly holiday notice before importing. Holidays of
| other religions and optional (executive order) days are added by each
| institution, or here once the yearly notice is checked.
*/

return [
    'country' => 'BD',
    'year' => 2026,
    'source' => 'Fixed national days; moon days estimated. Verify with the government\'s yearly public holiday notice.',
    'days' => [
        ['key' => 'shab_e_barat', 'on' => '2026-02-04', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Shab-e-Barat', 'bn' => 'শবে বরাত']],
        ['key' => 'shaheed_day', 'on' => '2026-02-21', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Shaheed Day and International Mother Language Day', 'bn' => 'শহীদ দিবস ও আন্তর্জাতিক মাতৃভাষা দিবস']],
        ['key' => 'shab_e_qadr', 'on' => '2026-03-17', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Shab-e-Qadr', 'bn' => 'শবে কদর']],
        ['key' => 'eid_ul_fitr', 'on' => '2026-03-20', 'ends_on' => '2026-03-22', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Eid-ul-Fitr', 'bn' => 'ঈদুল ফিতর']],
        ['key' => 'independence_day', 'on' => '2026-03-26', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Independence and National Day', 'bn' => 'স্বাধীনতা ও জাতীয় দিবস']],
        ['key' => 'bangla_new_year', 'on' => '2026-04-14', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Bangla New Year (Pohela Boishakh)', 'bn' => 'বাংলা নববর্ষ (পহেলা বৈশাখ)']],
        ['key' => 'may_day', 'on' => '2026-05-01', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'May Day', 'bn' => 'মে দিবস']],
        ['key' => 'eid_ul_azha', 'on' => '2026-05-26', 'ends_on' => '2026-05-28', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Eid-ul-Azha', 'bn' => 'ঈদুল আজহা']],
        ['key' => 'ashura', 'on' => '2026-06-26', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Ashura', 'bn' => 'আশুরা']],
        ['key' => 'july_uprising_day', 'on' => '2026-08-05', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'July Mass Uprising Day', 'bn' => 'জুলাই গণঅভ্যুত্থান দিবস']],
        ['key' => 'eid_e_miladunnabi', 'on' => '2026-08-26', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Eid-e-Miladunnabi', 'bn' => 'ঈদে মিলাদুন্নবী']],
        ['key' => 'victory_day', 'on' => '2026-12-16', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Victory Day', 'bn' => 'বিজয় দিবস']],
        ['key' => 'christmas', 'on' => '2026-12-25', 'kind' => 'religious', 'moon' => false,
            'name' => ['en' => 'Christmas Day', 'bn' => 'যিশুখ্রিস্টের জন্মদিন (বড়দিন)']],
    ],
];
