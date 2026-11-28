<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Import\SpoolGuard;
use Polder\Jobs\RetryLater;
use Polder\Media\IngestService;
use Polder\Media\MediaPresenter;
use Polder\Media\MediaRepository;
use Polder\Storage\BlobVerifier;
use Polder\Storage\KeyRotator;
use Polder\Storage\Spool;
use Polder\Storage\SpoolRelease;
use Polder\Storage\StorageBox;
use Polder\Storage\StorageScrubHandler;
use Polder\Storage\StoreBlobHandler;
use Polder\Tests\Http\HttpTestCase;

/**
 * Review Runde 2 – Speichern, Prüfen, Prüf-Mount, Spool-Haltung, Reparatur defekter Blobs.
 */
final class Review2StorageTest extends HttpTestCase
{
    private int $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
    }

    /**
     * @param array<string, mixed> $source
     * @return array{media: string, blob: string}
     */
    private function ingest(int $bytes = 3000, array $source = []): array
    {
        [$path, $sha] = $this->spoolFile($bytes);
        $r = $this->c->get(IngestService::class)->ingest(
            $this->uid, $path, $sha, ['taken_at' => '2024-05-01T08:00:00Z'], $source + ['original_filename' => 'x.jpg'], null, 0,
        );
        return ['media' => $r['media_id'], 'blob' => (string) $this->db->value('SELECT original_blob_id FROM media WHERE id = ?', [$r['media_id']])];
    }

    private function boxWithVerify(string $verifyDir, bool $marker): StorageBox
    {
        @mkdir($verifyDir, 0777, true);
        if ($marker) {
            touch($verifyDir . '/.polder-mount-marker');
        }
        $box = new StorageBox(POLDER_TEST_TMP . '/box/polder', POLDER_TEST_TMP . '/box/polder/.polder-mount-marker', POLDER_TEST_TMP . '/storage.state', $verifyDir, 0);
        $this->c->set(StorageBox::class, $box);
        $this->c->set(BlobVerifier::class, $this->c->make(BlobVerifier::class));
        return $box;
    }

    // H2 / M1 / M9: Indizes für Fremdschlüssel und Trigger
    public function testForeignKeyIndexesExist(): void
    {
        $defs = array_column($this->db->all("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public'"), 'indexdef');
        $all = implode("\n", $defs);
        self::assertStringContainsString('ON public.media USING btree (original_blob_id)', $all);
        self::assertStringContainsString('ON public.import_entries USING btree (media_id)', $all);
        self::assertStringContainsString('ON public.media_sources USING btree (session_id)', $all);
    }

    // H3b: ohne Prüf-Mount wird nichts geschrieben; geschriebene, ungeprüfte Datei wird nicht neu geschrieben
    public function testStoreWithoutVerifyMountDoesNotRewrite(): void
    {
        $b = $this->ingest();
        $box = $this->boxWithVerify(POLDER_TEST_TMP . '/verify-missing', false);
        $key = (string) $this->db->value('SELECT storage_key FROM blobs WHERE id = ?', [$b['blob']]);
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $b['blob']]);
                self::fail('RetryLater erwartet');
            } catch (RetryLater $e) {
                self::assertStringContainsString('Prüf-Mount', $e->getMessage());
            }
        }
        self::assertFileDoesNotExist($box->pathFor($key), 'ohne Prüf-Mount darf nicht geschrieben werden');
        self::assertSame('spooled', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$b['blob']]));

        // Prüf-Mount da, Datei dort aber (noch) nicht sichtbar → geschrieben, „stored“, später nur noch prüfen
        $this->boxWithVerify(POLDER_TEST_TMP . '/verify-empty', true);
        try {
            $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $b['blob']]);
        } catch (RetryLater) {
        }
        self::assertSame('stored', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$b['blob']]));
        clearstatcache();
        $inode = fileinode($box->pathFor($key));
        try {
            $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $b['blob']]);
        } catch (RetryLater) {
        }
        clearstatcache();
        self::assertSame($inode, fileinode($box->pathFor($key)), 'Wiederholung darf die Datei nicht neu schreiben');
        // jetzt sieht der Prüf-Mount die Freigabe → verified ohne Neuschreiben
        $this->c->set(StorageBox::class, new StorageBox(POLDER_TEST_TMP . '/box/polder', POLDER_TEST_TMP . '/box/polder/.polder-mount-marker', POLDER_TEST_TMP . '/storage.state', null, 0));
        $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $b['blob']]);
        clearstatcache();
        self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$b['blob']]));
        self::assertSame($inode, fileinode($box->pathFor($key)));
    }

    // H3a: Scrub ohne Prüf-Mount markiert nichts und alarmiert nicht
    public function testScrubWithoutVerifyMountMarksNothing(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->ingest(1000 + $i)['blob'];
        }
        $this->runJobs(['storage.store']);
        $this->db->exec("UPDATE blobs SET last_scrubbed_at = now() - interval '30 days'");
        $this->boxWithVerify(POLDER_TEST_TMP . '/verify-gone', false);
        $scrub = $this->c->make(StorageScrubHandler::class);
        try {
            $scrub->handle([]);
            self::fail('RetryLater erwartet');
        } catch (RetryLater) {
        }
        // Speicherpool: ausgefallene Box wird übersprungen und gemeldet (kein Abbruch, nichts markiert)
        $r = $scrub->run(PHP_INT_MAX, 100, $ids);
        self::assertSame(0, $r['checked']);
        self::assertSame([1], $r['skipped_boxes']);
        self::assertSame(['verified' => 5], array_count_values(array_column($this->db->all('SELECT state FROM blobs'), 'state')));
        self::assertSame(0, (int) $this->db->value('SELECT max(scrub_soft_failures) FROM blobs'));
        self::assertSame([], $this->notifier->sent);
    }

    // M5: viele Befunde eines Laufs → eine Sammelmeldung statt einer je Blob
    public function testManyScrubFailuresGiveOneAggregatedAlert(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->ingest(1000 + $i);
        }
        $this->runJobs(['storage.store']);
        $box = $this->c->get(StorageBox::class);
        foreach ($this->db->all('SELECT storage_key FROM blobs') as $r) {
            $p = $box->pathFor((string) $r['storage_key']);
            $d = (string) file_get_contents($p);
            $d[strlen($d) - 3] = chr(ord($d[strlen($d) - 3]) ^ 0xFF);
            file_put_contents($p, $d);
        }
        $this->db->exec('UPDATE blobs SET last_scrubbed_at = NULL');
        $r = $this->c->make(StorageScrubHandler::class)->run(PHP_INT_MAX, 100);
        self::assertSame(5, $r['failed']);
        self::assertCount(1, $this->notifier->sent);
        self::assertSame('scrub-failed-batch', $this->notifier->sent[0]['dedupe']);
        self::assertStringContainsString('5 files', $this->notifier->sent[0]['body']);
    }

    // M8: Takeout-Original – Spool-Kopie bleibt bis Metadaten/Vorschauen erledigt sind
    public function testSpoolCopyHeldUntilMediaWorkDone(): void
    {
        $b = $this->ingest(3000, ['origin' => 'google_takeout', 'takeout_path' => 'Fotos/x.jpg']);
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $b['blob']]);
        $row = $this->db->one('SELECT state, spool_path FROM blobs WHERE id = ?', [$b['blob']]);
        self::assertSame('verified', $row['state']);
        self::assertNotNull($row['spool_path'], 'Spool-Kopie für extract/ensure gehalten');
        self::assertFileExists((string) $row['spool_path']);
        // Handy-Upload wird wie bisher sofort freigegeben
        $d = $this->ingest(3001);
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $d['blob']]);
        self::assertNull($this->db->value('SELECT spool_path FROM blobs WHERE id = ?', [$d['blob']]));

        $release = $this->c->get(SpoolRelease::class);
        self::assertFalse($release->releaseForMedia($b['media']), 'Metadaten fehlen noch');
        $this->db->exec('UPDATE media SET metadata_extracted = true WHERE id = ?', [$b['media']]);
        self::assertTrue($release->releaseForMedia($b['media'], true), 'nach preview.ensure frei');
        self::assertNull($this->db->value('SELECT spool_path FROM blobs WHERE id = ?', [$b['blob']]));
        self::assertFileDoesNotExist((string) $row['spool_path']);

        // spätestens nach MAX_HOLD
        $c = $this->ingest(3002, ['origin' => 'google_takeout', 'takeout_path' => 'Fotos/y.jpg']);
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $c['blob']]);
        self::assertNotNull($this->db->value('SELECT spool_path FROM blobs WHERE id = ?', [$c['blob']]));
        $this->db->exec("UPDATE blobs SET verified_at = now() - interval '3 hours' WHERE id = ?", [$c['blob']]);
        self::assertSame(1, $release->releaseExpired());
    }

    // N1: Drosselung zählt auch geschriebene, ungeprüfte und gehaltene Spool-Kopien
    public function testSpoolGuardCountsStoredAndHeld(): void
    {
        $b = $this->ingest(5000, ['origin' => 'google_takeout', 'takeout_path' => 'Fotos/x.jpg']);
        $guard = $this->c->get(SpoolGuard::class);
        self::assertSame(5000, $guard->pendingBytes());
        $this->db->exec("UPDATE blobs SET state = 'stored', box_id = 1 WHERE id = ?", [$b['blob']]);
        $storedPending = $guard->pendingBytes();
        self::assertSame(5000, $storedPending);
        $this->db->exec("UPDATE blobs SET state = 'verified' WHERE id = ?", [$b['blob']]);
        self::assertSame(5000, $guard->pendingBytes(), 'gehaltene Kopie belegt den Spool weiter');
        $this->db->exec('UPDATE blobs SET spool_path = NULL WHERE id = ?', [$b['blob']]);
        self::assertSame(0, $guard->pendingBytes());
    }

    // M8: temporäre Entschlüsselung nur mit Platz im Spool
    public function testPlainFileProviderNeedsSpoolRoom(): void
    {
        $b = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $b['blob']]);
        $this->c->set(Spool::class, new Spool(POLDER_TEST_TMP . '/spool', 100, 100));
        $media = $this->db->one('SELECT * FROM media WHERE id = ?', [$b['media']]);
        $this->expectException(RetryLater::class);
        $this->c->make(\Polder\Media\PlainFileProvider::class)->with((array) $media, fn (string $p): string => $p);
    }

    // M11: defekte gesicherte Kopie → erneuter Upload derselben Datei repariert
    public function testFailedBlobIsRepairedByReupload(): void
    {
        $token = $this->login($this->uid);
        $content = random_bytes(4000);
        $m = $this->uploadViaApi($token, $content, 'IMG_9.jpg');
        $this->runJobs(['storage.store']);
        $old = (string) $this->db->value('SELECT original_blob_id FROM media WHERE id = ?', [$m]);
        $this->db->exec("UPDATE blobs SET state = 'failed' WHERE id = ?", [$old]);

        $row = $this->c->get(MediaRepository::class)->get($this->uid, $m);
        self::assertSame('failed', $this->c->get(MediaPresenter::class)->presentOne($this->uid, $row)['backupState']);
        $check = $this->json($this->request('POST', '/media/check', ['sha256' => [hash('sha256', $content)]], [], $token));
        self::assertSame([], (array) $check['existing'], 'defekte Kopie gilt als nicht vorhanden');

        self::assertSame($m, $this->uploadViaApi($token, $content, 'IMG_9.jpg'));
        $new = (string) $this->db->value('SELECT original_blob_id FROM media WHERE id = ?', [$m]);
        self::assertNotSame($old, $new);
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$old]));
        $this->runJobs(['storage.store', 'storage.delete']);
        self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$new]));
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$old]));
    }

    // N8: Rotation lässt „stored“ aus; --audit gleicht DB und Dateikopf ab
    public function testKeyRotationSkipsStoredAndAuditFixesDb(): void
    {
        if (!is_file(POLDER_TEST_TMP . '/keys/kek-2')) {
            \Polder\Crypto\KeyRing::generate(POLDER_TEST_TMP . '/keys', 2);
        }
        $a = $this->ingest(2000);
        $b = $this->ingest(2001);
        $this->runJobs(['storage.store']);
        $this->db->exec("UPDATE blobs SET state = 'stored' WHERE id = ?", [$b['blob']]);
        $rot = $this->c->get(KeyRotator::class);
        $r = $rot->rotate(2);
        self::assertSame(1, $r['rotated']);
        self::assertSame(1, (int) $this->db->value('SELECT kek_version FROM blobs WHERE id = ?', [$b['blob']]));
        // DB behauptet fälschlich Version 2 → Abgleich korrigiert, nächste Rotation erfasst die Datei
        $this->db->exec("UPDATE blobs SET state = 'verified', kek_version = 2 WHERE id = ?", [$b['blob']]);
        $audit = $rot->audit();
        self::assertSame(2, $audit['checked']);
        self::assertSame(1, $audit['corrected']);
        self::assertSame(1, $rot->rotate(2)['rotated']);
        self::assertSame(2, (int) $this->db->value('SELECT kek_version FROM blobs WHERE id = ?', [$a['blob']]));
    }
}
