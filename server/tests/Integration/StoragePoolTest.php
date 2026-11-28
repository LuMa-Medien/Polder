<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Db\Migrator;
use Polder\Maintenance\MonitorCheckHandler;
use Polder\Storage\BoxPlacement;
use Polder\Storage\RecoveryScanner;
use Polder\Storage\StorageBox;
use Polder\Storage\StoragePool;
use Polder\Storage\StorageScrubHandler;
use Polder\Storage\StorageUnavailableException;
use Polder\Storage\StoreBlobHandler;
use Polder\Tests\Http\HttpTestCase;
use Psr\Log\LoggerInterface;

/**
 * Speicherpool mit mehreren Storage Boxen (docs/KONZEPT-DATEIEN-BACKUP.md, Abschnitt 2):
 * Platzierung, Speichern/Prüfen/Lesen/Löschen über die Box des Blobs, Ausfall einer Box,
 * Speicher voll, Migration, CLI und Admin-API.
 */
final class StoragePoolTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        putenv('POLDER_LANG=de'); // diese Tests prüfen die deutschen CLI-Ausgaben
    }

    private const GB = 1_000_000_000;

    protected function tearDown(): void
    {
        @unlink(POLDER_TEST_TMP . '/storage-2.state');
        putenv('POLDER_LANG');
        parent::tearDown();
    }

    /** Zweite Box in Test-Verzeichnissen anlegen und eintragen; liefert ihre Wurzel. */
    private function addBox2(?string $verifyDir = null): string
    {
        exec('rm -rf ' . escapeshellarg(POLDER_TEST_TMP . '/box2'));
        @unlink(POLDER_TEST_TMP . '/storage-2.state');
        $root = POLDER_TEST_TMP . '/box2/polder';
        mkdir($root . '/data', 0777, true);
        file_put_contents($root . '/.polder-mount-marker', "Marker\n");
        if ($verifyDir !== null) {
            @mkdir($verifyDir, 0777, true);
        }
        $id = $this->c->get(StoragePool::class)->register('box2', $root, $verifyDir, $root . '/.polder-mount-marker', POLDER_TEST_TMP . '/storage-2.state');
        self::assertSame(2, $id);
        return $root;
    }

    /** Gecachte Belegung setzen (frisch gemessen, damit nichts neu gemessen wird). */
    private function stats(int $boxId, int $capacity, int $used): void
    {
        $this->db->exec(
            'UPDATE storage_boxes SET capacity_bytes = ?, used_bytes = ?, stats_at = now() WHERE id = ?',
            [$capacity, $used, $boxId],
        );
    }

    private function boxDown(int $boxId): void
    {
        file_put_contents($boxId === 1 ? POLDER_TEST_TMP . '/storage.state' : POLDER_TEST_TMP . "/storage-$boxId.state", 'down ' . (time() - 600) . " 5\n");
    }

    private function boxUp(int $boxId): void
    {
        @unlink($boxId === 1 ? POLDER_TEST_TMP . '/storage.state' : POLDER_TEST_TMP . "/storage-$boxId.state");
    }

    /** Pool mit Produktions-Reserve (5 %, mindestens 50 GB). */
    private function productionPool(): StoragePool
    {
        return new StoragePool(
            $this->db,
            fn (): StorageBox => $this->c->get(StorageBox::class),
            $this->c->get(LoggerInterface::class),
            5,
            50 * self::GB,
            0,
        );
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function cli(array $argv): array
    {
        $mem = fopen('php://memory', 'w+');
        self::assertNotFalse($mem);
        $code = $this->c->get(Application::class)->run(array_merge(['polder'], $argv), new Output($mem, $mem));
        rewind($mem);
        return [$code, (string) stream_get_contents($mem)];
    }

    /** @return array<string, mixed> */
    private function blobOf(string $mediaId): array
    {
        $b = $this->db->one('SELECT b.* FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$mediaId]);
        self::assertNotNull($b);
        return $b;
    }

    public function testBoxPlacementIsRegisteredAndBoxOneComesFromConfig(): void
    {
        self::assertSame($this->c->get(StoragePool::class), $this->c->get(BoxPlacement::class));
        $pool = $this->c->get(StoragePool::class);
        self::assertSame([1], $pool->ids());
        self::assertSame(POLDER_TEST_TMP . '/box/polder', $pool->box(1)->root());
        self::assertSame(POLDER_TEST_TMP . '/box/polder/restic', $pool->resticDir(1));
        self::assertTrue($pool->isAvailable(1));
        self::assertFalse($pool->isAvailable(7), 'unbekannte Box ist nicht erreichbar');
        $this->boxDown(1);
        self::assertFalse($pool->isAvailable(1));
    }

    public function testPlacementUsesMostFreeSpaceWithReserveAndAcceptsNew(): void
    {
        $this->addBox2();
        $pool = $this->productionPool();
        // Reserve: 5 %, mindestens 50 GB
        self::assertSame(50 * self::GB, $pool->reserve(1000 * self::GB));
        self::assertSame(500 * self::GB, $pool->reserve(10_000 * self::GB));
        self::assertSame(50 * self::GB, $pool->reserve(100 * self::GB));

        // Box 1: 1 TB, 900 GB belegt → frei für Neues 50 GB; Box 2: 10 TB, 9,4 TB belegt → 100 GB
        $this->stats(1, 1000 * self::GB, 900 * self::GB);
        $this->stats(2, 10_000 * self::GB, 9_400 * self::GB);
        self::assertSame(2, $pool->placeNew());
        self::assertSame(2, $pool->placeNew(60 * self::GB));
        self::assertSame(['id' => 2, 'name' => 'box2'], array_intersect_key((array) $pool->placementCandidate(), ['id' => 1, 'name' => 1]));

        // Box 2 nimmt nichts Neues mehr an → Box 1, aber nur, solange es über der Reserve passt
        $pool->setAcceptsNew(2, false);
        self::assertSame(1, $pool->placeNew(10 * self::GB));
        try {
            $pool->placeNew(60 * self::GB);
            self::fail('kein Platz erwartet');
        } catch (StorageUnavailableException $e) {
            self::assertStringContainsString('Kein Platz', $e->getMessage());
        }
        self::assertTrue($pool->hasRoomForNew(10 * self::GB));
        self::assertFalse($pool->hasRoomForNew(60 * self::GB));

        // Box 1 in der Reserve → keine Box hat Platz
        $this->stats(1, 1000 * self::GB, 960 * self::GB);
        self::assertFalse($pool->hasRoomForNew());
        self::assertFalse($pool->canAcceptNew());
        try {
            $pool->placeNew();
            self::fail('kein Platz erwartet');
        } catch (StorageUnavailableException) {
        }

        // Nicht erreichbare Box bekommt nichts, auch wenn sie den meisten Platz hat
        $pool->setAcceptsNew(2, true);
        $this->stats(1, 1000 * self::GB, 100 * self::GB);
        $this->stats(2, 10_000 * self::GB, 100 * self::GB);
        $this->boxDown(2);
        self::assertSame(1, $pool->placeNew());
        $this->boxDown(1);
        try {
            $pool->placeNew();
            self::fail('keine Box erreichbar');
        } catch (StorageUnavailableException $e) {
            self::assertStringContainsString('erreichbar', $e->getMessage());
        }
        // Uploads in den Spool laufen trotzdem weiter (Platz laut Messwerten vorhanden)
        self::assertTrue($pool->hasRoomForNew());
        self::assertFalse($pool->canAcceptNew());
    }

    public function testStaleStatsAreMeasuredWithStatvfs(): void
    {
        $pool = $this->c->get(StoragePool::class);
        $this->db->exec("UPDATE storage_boxes SET capacity_bytes = 1, used_bytes = 1, stats_at = now() - interval '1 hour' WHERE id = 1");
        self::assertSame(1, $pool->placeNew());
        $row = $this->db->one('SELECT capacity_bytes, used_bytes, stats_at > now() - interval \'1 minute\' AS fresh FROM storage_boxes WHERE id = 1');
        self::assertNotNull($row);
        self::assertTrue($row['fresh']);
        self::assertSame((int) disk_total_space(POLDER_TEST_TMP . '/box/polder'), (int) $row['capacity_bytes']);
        self::assertGreaterThan(0, (int) $row['used_bytes']);
        // refreshStats misst nur Veraltetes
        self::assertSame(0, $pool->refreshStats(600));
        self::assertSame(1, $pool->refreshStats());
    }

    /** SFTP-Transport: Die Belegungsdatei des Watchdogs (rclone about) hat Vorrang vor statvfs auf dem Mount. */
    public function testUsageFileOfWatchdogIsPreferredOverStatvfs(): void
    {
        $pool = $this->c->get(StoragePool::class);
        $usage = POLDER_TEST_TMP . '/storage.usage';
        self::assertSame($usage, $pool->box(1)->usageFile());
        try {
            file_put_contents($usage, json_encode(['total' => 1000 * self::GB, 'used' => 400 * self::GB, 'free' => 550 * self::GB]));
            self::assertSame(1, $pool->refreshStats());
            $row = $this->db->one('SELECT capacity_bytes, used_bytes FROM storage_boxes WHERE id = 1');
            self::assertNotNull($row);
            self::assertSame(1000 * self::GB, (int) $row['capacity_bytes']);
            // belegt = Kapazität − frei (wie bei statvfs; Snapshots zählen mit)
            self::assertSame(450 * self::GB, (int) $row['used_bytes']);

            // Veraltete Datei (Watchdog misst nicht mehr): wieder statvfs
            touch($usage, time() - StoragePool::USAGE_MAX_AGE - 60);
            self::assertSame(1, $pool->refreshStats());
            $row = $this->db->one('SELECT capacity_bytes FROM storage_boxes WHERE id = 1');
            self::assertNotNull($row);
            self::assertSame((int) disk_total_space(POLDER_TEST_TMP . '/box/polder'), (int) $row['capacity_bytes']);

            // Unplausibler Inhalt (rclone meldet „unbekannt“ als 2^64 Byte) bzw. kein JSON: statvfs
            foreach (['{"total":18446744073709551615,"used":0,"free":18446744073709551615}', 'kaputt'] as $content) {
                $this->db->exec('UPDATE storage_boxes SET capacity_bytes = 1 WHERE id = 1');
                file_put_contents($usage, $content);
                $pool->refreshStats();
                $row = $this->db->one('SELECT capacity_bytes FROM storage_boxes WHERE id = 1');
                self::assertNotNull($row);
                self::assertSame((int) disk_total_space(POLDER_TEST_TMP . '/box/polder'), (int) $row['capacity_bytes'], $content);
            }

            // Weitere Boxen: Datei neben ihrer Zustandsdatei (storage-2.state → storage-2.usage)
            $this->addBox2();
            self::assertSame(POLDER_TEST_TMP . '/storage-2.usage', $pool->box(2)->usageFile());
        } finally {
            @unlink($usage);
        }
    }

    public function testImplausibleCapacityIsNotMeasured(): void
    {
        self::assertSame(['capacity' => 100, 'used' => 40], StoragePool::plausibleUsage(100.0, 60.0));
        self::assertSame(['capacity' => 100, 'used' => 0], StoragePool::plausibleUsage(100, 100));
        // statvfs gescheitert, leer, frei > gesamt, negative Werte
        self::assertNull(StoragePool::plausibleUsage(false, 60.0));
        self::assertNull(StoragePool::plausibleUsage(0.0, 0.0));
        self::assertNull(StoragePool::plausibleUsage(100.0, 160.0));
        self::assertNull(StoragePool::plausibleUsage(100.0, -1));
        // FUSE-Mount, dessen „about“ fehlschlug: Blöcke = 2^64 / 4096 → 16 EiB
        self::assertNull(StoragePool::plausibleUsage(18446744073709551615.0, 18446744073709551615.0));
        // 100 TB sind plausibel
        self::assertNotNull(StoragePool::plausibleUsage(100e12, 30e12));
    }

    public function testStoreVerifyReadAndDeleteWithTwoBoxes(): void
    {
        $root2 = $this->addBox2();
        $uid = $this->createUser();
        $token = $this->login($uid);
        // Box 1 fast voll, Box 2 leer → neue Dateien auf Box 2
        $this->stats(1, 1000 * self::GB, 999 * self::GB);
        $this->stats(2, 1000 * self::GB, 0);
        $ca = random_bytes(4000);
        $a = $this->uploadViaApi($token, $ca, 'a.jpg');
        $blobA = $this->blobOf($a);
        self::assertNull($blobA['box_id'], 'im Spool noch ohne Box');
        $this->runJobs(['storage.store']);
        $blobA = $this->blobOf($a);
        self::assertSame('verified', $blobA['state']);
        self::assertSame(2, $blobA['box_id']);
        self::assertFileExists($root2 . '/' . $blobA['storage_key']);
        self::assertFileDoesNotExist($this->c->get(StorageBox::class)->pathFor($blobA['storage_key']));

        // Box 2 gesperrt → nächste Datei auf Box 1
        $this->c->get(StoragePool::class)->setAcceptsNew(2, false);
        $cb = random_bytes(5000);
        $b = $this->uploadViaApi($token, $cb, 'b.jpg');
        $this->runJobs(['storage.store']);
        $blobB = $this->blobOf($b);
        self::assertSame(1, $blobB['box_id']);
        self::assertSame('verified', $blobB['state']);

        // Lesen und Prüfen über die jeweilige Box
        self::assertSame($ca, (string) $this->request('GET', "/media/$a/original", null, [], $token)->getBody());
        self::assertSame($cb, (string) $this->request('GET', "/media/$b/original", null, [], $token)->getBody());
        $r = $this->c->get(StorageScrubHandler::class)->run(PHP_INT_MAX, 100, null, true);
        self::assertSame(['checked' => 2, 'failed' => 0, 'skipped_boxes' => []], array_intersect_key($r, ['checked' => 1, 'failed' => 1, 'skipped_boxes' => 1]));
        [$code, $out] = $this->cli(['storage:verify', '--all', '--box=box2']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Geprüft: 1 Datei(en)', $out);

        // Wiederherstellung liest alle Boxen
        $dry = $this->c->get(RecoveryScanner::class)->scan(true);
        self::assertSame(['box1', 'box2'], $dry['boxes']);
        self::assertSame(2, $dry['files']);
        self::assertSame(2, $dry['originals_existing']);
        self::assertSame(1, $this->c->get(RecoveryScanner::class)->scan(true, null, 2)['files']);

        // Löschen: Datei verschwindet von ihrer Box
        self::assertSame(200, $this->request('DELETE', "/media/$a", null, [], $token)->getStatusCode());
        self::assertSame(204, $this->request('DELETE', "/trash/$a", null, [], $token)->getStatusCode());
        $this->runJobs(['storage.delete']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobA['id']]));
        self::assertFileDoesNotExist($root2 . '/' . $blobA['storage_key']);
        self::assertFileExists($this->c->get(StorageBox::class)->pathFor($blobB['storage_key']));
    }

    public function testOutageOfOneBoxOnlyAffectsItsBlobs(): void
    {
        $root2 = $this->addBox2();
        $uid = $this->createUser();
        $token = $this->login($uid);
        $this->stats(1, 1000 * self::GB, 999 * self::GB);
        $this->stats(2, 1000 * self::GB, 0);
        $ca = random_bytes(4000);
        $a = $this->uploadViaApi($token, $ca, 'a.jpg');
        $this->runJobs(['storage.store']);
        $this->c->get(StoragePool::class)->setAcceptsNew(2, false);
        $cb = random_bytes(4100);
        $b = $this->uploadViaApi($token, $cb, 'b.jpg');
        $this->runJobs(['storage.store']);
        self::assertSame(2, $this->blobOf($a)['box_id']);
        self::assertSame(1, $this->blobOf($b)['box_id']);
        $this->c->get(StoragePool::class)->setAcceptsNew(2, true);
        self::assertSame(200, $this->request('GET', '/health')->getStatusCode());

        // Box 2 fällt aus
        $this->boxDown(2);
        $this->assertError($this->request('GET', "/media/$a/original", null, [], $token), 503, 'storage_unavailable');
        self::assertSame($cb, (string) $this->request('GET', "/media/$b/original", null, [], $token)->getBody());
        // Box mit Daten weg → Health degradiert (Details nur im Log)
        $res = $this->request('GET', '/health');
        self::assertSame(503, $res->getStatusCode());
        self::assertSame(['status' => 'degraded'], $this->json($res));

        // Neue Datei: Box 2 hätte mehr Platz, ist aber weg → Box 1
        $cc = random_bytes(4200);
        $c = $this->uploadViaApi($token, $cc, 'c.jpg');
        $this->runJobs(['storage.store']);
        self::assertSame(1, $this->blobOf($c)['box_id']);
        self::assertSame('verified', $this->blobOf($c)['state']);

        // Scrubbing prüft Box 1 und plant für Box 2 einen Nachholauf ein
        $this->db->exec('UPDATE blobs SET last_scrubbed_at = NULL');
        $this->c->get(StorageScrubHandler::class)->handle([]);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM blobs WHERE box_id = 1 AND last_scrubbed_at IS NOT NULL'));
        self::assertSame('verified', $this->blobOf($a)['state'], 'Blob der ausgefallenen Box bleibt unverändert');
        self::assertNull($this->blobOf($a)['last_scrubbed_at']);
        $retry = $this->db->one("SELECT payload FROM jobs WHERE type = 'storage.scrub' AND state = 'queued'");
        self::assertNotNull($retry);
        self::assertSame([2], json_decode((string) $retry['payload'], true)['box_ids']);

        // Speichern eines Blobs, dessen Box schon feststeht, wartet nur auf diese Box
        $cd = random_bytes(4300);
        $d = $this->uploadViaApi($token, $cd, 'd.jpg');
        $this->db->exec('UPDATE blobs SET box_id = 2 WHERE id = ?', [$this->blobOf($d)['id']]);
        try {
            $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $this->blobOf($d)['id']]);
            self::fail('RetryLater erwartet');
        } catch (\Polder\Jobs\RetryLater $e) {
            self::assertStringContainsString('Storage Box 2', $e->getMessage());
        }
        self::assertSame('spooled', $this->blobOf($d)['state']);

        // Löschen auf Box 1 läuft weiter, Löschen auf Box 2 wartet
        $blobA = (string) $this->blobOf($a)['id'];
        $blobB = (string) $this->blobOf($b)['id'];
        foreach ([$a, $b] as $m) {
            $this->request('DELETE', "/media/$m", null, [], $token);
            self::assertSame(204, $this->request('DELETE', "/trash/$m", null, [], $token)->getStatusCode());
        }
        $this->runJobs(['storage.delete']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobB]));
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobA]));
        $keyA = (string) $this->db->value('SELECT storage_key FROM blobs WHERE id = ?', [$blobA]);
        self::assertFileExists($root2 . '/' . $keyA);

        // Box 2 wieder da: Speichern, Löschen und Scrubbing holen nach
        $this->boxUp(2);
        $this->runJobs(['storage.store', 'storage.delete']);
        self::assertSame('verified', $this->blobOf($d)['state']);
        self::assertFileExists($root2 . '/' . $this->blobOf($d)['storage_key']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobA]));
        self::assertFileDoesNotExist($root2 . '/' . $keyA);
        self::assertSame(200, $this->request('GET', '/health')->getStatusCode());
    }

    public function testStoreReusesChosenBoxAfterInterruption(): void
    {
        $root2 = $this->addBox2();
        $uid = $this->createUser();
        $token = $this->login($uid);
        // Box 1 hätte jetzt mehr Platz, die Box wurde aber schon vor einem Absturz gewählt (Box 2)
        $this->stats(1, 1000 * self::GB, 0);
        $this->stats(2, 1000 * self::GB, 999 * self::GB);
        $content = random_bytes(3000);
        $m = $this->uploadViaApi($token, $content, 'x.jpg');
        $blob = $this->blobOf($m);
        $this->db->exec('UPDATE blobs SET box_id = 2 WHERE id = ?', [$blob['id']]);
        $this->runJobs(['storage.store']);
        $blob = $this->blobOf($m);
        self::assertSame(2, $blob['box_id']);
        self::assertSame('verified', $blob['state']);
        self::assertFileExists($root2 . '/' . $blob['storage_key']);

        // Ohne vorherige Wahl entscheidet der Pool (jetzt Box 1)
        $m2 = $this->uploadViaApi($token, random_bytes(3001), 'y.jpg');
        $this->runJobs(['storage.store']);
        self::assertSame(1, $this->blobOf($m2)['box_id']);
    }

    public function testFullPoolRejectsUploadsAndAlerts(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        // 85 %-Warnung: Box mit dem meisten Platz zu 90 % belegt
        $this->stats(1, 1000 * self::GB, 900 * self::GB);
        $this->c->get(MonitorCheckHandler::class)->handle([]);
        $byTitle = array_column($this->notifier->sent, null, 'title');
        self::assertArrayHasKey('Storage box almost full', $byTitle);
        self::assertSame('warning', $byTitle['Storage box almost full']['level']);
        self::assertStringContainsString('box1', $byTitle['Storage box almost full']['body']);
        self::assertArrayNotHasKey(\Polder\I18n\Translator::render(StoragePool::FULL_TITLE, 'en'), $byTitle);

        // Voll: Upload → 507, kritische Meldung (entprellt über denselben Schlüssel wie monitor.check)
        $this->notifier->sent = [];
        $this->stats(1, 1000 * self::GB, 1000 * self::GB);
        $content = random_bytes(1000);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'source' => ['originalFilename' => 'x.jpg'],
        ], [], $token);
        $this->assertError($res, 507, 'insufficient_storage');
        self::assertSame('3600', $res->getHeaderLine('Retry-After'));
        self::assertSame([['level' => 'critical', 'title' => \Polder\I18n\Translator::render(StoragePool::FULL_TITLE, 'en')]], array_map(
            fn (array $s): array => ['level' => $s['level'], 'title' => $s['title']],
            $this->notifier->sent,
        ));
        self::assertSame(StoragePool::FULL_DEDUPE, $this->notifier->sent[0]['dedupe']);
        $this->notifier->sent = [];
        $this->c->get(MonitorCheckHandler::class)->handle([]);
        self::assertContains(\Polder\I18n\Translator::render(StoragePool::FULL_TITLE, 'en'), $this->notifier->titles());
        self::assertNotContains('Storage box almost full', $this->notifier->titles());
        // Health: keine Box kann Neues annehmen
        self::assertSame(503, $this->request('GET', '/health')->getStatusCode());

        // Weitere Box angebunden → Uploads wieder möglich
        $this->addBox2();
        $this->stats(2, 1000 * self::GB, 0);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'source' => ['originalFilename' => 'x.jpg'],
        ], [], $token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(200, $this->request('GET', '/health')->getStatusCode());
    }

    public function testMonitorReportsOutageOfFurtherBoxSeparately(): void
    {
        $this->addBox2();
        $this->boxDown(2);
        $this->c->get(MonitorCheckHandler::class)->handle([]);
        $byTitle = array_column($this->notifier->sent, null, 'title');
        self::assertArrayHasKey('Storage box box2 unreachable', $byTitle);
        self::assertSame('storage-down-2', $byTitle['Storage box box2 unreachable']['dedupe']);
        self::assertArrayNotHasKey('Storage box unreachable', $byTitle, 'Box 1 ist erreichbar');
        $this->boxUp(2);
        $this->notifier->sent = [];
        $this->c->get(MonitorCheckHandler::class)->handle([]);
        self::assertNotContains('Storage box box2 unreachable', $this->notifier->titles());
        self::assertNull($this->db->value("SELECT 1 FROM system_state WHERE key = 'monitor:storage_down_since:2'"));
    }

    public function testCliRegisterListSetInitAndStatus(): void
    {
        $root = POLDER_TEST_TMP . '/box2/polder';
        exec('rm -rf ' . escapeshellarg(POLDER_TEST_TMP . '/box2'));
        mkdir($root, 0777, true);
        mkdir(POLDER_TEST_TMP . '/box2/verify', 0777, true);

        // ungültige Angaben
        self::assertSame(2, $this->cli(['storage:register', '--name=box2'])[0]);
        self::assertSame(2, $this->cli(['storage:register', '--name=Box 2', "--data-dir=$root"])[0]);
        self::assertSame(2, $this->cli(['storage:register', '--name=box1', "--data-dir=$root"])[0], 'Box 1 kommt aus der Konfiguration');
        self::assertSame(2, $this->cli(['storage:register', '--name=box2', '--data-dir=relativ/pfad'])[0]);

        [$code, $out] = $this->cli([
            'storage:register', '--name=box2', "--data-dir=$root", '--verify-dir=' . POLDER_TEST_TMP . '/box2/verify',
            '--state-file=' . POLDER_TEST_TMP . '/storage-2.state',
        ]);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Storage Box box2 (Nr. 2) eingetragen', $out);
        self::assertStringContainsString('nicht erreichbar', $out, 'Marker fehlt noch');
        $row = $this->db->one('SELECT * FROM storage_boxes WHERE id = 2');
        self::assertNotNull($row);
        self::assertSame($root, $row['data_dir']);
        self::assertSame("$root/.polder-mount-marker", $row['marker']);
        self::assertSame(StoragePool::STATE_DIR . '/verify-2.state', $row['verify_state_file']);
        self::assertTrue($row['accepts_new']);

        // storage:init legt Struktur an (data/, restic/, Marker) – ohne --box nur erreichbare weitere Boxen
        [$code, $out] = $this->cli(['storage:init']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('übersprungen', $out);
        self::assertFileDoesNotExist("$root/.polder-mount-marker");
        self::assertDirectoryExists(POLDER_TEST_TMP . '/box/polder/restic');
        [$code, $out] = $this->cli(['storage:init', '--box=box2']);
        self::assertSame(0, $code, $out);
        self::assertFileExists("$root/.polder-mount-marker");
        self::assertDirectoryExists("$root/data");
        self::assertDirectoryExists("$root/restic");
        self::assertSame(2, $this->cli(['storage:init', '--box=box9'])[0]);

        // Konfigurationsdatei von polder-storage-add (z. B. nach DB-Wiederherstellung) – erneutes Eintragen aktualisiert
        $conf = POLDER_TEST_TMP . '/box2.conf';
        file_put_contents($conf, "# Polder – Storage Box 2\nNR=2\nNAME=box2\nMOUNT=$root\nVERIFY_MOUNT=$root\n"
            . "MARKER=\"$root/.polder-mount-marker\"\nSTATE_FILE=" . POLDER_TEST_TMP . "/storage-2.state\nHOST=u1.your-storagebox.de\n");
        [$code, $out] = $this->cli(['storage:register', "--conf=$conf"]);
        self::assertSame(0, $code, $out);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM storage_boxes WHERE id = 2'));
        self::assertSame($root, $this->db->value('SELECT verify_dir FROM storage_boxes WHERE id = 2'));
        self::assertNull($this->db->value('SELECT verify_state_file FROM storage_boxes WHERE id = 2'));
        self::assertSame(2, $this->cli(['storage:register', '--name=box3', "--data-dir=$root"])[0], 'Pfad gehört schon zu Box 2');

        [$code, $out] = $this->cli(['storage:list']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('box1', $out);
        self::assertStringContainsString('box2', $out);
        self::assertStringContainsString($root, $out);
        self::assertMatchesRegularExpression('/\d+\.\d (GB|TB)/', $out);
        self::assertNotNull($this->db->value('SELECT stats_at FROM storage_boxes WHERE id = 2'), 'Belegung gemessen');

        [$code, $out] = $this->cli(['storage:set', 'box2', '--accepts-new=0']);
        self::assertSame(0, $code, $out);
        self::assertSame(0, $this->db->value('SELECT accepts_new::int FROM storage_boxes WHERE id = 2'));
        [$code] = $this->cli(['storage:set', '2', '--accepts-new=1']);
        self::assertSame(0, $code);
        self::assertSame(1, $this->db->value('SELECT accepts_new::int FROM storage_boxes WHERE id = 2'));
        self::assertSame(2, $this->cli(['storage:set', 'box2', '--accepts-new=ja'])[0]);
        self::assertSame(2, $this->cli(['storage:set', 'box9', '--accepts-new=0'])[0]);

        [$code, $out] = $this->cli(['storage:status', '--box=box2']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Storage Box box2: erreichbar', $out);
        self::assertStringNotContainsString('Storage Box box1', $out);
        $this->boxDown(2);
        [$code, $out] = $this->cli(['storage:list']);
        self::assertSame(1, $code, 'eine Box nicht erreichbar');
        [$code, $out] = $this->cli(['storage:status']);
        self::assertStringContainsString('Storage Box box2: NICHT ERREICHBAR', $out);
        self::assertSame(0, $code, 'leere Box ohne Daten macht den Status nicht schlecht');
    }

    public function testAdminStorageEndpoint(): void
    {
        $this->addBox2();
        $this->stats(2, 1000 * self::GB, 10 * self::GB);
        $user = $this->login($this->createUser('active', 'nutzer@example.org'));
        $this->assertError($this->request('GET', '/admin/storage', null, [], $user), 404, 'not_found');
        $this->assertError($this->request('GET', '/admin/storage'), 401, 'unauthorized');

        $admin = $this->login($this->createUser('active', 'admin@example.org', true));
        $this->uploadViaApi($admin, random_bytes(2000), 'a.jpg');
        $this->db->exec('UPDATE storage_boxes SET accepts_new = false WHERE id = 1');
        $this->runJobs(['storage.store']);
        $this->boxDown(1);
        $res = $this->request('GET', '/admin/storage', null, [], $admin);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $boxes = $this->json($res)['boxes'];
        self::assertCount(2, $boxes);
        self::assertSame(['id', 'name', 'capacityBytes', 'usedBytes', 'acceptsNew', 'online', 'blobCount', 'repoCount'], array_keys($boxes[0]));
        self::assertSame([1, 'box1', false, false, 0, 0], [$boxes[0]['id'], $boxes[0]['name'], $boxes[0]['acceptsNew'], $boxes[0]['online'], $boxes[0]['blobCount'], $boxes[0]['repoCount']]);
        self::assertSame([2, 'box2', 1000 * self::GB, 10 * self::GB, true, true, 1], [
            $boxes[1]['id'], $boxes[1]['name'], $boxes[1]['capacityBytes'], $boxes[1]['usedBytes'], $boxes[1]['acceptsNew'], $boxes[1]['online'], $boxes[1]['blobCount'],
        ]);
    }

    public function testMigrationAssignsExistingBlobsToBoxOne(): void
    {
        $dir = dirname(__DIR__, 2) . '/migrations';
        $old = POLDER_TEST_TMP . '/migrations-old';
        exec('rm -rf ' . escapeshellarg($old));
        mkdir($old, 0777, true);
        foreach (glob($dir . '/*.sql') ?: [] as $f) {
            if (strcmp(basename($f), '0007') < 0) {
                copy($f, $old . '/' . basename($f));
            }
        }
        // Datenbank im Stand vor dem Speicherpool
        $this->db->pdo()->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public;');
        (new Migrator($this->db, $old))->migrate();
        $uid = $this->createUser();
        $states = ['spooled', 'stored', 'verified', 'failed', 'deleting', 'deleted'];
        foreach ($states as $i => $state) {
            $id = sprintf('bbbbbbbb-0000-4000-8000-%012d', $i);
            $this->db->exec(
                'INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state) VALUES (?, ?, ?, \'original\', 10, ?)',
                [$id, $uid, StorageBox::keyFor($id), $state],
            );
        }

        $applied = (new Migrator($this->db, $dir))->migrate();
        self::assertContains('0007_storage_pool.sql', $applied);
        self::assertSame(
            [['id' => 1, 'name' => 'box1', 'data_dir' => null, 'accepts_new' => true]],
            $this->db->all('SELECT id, name, data_dir, accepts_new FROM storage_boxes'),
        );
        $byState = [];
        foreach ($this->db->all('SELECT state, box_id FROM blobs') as $r) {
            $byState[$r['state']] = $r['box_id'];
        }
        self::assertSame(['spooled' => null, 'stored' => 1, 'verified' => 1, 'failed' => 1, 'deleting' => 1, 'deleted' => 1], array_merge(array_flip($states), $byState));

        // Ein Worker mit altem Code (läuft während db:migrate weiter) speichert einen Spool-Blob: sein Update
        // (ohne box_id) muss scheitern, sonst wäre der Blob „verified“ ohne Box – nicht lesbar, Scrub meldet Defekt.
        $spooled = 'bbbbbbbb-0000-4000-8000-000000000000';
        foreach (["state = 'stored', stored_at = now(), size_enc = 10, kek_version = 1", "state = 'verified', verified_at = now()"] as $set) {
            try {
                $this->db->exec("UPDATE blobs SET $set WHERE id = ? AND state IN ('spooled', 'stored', 'failed')", [$spooled]);
                self::fail('Blob ohne Box darf nicht gespeichert/geprüft sein');
            } catch (\PDOException $e) {
                self::assertSame('23514', $e->getCode());
            }
        }
        self::assertSame('spooled', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$spooled]));
        // „failed“ ohne Box (Spool-Datei weg, nichts auf der Box) bleibt möglich
        $this->db->exec("UPDATE blobs SET state = 'failed' WHERE id = ?", [$spooled]);
        $this->db->exec("UPDATE blobs SET state = 'spooled' WHERE id = ?", [$spooled]);

        // storage_key nur je Box eindeutig; Spool-Blobs (ohne Box) kollidieren nicht
        $key = StorageBox::keyFor('bbbbbbbb-0000-4000-8000-000000000002');
        $this->db->exec("INSERT INTO storage_boxes (id, name, data_dir, marker, state_file) VALUES (2, 'box2', '/x', '/x/m', '/run/x')");
        $this->db->exec("INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, state) VALUES ('bbbbbbbb-0000-4000-8000-0000000000a1', ?, 2, ?, 'original', 1, 'verified')", [$uid, $key]);
        $this->db->exec("INSERT INTO blobs (id, user_id, storage_key, kind, size_plain) VALUES ('bbbbbbbb-0000-4000-8000-0000000000a2', ?, ?, 'original', 1)", [$uid, $key]);
        try {
            $this->db->exec("INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, state) VALUES ('bbbbbbbb-0000-4000-8000-0000000000a3', ?, 1, ?, 'original', 1, 'verified')", [$uid, $key]);
            self::fail('doppelter Schlüssel auf derselben Box');
        } catch (\PDOException $e) {
            self::assertSame('23505', $e->getCode());
        }
        // Box 1 braucht keine Pfade, weitere Boxen schon
        try {
            $this->db->exec("INSERT INTO storage_boxes (id, name) VALUES (3, 'box3')");
            self::fail('Pfade für weitere Boxen erwartet');
        } catch (\PDOException $e) {
            self::assertSame('23514', $e->getCode());
        }
    }
}
