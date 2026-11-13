<?php

/*
| Ready-made design: an exam admit card in Bangla (A5 landscape, two to an
| A4 page), with the photo, class, roll, the exam and the student's routine
| (one paper a line). Issued from the exam (education_exams), not from the
| documents page. Added as a draft; the institution adds its logo, then makes it active.
*/

return [
    'key' => 'bd_admit_card',
    'kind' => 'admit_card',
    'name' => ['en' => 'Exam admit card (Bangla)', 'bn' => 'পরীক্ষার প্রবেশপত্র'],
    'description' => ['en' => 'A5, two to an A4 page: photo, class, roll, the exam and its routine, QR check.', 'bn' => 'A5, এক A4 পাতায় দুটি: ছবি, শ্রেণি, রোল, পরীক্ষা ও রুটিন, QR যাচাই।'],
    'locale' => 'bn',
    'sectors' => ['school', 'college', 'madrasa', 'university', 'coaching'],
    'page' => ['size' => 'a5', 'orientation' => 'landscape'],
    'inputs' => [],
    'layout' => [
        'background' => ['color' => '#ffffff', 'asset_id' => null],
        'elements' => [
            ['id' => 'frame', 'type' => 'box', 'x' => 40, 'y' => 40, 'w' => 2020, 'h' => 1400, 'color' => '#1e3a8a', 'thickness' => 6, 'fill' => null, 'radius' => 0],
            ['id' => 'school', 'type' => 'text', 'x' => 100, 'y' => 80, 'w' => 1900, 'h' => 110, 'text' => '{institution.name}', 'size' => 200, 'weight' => 'bold', 'align' => 'center', 'color' => '#1e3a8a'],
            ['id' => 'exam', 'type' => 'text', 'x' => 100, 'y' => 195, 'w' => 1900, 'h' => 80, 'text' => '{exam.name} — {exam.session}', 'size' => 140, 'align' => 'center', 'color' => '#0f172a'],
            ['id' => 'title_band', 'type' => 'box', 'x' => 800, 'y' => 290, 'w' => 500, 'h' => 90, 'color' => null, 'thickness' => 0, 'fill' => '#1e3a8a', 'radius' => 20],
            ['id' => 'title', 'type' => 'text', 'x' => 800, 'y' => 300, 'w' => 500, 'h' => 70, 'text' => 'প্রবেশপত্র', 'size' => 150, 'weight' => 'bold', 'align' => 'center', 'color' => '#ffffff'],
            ['id' => 'photo', 'type' => 'photo', 'x' => 1730, 'y' => 290, 'w' => 260, 'h' => 320, 'fit' => 'cover', 'radius' => 0],
            [
                'id' => 'details', 'type' => 'text', 'x' => 100, 'y' => 420, 'w' => 1580, 'h' => 300, 'size' => 120, 'line_height' => 150, 'color' => '#0f172a',
                'text' => "নাম: {student.name}\nশ্রেণি: {level}   শাখা: {section}   রোল: {roll}\nআইডি: {student.code}   পরীক্ষা: {exam.dates}",
            ],
            ['id' => 'routine_title', 'type' => 'text', 'x' => 100, 'y' => 740, 'w' => 1500, 'h' => 70, 'text' => 'পরীক্ষার রুটিন', 'size' => 120, 'weight' => 'bold', 'color' => '#1e3a8a'],
            ['id' => 'routine', 'type' => 'text', 'x' => 100, 'y' => 815, 'w' => 1580, 'h' => 460, 'text' => '{exam.routine}', 'size' => 95, 'line_height' => 135, 'color' => '#1e293b'],
            ['id' => 'qr', 'type' => 'qr', 'x' => 1770, 'y' => 680, 'w' => 220, 'h' => 220, 'color' => '#0f172a'],
            ['id' => 'number', 'type' => 'text', 'x' => 1700, 'y' => 910, 'w' => 330, 'h' => 50, 'text' => '{document.number}', 'size' => 75, 'align' => 'center', 'color' => '#475569'],
            ['id' => 'sign', 'type' => 'line', 'x' => 1600, 'y' => 1320, 'w' => 400, 'h' => 0, 'color' => '#64748b', 'thickness' => 3],
            ['id' => 'sign_text', 'type' => 'text', 'x' => 1600, 'y' => 1330, 'w' => 400, 'h' => 60, 'text' => 'পরীক্ষা নিয়ন্ত্রক', 'size' => 100, 'align' => 'center', 'color' => '#475569'],
            ['id' => 'note', 'type' => 'text', 'x' => 100, 'y' => 1320, 'w' => 1400, 'h' => 90, 'text' => 'পরীক্ষার হলে এই প্রবেশপত্র সঙ্গে আনতে হবে।', 'size' => 90, 'color' => '#475569'],
        ],
    ],
];
