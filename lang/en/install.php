<?php

return [
    'title' => 'Install One Solutions ERP',
    'subtitle' => 'Fill in the steps below once. Afterwards this page closes for good.',

    'sections' => [
        'server' => 'Server check',
        'token' => 'Install token',
        'site' => 'Website address and language',
        'database' => 'Database',
        'services' => 'Cache and background jobs',
        'redis' => 'Redis settings',
        'mail' => 'E-mail (optional)',
        'brand' => 'Your brand',
        'owner' => 'Platform owner account',
    ],

    'checks' => [
        'php' => 'PHP version',
        'extension' => 'PHP extension',
        'database_driver' => 'Database driver',
        'writable' => 'Writable',
        'frontend' => 'Built screens',
        'logo_folder' => 'Logo folder writable',
        'redis' => 'Redis support (optional)',
    ],

    'fix' => [
        'php' => 'Choose PHP 8.3 or newer in your hosting panel (cPanel: "Select PHP Version").',
        'extension' => 'Turn this extension on in your hosting panel, or ask your host.',
        'database_driver' => 'Turn on pdo_mysql (MySQL) or pdo_pgsql (PostgreSQL).',
        'writable' => 'Give the web server write permission to this folder or file (755 for folders, 644 for files).',
        'frontend' => 'Upload the release that includes public/build, or run "npm run build" before uploading.',
        'logo_folder' => 'Make this folder writable to upload a logo now, or add the logo later.',
        'redis' => 'Only needed if you choose Redis below.',
    ],

    'fields' => [
        'token' => 'Install token',
        'app_url' => 'Website address (URL)',
        'locale' => 'Default language',
        'app_env' => 'Server type',
        'db_driver' => 'Database type',
        'db_host' => 'Database host',
        'db_port' => 'Port',
        'db_database' => 'Database name',
        'db_username' => 'Database user',
        'db_password' => 'Database password',
        'services' => 'How to run cache and jobs',
        'redis_host' => 'Redis host',
        'redis_port' => 'Redis port',
        'redis_password' => 'Redis password',
        'mail_host' => 'SMTP host',
        'mail_port' => 'SMTP port',
        'mail_username' => 'SMTP user',
        'mail_password' => 'SMTP password',
        'mail_from' => 'Send e-mails from',
        'brand_name' => 'Company / brand name',
        'brand_color' => 'Main colour',
        'support_email' => 'Support e-mail',
        'logo' => 'Logo',
        'owner_name' => 'Your name',
        'owner_email' => 'Your e-mail (login)',
        'owner_password' => 'Password',
        'owner_password_confirmation' => 'Password again',
        'demo' => 'Add the product demos (a demo school, hospital and shop)',
        'website_first' => 'Show the company website first on the address',
    ],

    'options' => [
        'production' => 'Live server (hosting / VPS)',
        'local' => 'Local computer (testing)',
        'basic' => 'Basic: files and database (any shared hosting)',
        'redis' => 'Redis (VPS, faster)',
    ],

    'hints' => [
        'token' => 'For safety, only the server owner can install. Open this file with cPanel File Manager or SSH and copy the code:',
        'app_url' => 'The address people will open, e.g. https://erp.example.com',
        'app_env' => 'Choose "Live server" for real customers: errors are not shown to visitors.',
        'database' => 'Create an empty database and a user in your hosting panel first (cPanel: "MySQL Databases"), then enter them here.',
        'db_port' => 'Leave empty: 3306 for MySQL, 5432 for PostgreSQL.',
        'services' => 'Not sure? Choose Basic. You can switch to Redis later in .env.',
        'mail' => 'Add SMTP now to send login and verification e-mails, or later in .env.',
        'brand' => 'Your clients see this name, colour and logo. You can change all of it later.',
        'logo' => 'PNG, JPG or WebP, up to 1 MB. Choose the file again if the page shows an error.',
        'owner' => 'This account runs the platform: partners, plans and clients. Keep the password safe.',
        'owner_password' => 'At least 12 characters.',
        'demo' => 'Visitors open them from the website\'s "See the demo" links. Demo accounts can look but never change anything.',
        'website_first' => 'Visitors see the website at "/"; the sign-in page stays at /login. Works on a domain, a subdomain or a folder.',
        'wait' => 'Installing takes a few minutes. Do not close the page.',
    ],

    'actions' => [
        'check' => 'Check the database connection',
        'install' => 'Install now',
    ],

    'notices' => [
        'database_ok' => 'Connected. The database is empty and ready.',
        'database_has_users' => 'Connected, but this database already has users. Choose an empty database to install.',
    ],

    'steps' => [
        'checks' => 'Database checked',
        'environment' => 'Settings saved (.env)',
        'tables' => 'Tables created',
        'data' => 'Starting data added',
        'owner' => 'Owner account made',
        'done' => 'Installer locked',
    ],

    'errors' => [
        'token' => 'This install token is wrong. Copy it again from the file on the server.',
        'requirements' => 'The server is missing something marked ✗ above. Fix it, then reload this page.',
        'fix_below' => 'Some fields need attention. See the red messages below.',
        'database' => 'Could not connect to the database. Check the host, name, user and password.',
        'database_has_users' => 'This database already has users. The installer never empties a database: choose an empty one.',
        'redis' => 'Could not connect to Redis. Check the host and password, or choose Basic.',
        'already_installed' => 'This copy is already installed.',
        'env_not_writable' => 'Could not save the .env file. Make the main folder writable.',
        'env_newline' => 'A value contains a line break. Please type it on one line.',
        'logo' => 'The logo must be a PNG, JPG or WebP image.',
        'logo_folder' => 'Could not save the logo: make public/brand/house writable, or install without a logo.',
        'step_failed' => 'Installing stopped part way. Fix the problem shown and press Install again: it continues where it stopped.',
    ],

    'done' => [
        'title' => 'Installed!',
        'login' => 'Sign in at :url with :email and the password you chose.',
        'open' => 'Open the sign-in page',
        'next' => 'One last step on the server',
        'cron' => 'Add this cron job (cPanel: "Cron Jobs", every minute) so reminders and scheduled work run:',
        'queue' => 'With Basic mode, also add this one so e-mails and background jobs are sent:',
        'locked' => 'The installer is now closed. To install again you must delete storage/app/installed.lock on the server.',
    ],

    'cli' => [
        'marked' => 'Marked as installed. The web installer is closed.',
        'already_hint' => 'This server already has a .env. To keep it and only close the installer, run: php artisan app:install --mark-installed',
    ],
];
