<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Import\ExifDateProbe;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Jobs\StopSignal;
use Polder\Jobs\WorkerRunner;
use Polder\Maintenance\Scheduler;
use Polder\Media\ExternalTool;
use Polder\Media\IngestService;
use Polder\Media\MediaExtractHandler;
use Polder\Media\RawPairLinker;
use Polder\Media\SandboxUnavailableException;
use Polder\Media\ToolWorkdir;
use Polder\Notify\AdminNotifier;
use Polder\Storage\RecoveryScanner;
use Polder\Storage\StoreBlobHandler;
use Polder\Tests\Http\HttpTestCase;
use Polder\Tests\Support\RecordingMailer;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Review Runde 2 – Worker/Queue, Scheduler, Notifier, Sandbox, Zeitzonen, Wiederherstellung.
 */
final class Review2MiscTest extends HttpTestCase
{
    private int $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
    }

    protected function tearDown(): void
    {
        ExternalTool::configure('none');
        parent::tearDown();
    }

    private function ingest(string $name, string $takenAt, string $source = 'upload', int $bytes = 1500): string
    {
        [$path, $sha] = $this->spoolFile($bytes);
        return $this->c->get(IngestService::class)->ingest($this->uid, $path, $sha, ['taken_at' => $takenAt, 'taken_at_source' => $source], ['original_filename' => $name, 'relative_path' => 'DCIM/100CANON/'])['media_id'];
    }

    // ---- M5: Notifier ----------------------------------------------------------------------

    /** @param array<string, string> $extra */
    private function adminNotifier(MockHandler $mock, ?RecordingMailer $mailer, array $extra = []): AdminNotifier
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $file = POLDER_TEST_TMP . '/sa2.json';
        file_put_contents($file, json_encode(['client_email' => 'x@test.iam.gserviceaccount.com', 'private_key' => $pem]));
        $env = POLDER_TEST_ENV + ['FCM_PROJECT_ID' => 'p', 'FCM_SERVICE_ACCOUNT_FILE' => $file] + $extra;
        if ($mailer !== null) {
            $env['MAIL_FROM'] = 'cloud@example.org';
            $env['SMTP_DSN'] = 'null://null';
        }
        $admin = $this->createUser('active', 'admin@example.org', true);
        $this->db->exec("INSERT INTO sessions (user_id, token_hash, expires_at, fcm_token) VALUES (?, ?, now() + interval '1 day', 'tok')", [$admin, Database::bytes(random_bytes(32))]);
        return new AdminNotifier(Config::fromArray($env), $this->db, new NullLogger(), new Client(['handler' => HandlerStack::create($mock)]), new ArrayAdapter(), $mailer);
    }

    public function testDedupeIsReleasedWhenNothingWasDelivered(): void
    {
        $mock = new MockHandler([new Response(500, [], 'kaputt'), new Response(200, [], json_encode(['access_token' => 't'])), new Response(200, [], '{}')]);
        $n = $this->adminNotifier($mock, null);
        $r = $n->deliver('warning', 'Box weg', 'x', 'storage-down');
        self::assertSame(0, $r['push_sent']);
        // nichts angekommen → nächster Versuch sendet wieder (statt eine Stunde entprellt)
        $r = $n->deliver('warning', 'Box weg', 'x', 'storage-down');
        self::assertFalse($r['suppressed']);
        self::assertSame(1, $r['push_sent']);
        self::assertTrue($n->deliver('warning', 'Box weg', 'x', 'storage-down')['suppressed']);
    }

    public function testRateLimitCapsNotificationsPerHour(): void
    {
        $mock = new MockHandler([new Response(200, [], json_encode(['access_token' => 't'])), new Response(200, [], '{}'), new Response(200, [], '{}')]);
        $n = $this->adminNotifier($mock, null, ['NOTIFY_MAX_PER_HOUR' => '2']);
        self::assertSame(1, $n->deliver('info', 'a', 'x', 'k1')['push_sent']);
        self::assertSame(1, $n->deliver('info', 'b', 'x', 'k2')['push_sent']);
        $r = $n->deliver('info', 'c', 'x', 'k3');
        self::assertTrue($r['rate_limited']);
        self::assertSame(0, $r['push_sent']);
    }

    public function testSmtpTransportGetsShortTimeout(): void
    {
        // Verbindung zu einem geschlossenen Port: mit kurzem Zeitlimit kein Hängen, Fehler wird nur geloggt
        $n = new AdminNotifier(Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'a@b.de', 'SMTP_DSN' => 'smtp://10.255.255.1:25', 'SMTP_TIMEOUT' => '1']),
            $this->db, new NullLogger(), new Client(), new ArrayAdapter());
        $t = microtime(true);
        $r = $n->deliver('critical', 'Test', 'x');
        self::assertFalse($r['mail_sent']);
        self::assertLessThan(10, microtime(true) - $t);
    }

    public function testNotifySendCanClearDedupe(): void
    {
        $this->db->exec("INSERT INTO system_state (key, value) VALUES ('notify:storage-down', '{}')");
        $mem = fopen('php://memory', 'w+');
        self::assertNotFalse($mem);
        $code = $this->c->get(Application::class)->run(['polder', 'notify:send', '--dedupe-clear=storage-down'], new Output($mem, $mem));
        self::assertSame(0, $code);
        self::assertNull($this->db->value("SELECT 1 FROM system_state WHERE key = 'notify:storage-down'"));
        self::assertSame([], $this->notifier->sent, 'nur freigeben, nichts senden');
        // kombiniert mit einer Entwarnung
        $this->db->exec("INSERT INTO system_state (key, value) VALUES ('notify:storage-down', '{}')");
        $code = $this->c->get(Application::class)->run(['polder', 'notify:send', '--dedupe-clear=storage-down', '--level=info', '--title=Box wieder da'], new Output($mem, $mem));
        self::assertSame(0, $code);
        self::assertNull($this->db->value("SELECT 1 FROM system_state WHERE key = 'notify:storage-down'"));
        self::assertSame(['Box wieder da'], $this->notifier->titles());
    }

    // ---- N5/M7/N3: Worker, Queue, Scheduler -------------------------------------------------

    public function testSchedulerRunsMonitorInline(): void
    {
        $planned = $this->c->get(Scheduler::class)->tick(new \DateTimeImmutable('2026-10-14T10:02:00Z'));
        self::assertContains('monitor.check', $planned);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'monitor.check'"));
        self::assertNotNull($this->db->value("SELECT value FROM system_state WHERE key = 'monitor:last_check'"));
    }

    public function testCompleteDoesNotTouchJobOfAnotherWorker(): void
    {
        $q = $this->c->get(JobQueue::class);
        $id = (int) $q->enqueue('media', 'x', [], null);
        $q->reserve('media', 'w1');
        // releaseStale + anderer Worker übernimmt
        $this->db->exec("UPDATE jobs SET locked_by = 'w2' WHERE id = ?", [$id]);
        $q->complete($id, 'w1');
        self::assertSame('running', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$id]));
        $q->complete($id, 'w2');
        self::assertSame('done', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$id]));
    }

    public function testEnqueueNotifiesOnlyTheQueueChannel(): void
    {
        $pdo = new \PDO(POLDER_TEST_ENV['DB_DSN'], POLDER_TEST_ENV['DB_USER'], POLDER_TEST_ENV['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('LISTEN ' . JobQueue::channel('packs'));
        $this->c->get(JobQueue::class)->enqueue('media', 'x');
        self::assertFalse(@$pdo->pgsqlGetNotify(\PDO::FETCH_ASSOC, 200));
        $this->c->get(JobQueue::class)->enqueue('packs', 'x');
        $n = @$pdo->pgsqlGetNotify(\PDO::FETCH_ASSOC, 2000);
        self::assertNotFalse($n);
        self::assertSame('polder_jobs_packs', $n['message']);
    }

    public function testWorkerKeepsRunningUntilMinRuntimeAndStopsOnSignal(): void
    {
        $stop = new StopSignal();
        $count = new \ArrayObject();
        $handler = new class ($stop, $count) implements JobHandler {
            /** @param \ArrayObject<int, int> $count */
            public function __construct(private readonly StopSignal $stop, private readonly \ArrayObject $count)
            {
            }

            public function handle(array $payload): void
            {
                $this->count[] = 1;
                if (count($this->count) >= 3) {
                    $this->stop->request();
                }
            }
        };
        $this->c->set(get_class($handler), $handler);
        $q = $this->c->get(JobQueue::class);
        for ($i = 0; $i < 4; $i++) {
            $q->enqueue('media', 'test.ok', ['i' => $i]);
        }
        $runner = new WorkerRunner($this->db, $q, $this->c, new NullLogger(), $this->notifier, ['test.ok' => get_class($handler)], $stop);
        // Jobgrenze 1, aber Mindestlaufzeit: arbeitet weiter, bis das Halt-Signal kommt
        $runner->run('media', 1, WorkerRunner::MAX_MEMORY_MB, 3600);
        self::assertCount(3, $count);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE state = 'queued'"));
    }

    public function testCountedRetryEndsAsFailedAfterMaxAttempts(): void
    {
        $handler = new class implements JobHandler {
            public function handle(array $payload): void
            {
                throw new RetryLater('Quelldatei nicht verfügbar', 1, true);
            }
        };
        $this->c->set(get_class($handler), $handler);
        $q = $this->c->get(JobQueue::class);
        $id = (int) $q->enqueue('media', 'test.retry', [], null, 0, 100, 2);
        $runner = new WorkerRunner($this->db, $q, $this->c, new NullLogger(), $this->notifier, ['test.retry' => get_class($handler)]);
        $runner->run('media', 1, WorkerRunner::MAX_MEMORY_MB, 0);
        self::assertSame('queued', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->db->value('SELECT attempts FROM jobs WHERE id = ?', [$id]), 'Versuch bleibt gezählt');
        $this->db->exec('UPDATE jobs SET run_after = now() WHERE id = ?', [$id]);
        $runner->run('media', 1, WorkerRunner::MAX_MEMORY_MB, 0);
        self::assertSame('failed', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$id]));
        self::assertSame(['Job failed permanently'], $this->notifier->titles());
    }

    public function testExtractRetryForMissingSourceCountsAttempts(): void
    {
        $m = $this->ingest('a.jpg', '2024-05-01T08:00:00Z');
        $blob = (string) $this->db->value('SELECT original_blob_id FROM media WHERE id = ?', [$m]);
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob]);
        $key = (string) $this->db->value('SELECT storage_key FROM blobs WHERE id = ?', [$blob]);
        @unlink($this->c->get(\Polder\Storage\StorageBox::class)->pathFor($key));
        try {
            $this->c->get(MediaExtractHandler::class)->handle(['media_id' => $m]);
            self::fail('RetryLater erwartet');
        } catch (RetryLater $e) {
            self::assertTrue($e->countsAttempt);
        }
    }

    // ---- M6 / A1: Sandbox ------------------------------------------------------------------

    public function testSandboxBindsOnlyWorkdirAndInputReadOnly(): void
    {
        $parent = POLDER_TEST_TMP . '/sbx-parent';
        @mkdir($parent, 0777, true);
        file_put_contents("$parent/fremd.jpg", 'geheim');
        file_put_contents("$parent/eingabe.jpg", 'original');
        ToolWorkdir::with($parent, "$parent/eingabe.jpg", 'jpg', function (string $dir, string $src) use ($parent): void {
            self::assertSame("$dir/src.jpg", $src);
            $cmd = ExternalTool::sandboxed(['exiftool', $src], [$src]);
            $binds = [];
            $ro = [];
            foreach ($cmd as $i => $a) {
                if ($a === '--bind') {
                    $binds[] = $cmd[$i + 1];
                }
                if ($a === '--ro-bind' && str_starts_with($cmd[$i + 1], POLDER_TEST_TMP)) {
                    $ro[] = $cmd[$i + 1];
                }
            }
            self::assertSame([realpath($dir)], $binds, 'nur das Arbeitsverzeichnis, nicht das Spool-Verzeichnis');
            self::assertSame([realpath($src)], $ro);
            self::assertNotContains(realpath($parent), $binds);

            if (is_executable('/usr/bin/bwrap')) {
                ExternalTool::configure('bwrap');
                try {
                    $r = ExternalTool::run(['/usr/bin/sh', '-c', 'echo x > "$1"', 'sh', $src], 10, null, [$src]);
                    self::assertNotSame(0, $r['exit'], 'Eingabe ist schreibgeschützt');
                    self::assertSame('original', file_get_contents("$parent/eingabe.jpg"));
                    $r = ExternalTool::run(['/usr/bin/sh', '-c', 'test -e "$(dirname "$1")/../fremd.jpg"', 'sh', $src], 10, null, [$src]);
                    self::assertNotSame(0, $r['exit'], 'Nachbardateien im Spool sind unsichtbar');
                    $r = ExternalTool::run(['/usr/bin/sh', '-c', 'echo y > "$(dirname "$1")/out.txt"', 'sh', $src], 10, null, [$src]);
                    self::assertSame(0, $r['exit'], 'Arbeitsverzeichnis bleibt beschreibbar');
                } catch (SandboxUnavailableException) {
                    // keine User-Namespaces in dieser Umgebung
                }
                ExternalTool::configure('none');
            }
        });
        self::assertSame([], glob("$parent/tool-*") ?: []);
    }

    public function testSandboxStartFailureIsInfrastructureNotFileDefect(): void
    {
        $fake = POLDER_TEST_TMP . '/fake-bwrap';
        @mkdir($fake, 0777, true);
        file_put_contents("$fake/bwrap", "#!/bin/sh\necho 'bwrap: setting up uid map: Permission denied' >&2\nexit 1\n");
        chmod("$fake/bwrap", 0755);
        $oldPath = (string) getenv('PATH');
        putenv("PATH=$fake:$oldPath");
        try {
            ExternalTool::configure('bwrap');
            try {
                ExternalTool::run(['exiftool', '-ver'], 10);
                self::fail('SandboxUnavailableException erwartet');
            } catch (SandboxUnavailableException) {
            }
            $m = $this->ingest('b.jpg', '2024-05-01T08:00:00Z');
            try {
                $this->c->get(MediaExtractHandler::class)->handle(['media_id' => $m]);
                self::fail('RetryLater erwartet');
            } catch (RetryLater $e) {
                self::assertFalse($e->countsAttempt);
            }
            self::assertFalse((bool) $this->db->value('SELECT metadata_extracted FROM media WHERE id = ?', [$m]));
            self::assertSame(['Sandbox für Medienwerkzeuge startet nicht'], $this->notifier->titles());
            self::assertSame('sandbox-unavailable', $this->notifier->sent[0]['dedupe']);
            // Vorschau wird nicht aufgegeben
            try {
                $this->c->get(\Polder\Media\PreviewEnsureHandler::class)->handle(['media_id' => $m]);
                self::fail('RetryLater erwartet');
            } catch (RetryLater) {
            }
        } finally {
            putenv("PATH=$oldPath");
            ExternalTool::configure('none');
        }
    }

    // ---- N7: Zeitzonen ---------------------------------------------------------------------

    public function testExifWithoutOffsetUsesDefaultTimezone(): void
    {
        $r = ExifDateProbe::parse('[{"SourceFile":"x","DateTimeOriginal":"2023-07-01T14:00:00"}]', 'Europe/Berlin');
        self::assertSame(['taken_at' => '2023-07-01T12:00:00Z', 'offset_min' => null], $r);
        // QuickTime-Daten sind UTC
        $r = ExifDateProbe::parse('[{"SourceFile":"x","MediaCreateDate":"2023-07-01T14:00:00"}]', 'Europe/Berlin');
        self::assertSame('2023-07-01T14:00:00Z', $r['taken_at'] ?? null);
    }

    public function testExtractKeepsCorrectedJsonDateAndInterpretsLocalTime(): void
    {
        $h = $this->c->get(MediaExtractHandler::class);
        // In Google Fotos korrigiertes Datum (JSON) weicht stark von EXIF ab → JSON bleibt, nur Offset
        $m = $this->ingest('c.jpg', '1995-06-01T10:00:00Z', 'json');
        $h->apply((array) $this->db->one('SELECT * FROM media WHERE id = ?', [$m]), ['exif_local' => '2019-03-03 12:00:00', 'exif_offset_min' => 60]);
        $row = $this->db->one('SELECT taken_at, taken_at_offset_min, taken_at_source FROM media WHERE id = ?', [$m]);
        self::assertSame('1995-06-01 10:00:00+00', $row['taken_at']);
        self::assertSame(60, $row['taken_at_offset_min']);
        self::assertSame('json', $row['taken_at_source']);
        // kleine Abweichung → EXIF gewinnt
        $m2 = $this->ingest('d.jpg', '2019-03-03T11:00:30Z', 'json');
        $h->apply((array) $this->db->one('SELECT * FROM media WHERE id = ?', [$m2]), ['exif_local' => '2019-03-03 12:00:00', 'exif_offset_min' => 60]);
        self::assertSame('2019-03-03 11:00:00+00', $this->db->value('SELECT taken_at FROM media WHERE id = ?', [$m2]));
        // unsichere Quelle + EXIF-Ortszeit ohne Offset → in DEFAULT_TIMEZONE (Standard Europe/Berlin) gedeutet
        $m3 = $this->ingest('e.jpg', '2024-01-01T00:00:00Z', 'upload');
        $h->apply((array) $this->db->one('SELECT * FROM media WHERE id = ?', [$m3]), ['exif_local' => '2023-07-01 14:00:00', 'exif_offset_min' => null]);
        self::assertSame('2023-07-01 12:00:00+00', $this->db->value('SELECT taken_at FROM media WHERE id = ?', [$m3]));
    }

    // ---- M10: RAW-Paare nur bei zeitlicher Nähe -------------------------------------------

    public function testRawPairNeedsTemporalProximity(): void
    {
        $raw = $this->ingest('IMG_1234.CR2', '2015-05-01T10:00:00Z', 'exif', 1700);
        $jpgOld = $this->ingest('IMG_1234.JPG', '2015-05-01T10:00:00Z', 'exif', 1701);
        $jpgNew = $this->ingest('IMG_1234.jpeg', '2021-09-09T09:00:00Z', 'exif', 1702);
        $this->c->get(RawPairLinker::class)->link($raw);
        $links = $this->db->all("SELECT related_media_id FROM media_links WHERE media_id = ? AND kind = 'raw_pair'", [$raw]);
        self::assertSame([$jpgOld], array_column($links, 'related_media_id'));
        self::assertNotContains($jpgNew, array_column($links, 'related_media_id'));
    }

    // ---- N9: Wiederherstellung übernimmt Datumsquelle, Favorit, Papierkorb -------------------

    public function testRecoveryRestoresSourceFavoriteAndTrash(): void
    {
        exec('rm -rf ' . escapeshellarg(POLDER_TEST_TMP . '/box/polder/data') . '/*');
        $m = $this->ingest('f.jpg', '2020-02-02T02:02:02Z', 'json');
        $this->db->exec("UPDATE media SET is_favorite = true, trashed_at = '2026-10-01T00:00:00Z' WHERE id = ?", [$m]);
        $this->runJobs(['storage.store']);
        $this->db->pdo()->exec("DO \$\$ DECLARE r record; BEGIN
            FOR r IN SELECT tablename FROM pg_tables WHERE schemaname = 'public'
                AND tablename NOT IN ('schema_migrations', 'source_rules') LOOP
                EXECUTE 'TRUNCATE TABLE ' || quote_ident(r.tablename) || ' RESTART IDENTITY CASCADE';
            END LOOP; END \$\$;");
        $r = $this->c->get(RecoveryScanner::class)->scan(false);
        self::assertSame(1, $r['originals']);
        $row = $this->db->one('SELECT taken_at_source, is_favorite, trashed_at FROM media WHERE id = ?', [$m]);
        self::assertNotNull($row);
        self::assertSame('json', $row['taken_at_source']);
        self::assertTrue($row['is_favorite']);
        self::assertNotNull($row['trashed_at']);
    }
}
