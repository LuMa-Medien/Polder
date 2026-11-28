<?php

declare(strict_types=1);

use Polder\Cli\Application;
use Polder\Config\Config;
use Polder\Crypto\KeyRing;
use Polder\Db\Database;
use Polder\Jobs\WorkerRunner;
use Polder\Auth\GoogleJwksVerifier;
use Polder\Auth\GoogleTokenVerifier;
use Polder\Http\AppFactory;
use Polder\Notify\AdminNotifier;
use Polder\Notify\Notifier;
use Polder\Storage\BoxPlacement;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StoragePool;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

use function DI\factory;
use function DI\get;

return [
    Database::class => factory(fn (Config $c) => new Database($c->require('DB_DSN'), $c->get('DB_USER'), $c->get('DB_PASSWORD'))),

    KeyRing::class => factory(fn (Config $c) => new KeyRing($c->path('KEY_DIR'), $c->int('KEK_CURRENT_VERSION', 1))),

    Spool::class => factory(fn (Config $c) => new Spool(
        $c->path('SPOOL_DIR'),
        $c->int('SPOOL_MIN_FREE_PERCENT', 15),
        $c->int('SPOOL_WARN_FREE_PERCENT', 25),
    )),

    StorageBox::class => factory(fn (Config $c) => new StorageBox(
        $c->path('STORAGE_DIR'),
        $c->path('STORAGE_MARKER'),
        $c->path('STORAGE_STATE_FILE', '/run/polder/storage.state'),
        // Prüf-Mount (cache=none), damit Prüfungen nicht nur den lokalen SMB-Seitencache lesen
        $c->path('STORAGE_VERIFY_DIR', $c->path('STORAGE_DIR')),
        1000,
        $c->get('STORAGE_VERIFY_STATE_FILE') === null ? null : $c->path('STORAGE_VERIFY_STATE_FILE'),
    )),

    // Speicherpool (mehrere Storage Boxen). Box 1 = StorageBox aus der Konfiguration (oben); Zugriffe auf
    // Blob-Dateien immer über StoragePool::boxFor($blob), nie direkt über StorageBox.
    StoragePool::class => factory(fn (Config $c, ContainerInterface $ct) => new StoragePool(
        $ct->get(Database::class),
        fn (): StorageBox => $ct->get(StorageBox::class),
        $ct->get(LoggerInterface::class),
        $c->int('STORAGE_RESERVE_PERCENT', 5),
        $c->int('STORAGE_RESERVE_MIN_GB', 50) * 1_000_000_000,
        1000,
        $c->get('RESTIC_REPO_DIR') === null ? null : $c->path('RESTIC_REPO_DIR'),
    )),
    BoxPlacement::class => get(StoragePool::class),

    // Direktmodus für sehr große Dateien (docs/KONZEPT.md Abschnitt 15): ab SPOOL_DIRECT_THRESHOLD_GB (Dezimal-GB,
    // Standard 4) bzw. wenn eine Datei gerade nicht in den Spool passt, Segmente zu SPOOL_DIRECT_SEGMENT_MB direkt auf die Box
    Polder\Storage\DirectStore::class => factory(fn (Config $c, ContainerInterface $ct) => new Polder\Storage\DirectStore(
        $ct->get(Database::class),
        $ct->get(StoragePool::class),
        $ct->get(KeyRing::class),
        $ct->get(Spool::class),
        $ct->get(\Polder\Jobs\JobQueue::class),
        $ct->get(LoggerInterface::class),
        max(1, (int) round((float) ($c->get('SPOOL_DIRECT_THRESHOLD_GB', '4') ?? '4') * 1_000_000_000)),
        Polder\Storage\DirectStore::segmentExpForMb($c->int('SPOOL_DIRECT_SEGMENT_MB', 64)),
        // Schutz der API vor hängenden Mounts: höchstens so viele PHP-FPM-Prozesse schreiben gleichzeitig auf die Box,
        // und nur auf eine Box, die der Watchdog als gesund meldet (Zustand nicht älter als STORAGE_STATE_MAX_AGE s)
        max(1, $c->int('SPOOL_DIRECT_MAX_WRITERS', 2)),
        $c->int('SPOOL_DIRECT_REQUIRE_WATCHDOG', 1) !== 0,
        max(15, $c->int('STORAGE_STATE_MAX_AGE', 60)),
    )),

    LoggerInterface::class => factory(function (Config $c) {
        $log = new Logger('polder');
        $dir = $c->path('LOG_DIR');
        $level = $c->isProduction() ? Level::Info : Level::Debug;
        if (is_dir($dir) && is_writable($dir)) {
            $h = new StreamHandler($dir . '/' . (PHP_SAPI === 'cli' ? 'worker.log' : 'api.log'), $level);
            $h->setFormatter(new JsonFormatter());
            $log->pushHandler($h);
        }
        if (PHP_SAPI === 'cli') {
            $log->pushHandler(new StreamHandler('php://stderr', $level));
        }
        return $log;
    }),

    // EXIF-Ortszeit ohne Offset (Takeout ohne JSON) in DEFAULT_TIMEZONE deuten
    Polder\Import\ExifDateProbe::class => factory(fn (Config $c) => new Polder\Import\ExifDateProbe(
        'exiftool',
        60,
        $c->get('DEFAULT_TIMEZONE', 'Europe/Berlin'),
    )),

    // Benachrichtigungen: Log + FCM-Push an Admin-Geräte + Mail (kritisch)
    Notifier::class => get(AdminNotifier::class),
    // Push an die Geräte eines Kontos (z. B. Workspace-Uploads)
    Polder\Notify\UserNotifier::class => get(AdminNotifier::class),
    AdminNotifier::class => factory(fn (ContainerInterface $ct) => new AdminNotifier(
        $ct->get(Config::class),
        $ct->get(Database::class),
        $ct->get(LoggerInterface::class),
        $ct->get(GuzzleHttp\ClientInterface::class),
        $ct->get(CacheItemPoolInterface::class),
    )),

    // Update-Prüfung: installierte Version aus VERSION im Checkout (eine Ebene über server/)
    Polder\Maintenance\UpdateCheck::class => factory(fn (Config $c, ContainerInterface $ct) => new Polder\Maintenance\UpdateCheck(
        $c,
        $ct->get(Database::class),
        $ct->get(GuzzleHttp\ClientInterface::class),
        $ct->get(Notifier::class),
        $ct->get(LoggerInterface::class),
        dirname($c->baseDir()) . '/VERSION',
    )),

    // HTTP-Client für Google (JWKS, OAuth2) und FCM
    GuzzleHttp\ClientInterface::class => factory(fn () => new GuzzleHttp\Client(['timeout' => 15, 'connect_timeout' => 5])),
    Psr\Http\Client\ClientInterface::class => get(GuzzleHttp\ClientInterface::class),

    // Datei-Cache (Google-JWKS, FCM-Access-Token) in CACHE_DIR
    CacheItemPoolInterface::class => factory(fn (Config $c) => new FilesystemAdapter('polder', 0, $c->path('CACHE_DIR', './var/cache'))),

    // Vorschauen für Dateien: lokaler, verschlüsselter Zwischenspeicher in CACHE_DIR/file-previews (FilePreviewCache)
    Polder\Files\FilePreviewCache::class => factory(fn (Config $c, ContainerInterface $ct) => new Polder\Files\FilePreviewCache(
        $ct->get(KeyRing::class),
        $c->path('CACHE_DIR', './var/cache') . '/file-previews',
        max(0, $c->int('FILE_PREVIEW_CACHE_MB', Polder\Files\FilePreviewCache::DEFAULT_MB)) * 1_048_576,
        max(0, $c->int('FILE_PREVIEW_CACHE_LARGE_MB', Polder\Files\FilePreviewCache::DEFAULT_LARGE_MB)) * 1_048_576,
    )),

    GoogleTokenVerifier::class => factory(fn (Config $c, ContainerInterface $ct) => new GoogleJwksVerifier(
        (string) $c->get('GOOGLE_WEB_CLIENT_ID', ''),
        $c->list('GOOGLE_ANDROID_CLIENT_IDS'),
        $ct->get(Psr\Http\Client\ClientInterface::class),
        new GuzzleHttp\Psr7\HttpFactory(),
        $ct->get(CacheItemPoolInterface::class),
    )),

    // LDAP-Anmeldung: Verbindung über die PHP-Erweiterung ldap (Tests setzen einen Ersatz im Speicher)
    Polder\Auth\Ldap\LdapConnector::class => factory(fn () => new Polder\Auth\Ldap\LdapExtConnector()),

    // Geräte-Backups: restic auf dem Server, Mails an Nutzer (Box-Wahl über BoxPlacement = StoragePool)
    Polder\Backup\ResticRunner::class => factory(fn (Config $c, ContainerInterface $ct) => new Polder\Backup\ResticRunner(
        $c->get('RESTIC_BINARY', '/usr/bin/restic') ?? '/usr/bin/restic',
        $c->path('RESTIC_CACHE_DIR', '/var/cache/polder/restic'),
        $ct->get(LoggerInterface::class),
        $ct->get(\Polder\Jobs\StopSignal::class),
    )),
    // Ordnerbaum-Zwischenspeicher für „Backups durchsuchen“: verschlüsselt in CACHE_DIR/backup-trees (SnapshotTreeCache)
    Polder\Backup\SnapshotTreeCache::class => factory(fn (Config $c, ContainerInterface $ct) => new Polder\Backup\SnapshotTreeCache(
        $ct->get(Database::class),
        $ct->get(KeyRing::class),
        $ct->get(\Polder\Jobs\JobQueue::class),
        $c->path('CACHE_DIR', './var/cache') . '/backup-trees',
        max(0, $c->int('BACKUP_TREE_CACHE_MB', Polder\Backup\SnapshotTreeCache::DEFAULT_MB)) * 1_048_576,
        // Wartezeit der auslösenden Anfrage auf den Aufbau (Standard 3 s; Tests verkürzen sie)
        max(0, $c->int('BACKUP_TREE_CACHE_WAIT_MS', (int) (Polder\Backup\SnapshotTreeCache::WAIT_SECONDS * 1000))) / 1000,
        Polder\Backup\SnapshotTreeCache::MAX_ENTRIES,
        $ct->get(LoggerInterface::class),
    )),
    Polder\Backup\BackupNotifier::class => factory(fn (Config $c, ContainerInterface $ct) => new Polder\Backup\MailBackupNotifier(
        $c,
        $ct->get(LoggerInterface::class),
    )),

    // HTTP-API (Slim)
    Slim\App::class => factory(fn (ContainerInterface $ct) => AppFactory::create($ct)),

    WorkerRunner::class => factory(fn (ContainerInterface $ct) => new WorkerRunner(
        $ct->get(Database::class),
        $ct->get(\Polder\Jobs\JobQueue::class),
        $ct,
        $ct->get(LoggerInterface::class),
        $ct->get(Notifier::class),
        require __DIR__ . '/jobs.php',
        $ct->get(\Polder\Jobs\StopSignal::class),
        $ct->get(\Polder\Modules\Modules::class),
    )),

    Application::class => factory(fn (ContainerInterface $ct) => new Application($ct, require __DIR__ . '/commands.php')),
];
