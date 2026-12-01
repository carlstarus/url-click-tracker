<?php
declare(strict_types=1);

// The installer in the install/ folder writes config.php for you.
// To set it up by hand, copy this file to config.php, fill in your own values,
// import migrations/001_schema.sql, and create an admin user.

if (!defined('TRACKINGAPP_BOOTSTRAPPED')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden';
    exit;
}

return [
    'app' => [
        'name' => 'URL Click Tracker',
        'env' => 'production',
        'timezone' => 'America/New_York',
        // Optional. The full address of the tracker, with no trailing slash, for example
        // 'https://example.com/tracker'. Leave empty to detect it automatically.
        // Set it if you use a proxy or CDN and links show http or the wrong path.
        'url' => '',
        // Long random string, used to hash visitor IP addresses
        'secret_key' => 'CHANGE_ME_TO_A_LONG_RANDOM_SECRET_KEY',
    ],
    'setup' => [
        // A different long random string, used to open /admin/migrate.php?key=...
        'migrate_key' => 'CHANGE_ME_TO_A_LONG_RANDOM_MIGRATE_KEY',
    ],
    'db' => [
        'host' => 'localhost',
        'name' => 'your_database',
        'user' => 'your_database_user',
        'pass' => 'your_database_password',
        'charset' => 'utf8mb4',
    ],
];
