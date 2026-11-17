<?php

/*
| Bangladesh, public holidays of 2027. Data, not code (see BD-2026.php).
| Days that follow the moon are estimates until the government confirms
| them; check the yearly public holiday notice before importing.
*/

return [
    'country' => 'BD',
    'year' => 2027,
    'source' => 'Fixed national days; moon days estimated. Verify with the government\'s yearly public holiday notice.',
    'days' => [
        ['key' => 'shab_e_barat', 'on' => '2027-01-24', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Shab-e-Barat', 'bn' => 'শবে বরাত']],
        ['key' => 'shaheed_day', 'on' => '2027-02-21', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Shaheed Day and International Mother Language Day', 'bn' => 'শহীদ দিবস ও আন্তর্জাতিক মাতৃভাষা দিবস']],
        ['key' => 'shab_e_qadr', 'on' => '2027-03-06', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Shab-e-Qadr', 'bn' => 'শবে কদর']],
        ['key' => 'eid_ul_fitr', 'on' => '2027-03-09', 'ends_on' => '2027-03-11', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Eid-ul-Fitr', 'bn' => 'ঈদুল ফিতর']],
        ['key' => 'independence_day', 'on' => '2027-03-26', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Independence and National Day', 'bn' => 'স্বাধীনতা ও জাতীয় দিবস']],
        ['key' => 'bangla_new_year', 'on' => '2027-04-14', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Bangla New Year (Pohela Boishakh)', 'bn' => 'বাংলা নববর্ষ (পহেলা বৈশাখ)']],
        ['key' => 'may_day', 'on' => '2027-05-01', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'May Day', 'bn' => 'মে দিবস']],
        ['key' => 'eid_ul_azha', 'on' => '2027-05-16', 'ends_on' => '2027-05-18', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Eid-ul-Azha', 'bn' => 'ঈদুল আজহা']],
        ['key' => 'ashura', 'on' => '2027-06-15', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Ashura', 'bn' => 'আশুরা']],
        ['key' => 'july_uprising_day', 'on' => '2027-08-05', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'July Mass Uprising Day', 'bn' => 'জুলাই গণঅভ্যুত্থান দিবস']],
        ['key' => 'eid_e_miladunnabi', 'on' => '2027-08-15', 'kind' => 'religious', 'moon' => true,
            'name' => ['en' => 'Eid-e-Miladunnabi', 'bn' => 'ঈদে মিলাদুন্নবী']],
        ['key' => 'victory_day', 'on' => '2027-12-16', 'kind' => 'national', 'moon' => false,
            'name' => ['en' => 'Victory Day', 'bn' => 'বিজয় দিবস']],
        ['key' => 'christmas', 'on' => '2027-12-25', 'kind' => 'religious', 'moon' => false,
            'name' => ['en' => 'Christmas Day', 'bn' => 'যিশুখ্রিস্টের জন্মদিন (বড়দিন)']],
    ],
];
