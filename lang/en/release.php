<?php

return [
    'make' => [
        'no_version_file' => 'The VERSION file is missing or not a version number. Put the current version (for example 0.9.0) in it and commit.',
        'not_newer' => 'Version :next is not newer than :current, which is already released. Use patch, minor, major or a higher number.',
        'dirty' => 'There are uncommitted changes. Commit or stash them first: a release is built only from committed code.',
        'tag_exists' => 'Tag :tag already exists. Each version is released once; choose a new number.',
        'tagged' => 'Tagged :tag.',
        'step_copy' => 'Copying the tagged code…',
        'step_composer' => 'Installing PHP packages without developer tools (composer install --no-dev)…',
        'step_assets' => 'Building the screens (npm run build)…',
        'step_zip' => 'Writing the zip and its checksum…',
        'command_failed' => '":command" failed. Read the message below, fix it and run the release again (the tag stays; release the same number again with the exact version).',
        'done' => 'Release ready: :zip',
        'push_hint' => 'Not pushed. When you are happy with it: git push origin main :tag',
    ],

    'sql' => [
        'mysql_only' => 'install.sql is made from a MySQL database only. Point .env at MySQL and run it again.',
        'step_tables' => 'Building every table in a throwaway database…',
        'step_data' => 'Adding the base data (rules, permissions, plans, countries)…',
        'step_dump' => 'Writing the SQL file…',
        'dump_failed' => 'mysqldump did not work: :error. Give its path with --mysqldump= or MYSQLDUMP in .env.',
        'done' => 'Written: :file (:size MB). Import it in phpMyAdmin into an empty database, then open /install.',
        'skipped' => 'No install.sql in this release: :error',
    ],
    'upgrade' => [
        'not_installed' => 'This copy is not installed yet. Install it first: open /install in the browser or run php artisan app:install.',
        'no_version_file' => 'The VERSION file is missing. Upload the whole release zip again; it contains the file.',
        'downgrade' => 'The database is at version :installed but the uploaded code is :code (older). Going back is not supported: upload :installed or newer.',
        'up_to_date' => 'Already at version :version. Nothing to do.',
        'starting' => 'Upgrading from :from to :to.',
        'backup_skipped' => 'Backup skipped (--no-backup). Make sure you have your own copy of the database.',
        'backup_failed' => 'The backup failed, so nothing was changed. Fix the backup settings (BACKUP_KEY_V1, disk) or make your own database copy and run with --no-backup.',
        'backup_done' => 'Backup written.',
        'step_failed' => 'Step ":step" failed. The site stays in maintenance mode. Fix the problem and run php artisan app:upgrade again, or restore the backup (docs/ops/release.md).',
        'done' => 'Upgrade finished. The site is back online at version :version.',
        'after_failed' => 'Step ":step" failed after the upgrade. The site works; run php artisan :step again when the problem is fixed.',
    ],
];
