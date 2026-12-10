<?php

return [
    'make' => [
        'no_version_file' => 'VERSION ফাইল নেই বা তাতে ঠিক সংস্করণ নম্বর নেই। এখনকার সংস্করণ (যেমন 0.9.0) লিখে commit করুন।',
        'not_newer' => ':next সংস্করণ :current-এর চেয়ে নতুন নয়, আর :current আগেই release হয়েছে। patch, minor, major বা বড় একটা নম্বর দিন।',
        'dirty' => 'কিছু বদল এখনো commit হয়নি। আগে commit বা stash করুন: release শুধু commit করা কোড থেকে হয়।',
        'tag_exists' => ':tag tag আগেই আছে। প্রতিটা সংস্করণ একবারই release হয়; নতুন নম্বর দিন।',
        'tagged' => ':tag tag বসানো হয়েছে।',
        'step_copy' => 'tag করা কোড কপি হচ্ছে…',
        'step_composer' => 'developer tools ছাড়া PHP package বসানো হচ্ছে (composer install --no-dev)…',
        'step_assets' => 'স্ক্রিন build হচ্ছে (npm run build)…',
        'step_zip' => 'zip আর তার checksum লেখা হচ্ছে…',
        'command_failed' => '":command" ব্যর্থ হয়েছে। নিচের বার্তা পড়ে ঠিক করুন, তারপর আবার release চালান (tag থেকে যায়; একই নম্বর দিয়ে আবার চালান)।',
        'done' => 'Release তৈরি: :zip',
        'push_hint' => 'push করা হয়নি। সব ঠিক থাকলে: git push origin main :tag',
    ],

    'sql' => [
        'mysql_only' => 'install.sql শুধু MySQL ডাটাবেস থেকে বানানো যায়। .env-এ MySQL দিয়ে আবার চালান।',
        'step_tables' => 'একটা অস্থায়ী ডাটাবেসে সব টেবিল বানানো হচ্ছে…',
        'step_data' => 'মূল তথ্য (নিয়ম, অনুমতি, প্ল্যান, দেশ) যোগ হচ্ছে…',
        'step_dump' => 'SQL ফাইল লেখা হচ্ছে…',
        'dump_failed' => 'mysqldump চলেনি: :error। --mysqldump= দিয়ে বা .env-এ MYSQLDUMP দিয়ে এর ঠিকানা দিন।',
        'done' => 'লেখা হয়েছে: :file (:size MB)। phpMyAdmin দিয়ে একটা খালি ডাটাবেসে import করুন, তারপর /install খুলুন।',
        'skipped' => 'এই রিলিজে install.sql নেই: :error',
    ],
    'upgrade' => [
        'not_installed' => 'এই কপি এখনো install হয়নি। আগে install করুন: browser-এ /install খুলুন বা php artisan app:install চালান।',
        'no_version_file' => 'VERSION ফাইল নেই। পুরো release zip আবার আপলোড করুন; তাতে ফাইলটা আছে।',
        'downgrade' => 'ডাটাবেস :installed সংস্করণে আছে, কিন্তু আপলোড করা কোড :code (পুরোনো)। পেছনে যাওয়া যায় না: :installed বা নতুন সংস্করণ আপলোড করুন।',
        'up_to_date' => 'আগে থেকেই :version সংস্করণে আছে। কিছু করার নেই।',
        'starting' => ':from থেকে :to-তে আপডেট হচ্ছে।',
        'backup_skipped' => 'Backup বাদ দেওয়া হয়েছে (--no-backup)। নিশ্চিত হোন ডাটাবেসের নিজের কপি আপনার কাছে আছে।',
        'backup_failed' => 'Backup ব্যর্থ, তাই কিছুই বদলানো হয়নি। backup-এর setting (BACKUP_KEY_V1, disk) ঠিক করুন, অথবা নিজে ডাটাবেসের কপি রেখে --no-backup দিয়ে চালান।',
        'backup_done' => 'Backup লেখা হয়েছে।',
        'step_failed' => '":step" ধাপ ব্যর্থ হয়েছে। সাইট maintenance mode-এ থাকছে। সমস্যা ঠিক করে আবার php artisan app:upgrade চালান, অথবা backup ফিরিয়ে আনুন (docs/ops/release.md)।',
        'done' => 'আপডেট শেষ। সাইট আবার চালু, সংস্করণ :version।',
        'after_failed' => 'আপডেটের পরে ":step" ধাপ ব্যর্থ হয়েছে। সাইট চলছে; সমস্যা ঠিক করে আবার php artisan :step চালান।',
    ],
];
