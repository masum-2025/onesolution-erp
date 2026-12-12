<?php

/*
|--------------------------------------------------------------------------
| Starter project templates (PJ-4c): data, not code
|--------------------------------------------------------------------------
|
| Copied into a company the first time its templates are read, as its own
| project templates (editable, switched off when not wanted, never removed).
| Which starters a company gets is the rule projects.starter_templates
| (a partner, plan, group or company may narrow it, or offer none). A starter
| added here later reaches companies that do not have it yet; one already
| copied is never changed again.
|
| key:          stable name (kept on the copy, so it is copied once).
| name/service: per language; English is required.
| planned_days: how long such a project usually runs.
| milestones:   [title, days after the start, share of the price in basis points]
|               (together 10000 = 100 %).
| roles:        [role, label, people] the project's team needs.
| steps:        [title, days after the start, priority, milestone place (from 1)
|               or null, checklist items].
|
*/

$t = fn (string $en, string $bn) => ['en' => $en, 'bn' => $bn];

return [
    [
        'key' => 'consultancy',
        'name' => $t('Consultancy assignment', 'পরামর্শ সেবার কাজ'),
        'service' => 'Consultancy',
        'planned_days' => 45,
        'milestones' => [
            [$t('Inception report', 'শুরুর প্রতিবেদন'), 10, 3000],
            [$t('Draft report', 'খসড়া প্রতিবেদন'), 30, 4000],
            [$t('Final report', 'চূড়ান্ত প্রতিবেদন'), 45, 3000],
        ],
        'roles' => [
            ['manager', $t('Lead consultant', 'প্রধান পরামর্শক'), 1],
            ['member', $t('Consultant', 'পরামর্শক'), 2],
        ],
        'steps' => [
            [$t('Kick-off meeting with the client', 'ক্লায়েন্টের সাথে শুরুর মিটিং'), 2, 'high', 1, [
                $t('Agree the scope and timeline', 'কাজের পরিধি আর সময়সূচি ঠিক করা'),
                $t('Name the contact people', 'যোগাযোগের মানুষ ঠিক করা'),
                $t('List the documents needed', 'দরকারি কাগজপত্রের তালিকা'),
            ]],
            [$t('Collect information and documents', 'তথ্য আর কাগজপত্র সংগ্রহ'), 7, 'normal', 1, [
                $t('Documents received', 'কাগজপত্র পাওয়া গেছে'),
                $t('Interviews held', 'সাক্ষাৎকার নেওয়া হয়েছে'),
            ]],
            [$t('Write the inception report', 'শুরুর প্রতিবেদন লেখা'), 10, 'normal', 1, []],
            [$t('Analysis', 'বিশ্লেষণ'), 25, 'normal', 2, []],
            [$t('Write the draft report', 'খসড়া প্রতিবেদন লেখা'), 30, 'high', 2, []],
            [$t('Review with the client', 'ক্লায়েন্টের সাথে পর্যালোচনা'), 38, 'normal', 3, [
                $t('Comments collected', 'মতামত নেওয়া হয়েছে'),
                $t('Changes agreed', 'পরিবর্তন ঠিক হয়েছে'),
            ]],
            [$t('Deliver the final report', 'চূড়ান্ত প্রতিবেদন জমা'), 45, 'high', 3, []],
        ],
    ],
    [
        'key' => 'it_agency',
        'name' => $t('Website or app project', 'ওয়েবসাইট বা অ্যাপ প্রজেক্ট'),
        'service' => 'Software development',
        'planned_days' => 60,
        'milestones' => [
            [$t('Design approved', 'ডিজাইন অনুমোদন'), 15, 3000],
            [$t('Ready for testing', 'টেস্টের জন্য প্রস্তুত'), 45, 4000],
            [$t('Go live', 'চালু'), 60, 3000],
        ],
        'roles' => [
            ['manager', $t('Project manager', 'প্রজেক্ট ম্যানেজার'), 1],
            ['member', $t('Designer', 'ডিজাইনার'), 1],
            ['member', $t('Developer', 'ডেভেলপার'), 2],
        ],
        'steps' => [
            [$t('Requirements and sitemap', 'চাহিদা আর পেজের তালিকা'), 5, 'high', 1, [
                $t('Pages and features listed', 'পেজ আর ফিচারের তালিকা'),
                $t('Content owner named', 'লেখা কে দেবেন ঠিক হয়েছে'),
            ]],
            [$t('Design', 'ডিজাইন'), 12, 'normal', 1, [
                $t('Home page design', 'হোম পেজের ডিজাইন'),
                $t('Mobile layout', 'মোবাইলের লেআউট'),
            ]],
            [$t('Client approves the design', 'ক্লায়েন্টের ডিজাইন অনুমোদন'), 15, 'high', 1, []],
            [$t('Build', 'তৈরি'), 40, 'normal', 2, []],
            [$t('Testing', 'টেস্ট'), 50, 'high', 3, [
                $t('Works on phones', 'ফোনে চলে'),
                $t('Forms send', 'ফর্ম পাঠানো যায়'),
                $t('Speed checked', 'গতি দেখা হয়েছে'),
            ]],
            [$t('Training and handover', 'প্রশিক্ষণ আর হস্তান্তর'), 57, 'normal', 3, []],
            [$t('Go live', 'চালু করা'), 60, 'high', 3, [
                $t('Domain pointed', 'ডোমেইন যুক্ত'),
                $t('Backup set', 'ব্যাকআপ চালু'),
            ]],
        ],
    ],
    [
        'key' => 'construction',
        'name' => $t('Construction or interior work', 'নির্মাণ বা ইন্টেরিয়র কাজ'),
        'service' => 'Construction',
        'planned_days' => 90,
        'milestones' => [
            [$t('Mobilisation', 'কাজ শুরু'), 7, 2000],
            [$t('Structure done', 'কাঠামো শেষ'), 50, 4000],
            [$t('Finishing done', 'ফিনিশিং শেষ'), 80, 3000],
            [$t('Handover', 'হস্তান্তর'), 90, 1000],
        ],
        'roles' => [
            ['manager', $t('Site engineer', 'সাইট ইঞ্জিনিয়ার'), 1],
            ['member', $t('Supervisor', 'সুপারভাইজার'), 1],
            ['viewer', $t('Client representative', 'ক্লায়েন্টের প্রতিনিধি'), 1],
        ],
        'steps' => [
            [$t('Site survey and measurement', 'সাইট দেখা আর মাপ'), 3, 'high', 1, [
                $t('Measurements taken', 'মাপ নেওয়া হয়েছে'),
                $t('Photos taken', 'ছবি তোলা হয়েছে'),
            ]],
            [$t('Drawings and bill of quantities', 'নকশা আর মালামালের হিসাব'), 7, 'high', 1, []],
            [$t('Order the materials', 'মালামাল অর্ডার'), 10, 'normal', 2, []],
            [$t('Structure work', 'কাঠামোর কাজ'), 50, 'normal', 2, [
                $t('Safety check', 'নিরাপত্তা দেখা'),
                $t('Quality check', 'মান দেখা'),
            ]],
            [$t('Finishing work', 'ফিনিশিংয়ের কাজ'), 80, 'normal', 3, []],
            [$t('Snag list with the client', 'ক্লায়েন্টের সাথে ত্রুটির তালিকা'), 85, 'high', 4, []],
            [$t('Handover and documents', 'হস্তান্তর আর কাগজপত্র'), 90, 'high', 4, [
                $t('Keys handed over', 'চাবি বুঝিয়ে দেওয়া'),
                $t('Warranty papers given', 'ওয়ারেন্টির কাগজ দেওয়া'),
            ]],
        ],
    ],
    [
        'key' => 'event',
        'name' => $t('Event', 'ইভেন্ট'),
        'service' => 'Event management',
        'planned_days' => 30,
        'milestones' => [
            [$t('Booking confirmed', 'বুকিং নিশ্চিত'), 3, 5000],
            [$t('Event day', 'ইভেন্টের দিন'), 28, 4000],
            [$t('Wrap-up', 'শেষের কাজ'), 30, 1000],
        ],
        'roles' => [
            ['manager', $t('Event manager', 'ইভেন্ট ম্যানেজার'), 1],
            ['member', $t('Coordinator', 'সমন্বয়কারী'), 2],
        ],
        'steps' => [
            [$t('Brief, budget and date', 'চাহিদা, বাজেট আর তারিখ'), 2, 'high', 1, [
                $t('Guest count agreed', 'অতিথির সংখ্যা ঠিক'),
                $t('Budget agreed', 'বাজেট ঠিক'),
            ]],
            [$t('Book the venue', 'ভেন্যু বুক করা'), 5, 'high', 2, []],
            [$t('Vendors: food, decoration, sound', 'সরবরাহকারী: খাবার, সাজসজ্জা, সাউন্ড'), 12, 'normal', 2, [
                $t('Food', 'খাবার'),
                $t('Decoration', 'সাজসজ্জা'),
                $t('Sound and light', 'সাউন্ড আর লাইট'),
            ]],
            [$t('Invitations', 'দাওয়াত পাঠানো'), 14, 'normal', 2, []],
            [$t('Run sheet and rehearsal', 'অনুষ্ঠানসূচি আর মহড়া'), 26, 'normal', 2, []],
            [$t('Event day', 'ইভেন্টের দিন'), 28, 'high', 2, []],
            [$t('Settle vendors and report', 'সরবরাহকারীর হিসাব আর প্রতিবেদন'), 30, 'normal', 3, []],
        ],
    ],
];
