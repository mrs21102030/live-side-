<?php
// AutoWebix backend config SAMPLE — placeholder only, no real values.
// Preferred setup: open backend/install.php in the browser once; it writes
// the real backend/config.php for you. Then DELETE backend/install.php.
// Manual setup: copy this file to backend/config.php and fill your own
// database values on the server. Never share the filled config.php.
return [
    'installed' => false,
    'db_driver' => 'mysql',
    'db_host' => 'localhost',
    'db_name' => 'YOUR_DATABASE_NAME',
    'db_user' => 'YOUR_DATABASE_USER',
    'db_pass' => 'YOUR_DATABASE_PASSWORD',
    'db_sqlite_path' => __DIR__ . '/autowebix.sqlite',
    'notify_email' => 'info@autowebix.com',
    'from_email' => 'no-reply@autowebix.com',
    'site_name' => 'AutoWebix',
    'google_client_id' => '',
];
