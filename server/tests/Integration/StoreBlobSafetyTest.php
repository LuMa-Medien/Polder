<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Crypto\KeyRing;
use Polder\Jobs\RetryLater;
use Polder\Maintenance\MaintenanceCleanupHandler;
use Polder\Media\IngestService;
use Polder\Storage\BlobVerifier;
use Polder\Storage\StorageBox;
use Polder\Storage\StorageDeleteHandler;
use Polder\Storage\StorageScrubHandler;
use Polder\Storage\StoreBlobHandler;
use Polder\Tests\Http\HttpTestCase;
use Polder\Tests\Support\HookedFileStream;

/**
 * Review-Befunde 1 (einzige Kopie nie löschen), 3 (Prüf-Mount) und 6 (Löschen während des Speicherns).
 */
final class StoreBlobSafetyTest extends HttpTestCase
{
    private int $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
    }

    protected function tearDown(): void
    {
        HookedFileStream::unregister();
        parent::tearDown();
    }

    /** @return array<string, mixed> Blob-Zeile */
    private function ingest(int $bytes = 3000): array
    {
        [$path, $sha] = $this->spoolFile($bytes);
        $r = $this->c->get(IngestService::class)->ingest($this->uid, $path, $sha, ['taken_at' => '2024-05-01T08:00:00Z'], ['original_filename' => 'IMG_geheim.jpg']);
        $blob = $this->db->one('SELECT b.* FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$r['media_id']]);
        self::assertNotNull($blob);
        return $blob;
    }

    /** @return array<string, mixed> */
    private function blob(string $id): array
    {
        return $this->db->one('SELECT * FROM blobs WHERE id = ?', [$id]) ?? [];
    }

    private function boxWithVerifyDir(string $verifyDir): StorageBox
    {
        // eingehängter Prüf-Mount = Markerdatei sichtbar (Symlink auf die Box hat sie ohnehin)
        @mkdir($verifyDir, 0777, true);
        if (!is_link($verifyDir)) {
            @touch($verifyDir . '/.polder-mount-marker');
        }
        return new StorageBox(POLDER_TEST_TMP . '/box/polder', POLDER_TEST_TMP . '/box/polder/.polder-mount-marker', POLDER_TEST_TMP . '/storage.state', $verifyDir, 0);
    }

    // ---- Befund 1 -------------------------------------------------------------------------

    public function testFailedCheckWithoutSpoolNeverDeletesTheOnlyCopy(): void
    {
        $blob = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        $path = $this->c->get(StorageBox::class)->pathFor($blob['storage_key']);
        self::assertFileExists($path);

        // z. B. DB aus einem Backup zurückgespielt: Zustand „stored“, Spool weg, Größe in der DB passt nicht
        $this->db->exec("UPDATE blobs SET state = 'stored', spool_path = NULL, size_plain = size_plain + 1 WHERE id = ?", [$blob['id']]);
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);

        self::assertFileExists($path, 'einzige Kopie darf nicht gelöscht werden');
        $row = $this->blob($blob['id']);
        self::assertSame('failed', $row['state']);
        self::assertNotEmpty($row['last_error']);
        self::assertCount(1, $this->notifier->sent);
        self::assertSame('critical', $this->notifier->sent[0]['level']);
        self::assertSame('store-failed:' . $blob['id'], $this->notifier->sent[0]['dedupe']);
        self::assertStringContainsString('snapshot', $this->notifier->sent[0]['body']);
        self::assertStringContainsString('NOT deleted', $this->notifier->sent[0]['body']);
        self::assertStringNotContainsString('IMG_geheim', $this->notifier->sent[0]['body']);
    }

    public function testUnreadableKekIsRetryLaterAndKeepsEverything(): void
    {
        $blob = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        $path = $this->c->get(StorageBox::class)->pathFor($blob['storage_key']);
        $this->db->exec("UPDATE blobs SET state = 'stored', spool_path = NULL WHERE id = ?", [$blob['id']]);

        // Hauptschlüssel vorübergehend nicht lesbar (leeres Schlüsselverzeichnis)
        @mkdir(POLDER_TEST_TMP . '/nokeys');
        $this->c->set(KeyRing::class, new KeyRing(POLDER_TEST_TMP . '/nokeys', 1));
        try {
            $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
            self::fail('RetryLater erwartet');
        } catch (RetryLater) {
        }
        self::assertFileExists($path);
        self::assertSame('stored', $this->blob($blob['id'])['state']);
        self::assertContains('Master key not readable', $this->notifier->titles());
    }

    public function testFreshlyWrittenBadCopyIsReplacedWhileSpoolStays(): void
    {
        $blob = $this->ingest();
        // Prüfung schlägt fehl (Größe in der DB weicht ab), Spool-Kopie existiert → nur eigene neue Kopie weg
        $this->db->exec('UPDATE blobs SET size_plain = size_plain + 1 WHERE id = ?', [$blob['id']]);
        try {
            $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
            self::fail('Ausnahme erwartet');
        } catch (\Polder\Storage\StorageException) {
        }
        $row = $this->blob($blob['id']);
        self::assertSame('spooled', $row['state']);
        self::assertFileExists((string) $row['spool_path']);
        self::assertFileDoesNotExist($this->c->get(StorageBox::class)->pathFor($blob['storage_key']));
    }

    public function testMissingSpoolAndNoBoxFileMarksFailedWithAlarm(): void
    {
        $blob = $this->ingest();
        unlink((string) $blob['spool_path']);
        $this->c->set(StorageBox::class, $this->boxWithVerifyDir(POLDER_TEST_TMP . '/box/polder'));
        $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        self::assertSame('failed', $this->blob($blob['id'])['state']);
        self::assertSame(['Storage check failed'], $this->notifier->titles());
    }

    public function testPartFileNamesAreRandomSoParallelWritersDoNotCollide(): void
    {
        $box = $this->c->get(StorageBox::class);
        $key = StorageBox::keyFor('0b0b0b0b-0000-4000-8000-000000000001');
        $seen = [];
        $box->writeAtomically($key, function ($fh) use ($box, $key, &$seen): void {
            fwrite($fh, 'A');
            $seen = $box->partFilesFor($key);
            // zweiter Schreiber für dasselbe Ziel, während der erste noch schreibt
            $box->writeAtomically($key, function ($fh2): void {
                fwrite($fh2, 'B');
            });
            fwrite($fh, 'A');
        });
        self::assertCount(1, $seen);
        self::assertMatchesRegularExpression('#/[0-9a-f]{32}\.[0-9a-f]{12}\.part$#', $seen[0]);
        self::assertSame('AA', file_get_contents($box->pathFor($key)));
        self::assertSame([], $box->partFilesFor($key));
    }

    public function testCleanupRemovesOldPartFilesOnTheBox(): void
    {
        $dir = POLDER_TEST_TMP . '/box/polder/data/ab';
        @mkdir($dir, 0777, true);
        $old = $dir . '/ab' . str_repeat('0', 30) . '.0123456789ab.part';
        $oldLegacy = $dir . '/ab' . str_repeat('1', 30) . '.part';
        $fresh = $dir . '/ab' . str_repeat('2', 30) . '.0123456789ab.part';
        $other = $dir . '/notiz.txt';
        $blobFile = $dir . '/ab' . str_repeat('3', 30);
        foreach ([$old, $oldLegacy, $fresh, $other, $blobFile] as $f) {
            file_put_contents($f, 'x');
        }
        foreach ([$old, $oldLegacy, $other, $blobFile] as $f) {
            touch($f, time() - 2 * 86400);
        }
        $this->c->get(MaintenanceCleanupHandler::class)->handle([]);
        self::assertFileDoesNotExist($old);
        self::assertFileDoesNotExist($oldLegacy);
        self::assertFileExists($fresh);
        self::assertFileExists($other);
        self::assertFileExists($blobFile);
    }

    // ---- Befund 3 -------------------------------------------------------------------------

    public function testVerificationReadsThroughVerifyMount(): void
    {
        $blob = $this->ingest();
        $verifyDir = POLDER_TEST_TMP . '/verify-mount';
        @mkdir($verifyDir);
        // Prüf-Mount zeigt die neue Datei (noch) nicht → später erneut, Spool bleibt
        $this->c->set(StorageBox::class, $this->boxWithVerifyDir($verifyDir));
        try {
            $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
            self::fail('RetryLater erwartet');
        } catch (RetryLater) {
        }
        $row = $this->blob($blob['id']);
        self::assertSame('stored', $row['state']);
        self::assertFileExists((string) $row['spool_path']);

        // Prüf-Mount sieht die Freigabe jetzt → verified
        unlink($verifyDir . '/.polder-mount-marker');
        rmdir($verifyDir);
        symlink(POLDER_TEST_TMP . '/box/polder', $verifyDir);
        $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        self::assertSame('verified', $this->blob($blob['id'])['state']);
        self::assertFileDoesNotExist((string) $row['spool_path']);
    }

    public function testStoreVerificationReadsVerifyMountNotTheWriteMount(): void
    {
        $blob = $this->ingest();
        // Haupt-Mount (Seitencache) zeigt die frisch geschriebene, gute Datei; der Prüf-Mount (cache=none)
        // sieht, was wirklich auf der Box liegt – hier Datenmüll. Die Prüfung muss das erkennen.
        $verifyDir = POLDER_TEST_TMP . '/verify-real';
        $real = $verifyDir . '/' . $blob['storage_key'];
        @mkdir(dirname($real), 0777, true);
        file_put_contents($real, random_bytes(5000));
        $this->c->set(StorageBox::class, $this->boxWithVerifyDir($verifyDir));
        try {
            $this->c->make(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
            self::fail('Prüfung über den Prüf-Mount muss fehlschlagen');
        } catch (RetryLater $e) {
            self::fail('Keine Wiederholung erwartet: ' . $e->getMessage());
        } catch (\Throwable) {
        }
        $row = $this->blob($blob['id']);
        self::assertSame('spooled', $row['state']);
        self::assertFileExists((string) $row['spool_path']);
    }

    public function testScrubReadsThroughVerifyMount(): void
    {
        $blob = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        $box = $this->c->get(StorageBox::class);
        // Prüf-Mount liefert den echten (hier: beschädigten) Inhalt, der Seitencache des Haupt-Mounts den alten
        $verifyDir = POLDER_TEST_TMP . '/verify-copy';
        $copy = $verifyDir . '/' . $blob['storage_key'];
        @mkdir(dirname($copy), 0777, true);
        $data = (string) file_get_contents($box->pathFor($blob['storage_key']));
        $data[strlen($data) - 5] = chr(ord($data[strlen($data) - 5]) ^ 0xFF);
        file_put_contents($copy, $data);

        $this->c->set(StorageBox::class, $this->boxWithVerifyDir($verifyDir));
        $this->db->exec('UPDATE blobs SET last_scrubbed_at = NULL');
        $this->c->make(StorageScrubHandler::class)->handle([]);
        self::assertSame('failed', $this->blob($blob['id'])['state']);
    }

    // ---- Befund 6 (Scrub, Löschen) ------------------------------------------------------------

    public function testScrubTransientReadErrorIsRecheckedOnceBeforeFailing(): void
    {
        $blob = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        $box = $this->boxWithVerifyDir(POLDER_TEST_TMP . '/box/polder');
        $this->c->set(StorageBox::class, $box);
        $path = $box->pathFor($blob['storage_key']);
        rename($path, $path . '.weg');
        $this->db->exec('UPDATE blobs SET last_scrubbed_at = NULL');

        $scrub = $this->c->make(StorageScrubHandler::class);
        $r = $scrub->run(PHP_INT_MAX, 100);
        self::assertSame([$blob['id']], $r['rechecks']);
        self::assertSame(0, $r['failed']);
        $row = $this->blob($blob['id']);
        self::assertSame('verified', $row['state']);
        self::assertSame(1, $row['scrub_soft_failures']);
        self::assertSame([], $this->notifier->sent);
        $job = $this->db->one("SELECT * FROM jobs WHERE type = 'storage.scrub'");
        self::assertNotNull($job);
        self::assertSame(['blob_ids' => [$blob['id']]], json_decode((string) $job['payload'], true));

        // zweiter Fehler in Folge → failed + Alarm
        $scrub->handle(['blob_ids' => [$blob['id']]]);
        self::assertSame('failed', $this->blob($blob['id'])['state']);
        self::assertSame(['Integrity check failed'], $this->notifier->titles());

        // Datei aus „Snapshot“ zurück → wieder verified, Zähler zurückgesetzt
        rename($path . '.weg', $path);
        $scrub->handle(['blob_ids' => [$blob['id']]]);
        $row = $this->blob($blob['id']);
        self::assertSame('verified', $row['state']);
        self::assertSame(0, $row['scrub_soft_failures']);
    }

    public function testCheckFailureNeverOverwritesDeleting(): void
    {
        $blob = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        $this->db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ?", [$blob['id']]);
        $result = $this->c->get(BlobVerifier::class)->markResult($blob['id'], new \Polder\Storage\StorageException('kaputt'));
        self::assertSame(BlobVerifier::IGNORED, $result);
        self::assertSame('deleting', $this->blob($blob['id'])['state']);
    }

    public function testDeleteJobRemovesFailedBlobWhoseMediaIsGone(): void
    {
        $blob = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        $path = $this->c->get(StorageBox::class)->pathFor($blob['storage_key']);
        $mediaId = (string) $this->db->value('SELECT id FROM media WHERE original_blob_id = ?', [$blob['id']]);
        self::assertTrue($this->c->get(\Polder\Media\MediaDeleter::class)->purge($this->uid, $mediaId, false));
        // z. B. älterer Scrub-Lauf hat „deleting“ mit „failed“ überschrieben
        $this->db->exec("UPDATE blobs SET state = 'failed' WHERE id = ?", [$blob['id']]);

        $this->c->get(StorageDeleteHandler::class)->handle(['blob_id' => $blob['id']]);
        self::assertSame('deleted', $this->blob($blob['id'])['state']);
        self::assertFileDoesNotExist($path);
    }

    public function testCleanupSchedulesDeletionOfBlobsWithoutMedia(): void
    {
        $blob = $this->ingest();
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);
        $this->db->exec('DELETE FROM media WHERE original_blob_id = ?', [$blob['id']]);
        $this->db->exec("UPDATE blobs SET state = 'failed', created_at = now() - interval '2 hours' WHERE id = ?", [$blob['id']]);
        $this->c->get(MaintenanceCleanupHandler::class)->handle([]);
        self::assertSame('deleting', $this->blob($blob['id'])['state']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'storage.delete' AND state = 'queued'"));
    }

    public function testMediaPurgedWhileStoringLeavesNoBoxFile(): void
    {
        $blob = $this->ingest();
        $mediaId = (string) $this->db->value('SELECT id FROM media WHERE original_blob_id = ?', [$blob['id']]);
        HookedFileStream::register();
        $this->db->exec('UPDATE blobs SET spool_path = ? WHERE id = ?', [HookedFileStream::url((string) $blob['spool_path']), $blob['id']]);
        $uid = $this->uid;
        $c = $this->c;
        // Während storage.store läuft: Medium endgültig gelöscht und der Löschjob ist schon fertig
        // (er lief, bevor die neue Box-Datei existierte, und hat daher nichts entfernt)
        HookedFileStream::$onOpen = static function () use ($c, $uid, $mediaId, $blob): void {
            $c->get(\Polder\Media\MediaDeleter::class)->purge($uid, $mediaId, false);
            $c->get(\Polder\Db\Database::class)->exec("UPDATE blobs SET state = 'deleted', deleted_at = now() WHERE id = ?", [$blob['id']]);
            $c->get(\Polder\Db\Database::class)->exec("UPDATE jobs SET state = 'done' WHERE type = 'storage.delete'");
        };
        $this->c->get(StoreBlobHandler::class)->handle(['blob_id' => $blob['id']]);

        self::assertSame('deleted', $this->blob($blob['id'])['state']);
        $box = $this->c->get(StorageBox::class);
        self::assertFileDoesNotExist($box->pathFor($blob['storage_key']), 'keine verwaiste Box-Datei');
        self::assertSame([], $box->partFilesFor($blob['storage_key']));
    }
}
