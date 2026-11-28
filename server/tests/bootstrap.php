<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// Tests laufen gegen die Datenbank aus POLDER_TEST_DB_DSN (Standard: lokale polder_test)
// und ein temporäres Verzeichnis für Spool, Storage Box und Schlüssel.
$tmp = sys_get_temp_dir() . '/polder-test-' . getmypid();
@mkdir($tmp, 0777, true);
$env = [
    'APP_ENV' => 'test',
    // Einstellungen aus der Verwaltung nicht automatisch über die Konfiguration legen (eigener Test)
    'SETTINGS_OVERLAY' => '0',
    'DB_DSN' => getenv('POLDER_TEST_DB_DSN') ?: 'pgsql:host=127.0.0.1;dbname=polder_test',
    'DB_USER' => getenv('POLDER_TEST_DB_USER') ?: 'polder',
    'DB_PASSWORD' => getenv('POLDER_TEST_DB_PASSWORD') ?: 'polder',
    'SPOOL_DIR' => "$tmp/spool",
    'STORAGE_DIR' => "$tmp/box/polder",
    'STORAGE_MARKER' => "$tmp/box/polder/.polder-mount-marker",
    'STORAGE_STATE_FILE' => "$tmp/storage.state",
    // Speicherpool: keine Reserve auf der (evtl. fast vollen) Testplatte
    'STORAGE_RESERVE_PERCENT' => '0',
    'STORAGE_RESERVE_MIN_GB' => '0',
    'KEY_DIR' => "$tmp/keys",
    'KEK_CURRENT_VERSION' => '1',
    'LOG_DIR' => "$tmp/log",
    'CACHE_DIR' => "$tmp/cache",
    'SESSION_TTL_DAYS' => '180',
    'TRASH_RETENTION_DAYS' => '30',
    'GOOGLE_WEB_CLIENT_ID' => 'test-web-client.apps.googleusercontent.com',
    'GOOGLE_ANDROID_CLIENT_IDS' => 'test-android-client.apps.googleusercontent.com',
    'ALERT_MAIL_TO' => 'alerts@example.org',
    'PUBLIC_URL' => 'https://polder.example.org',
    // Ordnerbaum-Zwischenspeicher: kurz auf den Aufbau warten (es läuft kein Worker)
    'BACKUP_TREE_CACHE_WAIT_MS' => '200',
];
foreach ($env as $k => $v) {
    putenv("$k=$v");
}
define('POLDER_TEST_TMP', $tmp);
define('POLDER_TEST_ENV', $env);

register_shutdown_function(static function () use ($tmp): void {
    exec('rm -rf ' . escapeshellarg($tmp));
});
