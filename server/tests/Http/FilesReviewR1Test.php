<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Config\Config;
use Polder\Files\FileContentStore;
use Polder\Files\FileImportService;
use Polder\Files\FileService;
use Polder\Http\ApiException;
use Polder\Import\TakeoutPaths;

/** Befunde aus Review R1 (Dateien, Freigaben, ZIP). */
final class FilesReviewR1Test extends FilesTestCase
{
    /**
     * Die Datenbank lehnt Steuerzeichen über [[:cntrl:]] ab – das umfasst auch C1-Steuerzeichen (U+0080–U+009F,
     * z. B. falsch dekodierte Windows-1252-Namen) und je nach Locale U+2028/U+2029. Die API muss sie als 422
     * ablehnen (vorher 500), der Takeout-Import muss sie bereinigen (vorher PDOException → Lauf bricht ab).
     */
    public function testC1ControlCharactersAreRejectedNotServerError(): void
    {
        $token = $this->login($this->createUser());
        foreach (["Rechnung\u{0096}2023", "a\u{0085}b", "x\u{2028}y", "x\u{2029}y", "\u{009F}"] as $bad) {
            $res = $this->request('POST', '/files/folders', ['parentId' => null, 'name' => $bad], [], $token);
            $this->assertError($res, 422, 'validation_failed');
            $res = $this->request('POST', '/files/uploads', [
                'sha256' => hash('sha256', 'x'), 'size' => 1, 'parentId' => null, 'name' => $bad . '.txt',
            ], [], $token);
            $this->assertError($res, 422, 'validation_failed');
            // Import: bereinigter Name ist gültig
            $safe = TakeoutPaths::safeName($bad);
            self::assertNotSame($bad, $safe);
            self::assertSame(1, $this->db->value("SELECT CASE WHEN ? ~ '[[:cntrl:]]' THEN 0 ELSE 1 END", [$safe]));
        }
        // Gültige Sonderzeichen bleiben erlaubt
        $this->mkdir($token, "Grüße – „ok“ €");
    }

    public function testImportWithC1NameFailsAsValidationNotDatabaseError(): void
    {
        $uid = $this->createUser();
        $dir = POLDER_TEST_TMP . '/import';
        @mkdir($dir, 0777, true);
        $tmp = $dir . '/c1-' . bin2hex(random_bytes(4));
        file_put_contents($tmp, 'abc');
        try {
            $this->c->get(FileImportService::class)->importFile($uid, "Google Drive/Bericht\u{0084}.pdf", $tmp, hash('sha256', 'abc'), 3, new \DateTimeImmutable(), 'google_drive');
            self::fail('Ungültiger Name angenommen');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Großer Ordner als ZIP: vorher ~2 KB PHP-Speicher je Eintrag (alle Zeilen + Closure je Datei + zentrales
     * Verzeichnis als ein String) → bei memory_limit 256M Abbruch (500) ab etwa 80 000 Dateien.
     */
    public function testLargeFolderZipUsesLittleMemoryAndHasEntryLimit(): void
    {
        $this->c->set(Config::class, Config::fromArray(POLDER_TEST_ENV + ['ZIP_MAX_ENTRIES' => '30001']));
        $uid = $this->createUser();
        $token = $this->login($uid);
        $folder = $this->mkdir($token, 'Drive');
        $file = $this->uploadFile($token, 'x', 'a.txt', $folder['id']);
        $n = 30_000;
        // Viele Dateien mit demselben Inhalt (eine Version je Knoten, gleicher Blob)
        $this->db->transaction(function () use ($uid, $folder, $n, $file): void {
            $this->db->exec(
                "CREATE TEMP TABLE ids ON COMMIT DROP AS
                 SELECT g, gen_random_uuid() AS node, gen_random_uuid() AS ver FROM generate_series(2, ?) g",
                [$n],
            );
            $this->db->exec(
                "INSERT INTO file_nodes (id, owner_id, parent_id, name, kind, size, current_version_id)
                 SELECT node, ?, ?::uuid, 'Datei ' || g || ' mit etwas längerem Namen.pdf', 'file', 1, ver FROM ids",
                [$uid, $folder['id']],
            );
            $this->db->exec(
                'INSERT INTO file_versions (id, node_id, blob_id, sha256, size, modified_at)
                 SELECT ids.ver, ids.node, ov.blob_id, ov.sha256, 1, now() FROM ids, file_versions ov WHERE ov.id = ?::uuid',
                [$file['versionId']],
            );
        });
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $res = $this->request('GET', '/files/nodes/' . $folder['id'] . '/zip', null, [], $token);
        self::assertSame(200, $res->getStatusCode());
        $path = POLDER_TEST_TMP . '/big-' . bin2hex(random_bytes(4)) . '.zip';
        $out = fopen($path, 'wb');
        self::assertNotFalse($out);
        $body = $res->getBody();
        while (!$body->eof()) {
            fwrite($out, $body->read(1_048_576));
        }
        fclose($out);
        $peak = memory_get_peak_usage() - $before;
        self::assertLessThan(25_000_000, $peak, 'Speicher je ZIP-Eintrag zu hoch: ' . $peak);
        self::assertSame((int) $res->getHeaderLine('Content-Length'), filesize($path));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
        self::assertSame($n + 1, $zip->numFiles);
        self::assertSame('x', $zip->getFromName('Drive/Datei 29999 mit etwas längerem Namen.pdf'));
        self::assertSame('x', $zip->getFromName('Drive/a.txt'));
        $zip->close();
        unlink($path);

        // Grenze: ein Eintrag mehr → 422 vor dem ersten Byte
        $this->uploadFile($token, 'y', 'b.txt', $folder['id']);
        $this->assertError($this->request('GET', '/files/nodes/' . $folder['id'] . '/zip', null, [], $token), 422, 'validation_failed');
    }

    /**
     * Endgültiges Löschen eines großen Ordners: je Blob eine eigene Transaktion – bei Hunderttausenden Dateien
     * viele Minuten im Request. Jetzt ab COLLECT_INLINE_MAX im Hintergrund; files.cleanup plant sich erneut ein,
     * solange es Rückstand gibt (vorher höchstens 5000 Blobs je Tag).
     */
    public function testPurgingAHugeFolderCollectsBlobsInTheBackground(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $folder = $this->mkdir($token, 'Import');
        $n = FileService::COLLECT_INLINE_MAX + 5;
        $this->db->transaction(function () use ($uid, $folder, $n): void {
            $this->db->exec(
                "CREATE TEMP TABLE ids ON COMMIT DROP AS
                 SELECT g, gen_random_uuid() AS node, gen_random_uuid() AS ver, gen_random_uuid() AS blob,
                        sha256(('inhalt ' || g)::bytea) AS sha FROM generate_series(1, ?) g",
                [$n],
            );
            $this->db->exec(
                "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, box_id)
                 SELECT blob, ?, 'data/' || blob, 'file', 1, 'verified', 1 FROM ids",
                [$uid],
            );
            $this->db->exec('INSERT INTO file_contents (owner_id, sha256, blob_id, size) SELECT ?, sha, blob, 1 FROM ids', [$uid]);
            $this->db->exec(
                "INSERT INTO file_nodes (id, owner_id, parent_id, name, kind, size, current_version_id)
                 SELECT node, ?, ?::uuid, 'f' || g, 'file', 1, ver FROM ids",
                [$uid, $folder['id']],
            );
            $this->db->exec('INSERT INTO file_versions (id, node_id, blob_id, sha256, size, modified_at) SELECT ver, node, blob, sha, 1, now() FROM ids');
        });
        $this->request('DELETE', '/files/nodes/' . $folder['id'], null, [], $token);
        $res = $this->request('DELETE', '/files/trash/' . $folder['id'], null, [], $token);
        self::assertSame(204, $res->getStatusCode());
        // Im Request nichts einzeln markiert, Hintergrundjob eingeplant
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'deleting'"));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'files.cleanup' AND state = 'queued'"));
        // Grenze je Lauf erreicht → weitere Kandidaten gemeldet (der Job plant sich dann erneut ein)
        $store = $this->c->get(FileContentStore::class);
        self::assertInstanceOf(FileContentStore::class, $store);
        $more = false;
        $marked = $store->collectUnreferenced(10, $more);
        self::assertSame(10, $marked);
        self::assertTrue($more);
        $this->runJobs(['files.cleanup']);
        self::assertSame($n, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file' AND state = 'deleting'"));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_contents'));
        self::assertSame(0, $store->collectUnreferenced(10, $more));
        self::assertFalse($more);
    }

    /** Papierkorb leeren, während ein früherer Hintergrundjob noch läuft: die neue Anfrage darf nicht verfallen. */
    public function testEmptyTrashWhileAnEarlierJobRunsIsNotLost(): void
    {
        $token = $this->login($this->createUser());
        $trashSome = function (string $prefix) use ($token): void {
            for ($i = 0; $i < FileService::EMPTY_INLINE_MAX + 2; $i++) {
                $n = $this->mkdir($token, "$prefix$i");
                $this->request('DELETE', '/files/nodes/' . $n['id'], null, [], $token);
            }
        };
        $trashSome('a');
        $this->request('POST', '/files/trash/empty', null, [], $token);
        // Der erste Job läuft gerade (ältere Grenze „before“)
        $this->db->exec("UPDATE jobs SET state = 'running' WHERE type = 'files.trash_empty'");
        $this->db->exec("SELECT pg_sleep(0.01)");
        $trashSome('b');
        $this->request('POST', '/files/trash/empty', null, [], $token);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'files.trash_empty' AND state = 'queued'"));
        $this->db->exec("UPDATE jobs SET state = 'queued' WHERE type = 'files.trash_empty'");
        $this->runJobs(['files.trash_empty']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_nodes'));
    }
}
