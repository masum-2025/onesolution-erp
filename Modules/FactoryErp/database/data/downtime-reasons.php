<?php

/*
| Why a line stands still: the reasons a company starts with (it adds,
| renames and switches off its own). Names in English and Bangla; the
| category groups them in reports.
*/

return [
    ['code' => 'MACHINE', 'category' => 'machine', 'name' => ['en' => 'Machine breakdown', 'bn' => 'মেশিন নষ্ট']],
    ['code' => 'POWER', 'category' => 'power', 'name' => ['en' => 'Power cut', 'bn' => 'বিদ্যুৎ নেই']],
    ['code' => 'NO_INPUT', 'category' => 'material', 'name' => ['en' => 'Waiting for input', 'bn' => 'কাজের মাল নেই']],
    ['code' => 'NO_TRIMS', 'category' => 'material', 'name' => ['en' => 'Waiting for trims or accessories', 'bn' => 'এক্সেসরিজের অপেক্ষা']],
    ['code' => 'QUALITY', 'category' => 'quality', 'name' => ['en' => 'Quality problem / rework', 'bn' => 'মানের সমস্যা / রিওয়ার্ক']],
    ['code' => 'CHANGEOVER', 'category' => 'planning', 'name' => ['en' => 'Product changeover', 'bn' => 'স্টাইল বদল']],
    ['code' => 'NO_OPERATOR', 'category' => 'planning', 'name' => ['en' => 'Operator absent', 'bn' => 'অপারেটর অনুপস্থিত']],
    ['code' => 'MEETING', 'category' => 'other', 'name' => ['en' => 'Meeting or training', 'bn' => 'মিটিং বা ট্রেনিং']],
];
