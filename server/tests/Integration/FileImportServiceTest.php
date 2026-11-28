<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Files\FileImportService;
use Polder\Http\ApiException;
use Polder\Storage\Spool;
use Polder\Storage\StorageException;
use Polder\Tests\TestCase;

final class FileImportServiceTest extends TestCase
{
    private int $uid;
    private FileImportService $import;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->import = $this->c->get(FileImportService::class);
    }

    /** Datei in einem Arbeitsverzeichnis (gleiche Partition wie der Spool, sofern nicht anders angegeben). */
    private function tmpFile(string $content, ?string $dir = null): string
    {
        $dir ??= POLDER_TEST_TMP . '/import';
        @mkdir($dir, 0777, true);
        $p = $dir . '/f-' . bin2hex(random_bytes(6));
        file_put_contents($p, $content);
        return $p;
    }

    public function testImportCreatesFoldersDedupesAndVersions(): void
    {
        $when = new \DateTimeImmutable('2023-03-04T05:06:07+01:00');
        $content = random_bytes(3000);
        $tmp = $this->tmpFile($content);
        $row = $this->import->importFile($this->uid, 'Google Drive/Belege/2023/Rechnung.pdf', $tmp, hash('sha256', $content), 3000, $when, 'google_drive');
        self::assertSame('created', $row['outcome']);
        self::assertSame('Rechnung.pdf', $row['name']);
        self::assertSame('file', $row['kind']);
        self::assertSame('google_drive', $row['origin']);
        self::assertSame('application/pdf', $row['mime']);
        self::assertSame(3000, (int) $row['size']);
        self::assertSame($this->uid, (int) $row['owner_id']);
        self::assertSame('2023-03-04 04:06:07+00', $row['modified_at']);
        self::assertFileDoesNotExist($tmp);
        // Ordner angelegt, mit Herkunft
        $folders = $this->db->all(
            "SELECT n.name, n.origin FROM file_ancestors(?::uuid) a JOIN file_nodes n ON n.id = a.node_id WHERE a.depth > 0 ORDER BY a.depth DESC",
            [$row['id']],
        );
        self::assertSame(['Google Drive', 'Belege', '2023'], array_column($folders, 'name'));
        self::assertSame(['google_drive'], array_values(array_unique(array_column($folders, 'origin'))));
        // Blob im Spool, Speicher-Job eingeplant
        $blob = $this->db->one("SELECT * FROM blobs WHERE kind = 'file'");
        self::assertNotNull($blob);
        self::assertSame('spooled', $blob['state']);
        self::assertSame($content, file_get_contents((string) $blob['spool_path']));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'storage.store'"));

        // gleicher Pfad + gleicher Inhalt (Wiederaufnahme): nichts Neues, Datei verbraucht
        $tmp = $this->tmpFile($content);
        $again = $this->import->importFile($this->uid, 'google drive/BELEGE/2023/Rechnung.pdf', $tmp, hash('sha256', $content), 3000, $when, 'google_drive');
        self::assertSame('unchanged', $again['outcome']);
        self::assertSame($row['id'], $again['id']);
        self::assertFileDoesNotExist($tmp);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_versions'));

        // gleicher Pfad + anderer Inhalt → neue Version
        $other = random_bytes(10);
        $v = $this->import->importFile($this->uid, 'Google Drive/Belege/2023/Rechnung.pdf', $this->tmpFile($other), hash('sha256', $other), 10, $when, 'google_drive', 'application/x-test');
        self::assertSame('version', $v['outcome']);
        self::assertSame($row['id'], $v['id']);
        self::assertSame('application/x-test', $v['mime']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM file_versions WHERE node_id = ?', [$row['id']]));

        // derselbe Inhalt an anderer Stelle → kein neuer Blob
        $copy = $this->import->importFile($this->uid, 'Google Drive/Kopie.pdf', $this->tmpFile($content), hash('sha256', $content), 3000, $when, 'google_drive');
        self::assertSame('created', $copy['outcome']);
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file'"));
        // leere Datei
        $empty = $this->import->importFile($this->uid, 'Google Takeout/leer.tar.xz', $this->tmpFile(''), hash('sha256', ''), 0, $when, 'google_takeout');
        self::assertSame('created', $empty['outcome']);
        self::assertSame('application/x-xz', $empty['mime']);

        // ensureFolder
        $id = $this->import->ensureFolder($this->uid, 'Google Drive/Belege');
        self::assertSame($id, (string) $this->db->value('SELECT parent_id FROM file_nodes WHERE id = ?', [$row['parent_id']]));
        self::assertSame('Belege', $this->db->value('SELECT name FROM file_nodes WHERE id = ?', [$id]));
        $new = $this->import->ensureFolder($this->uid, 'Google Takeout/Neu', 'google_takeout');
        self::assertSame('google_takeout', $this->db->value('SELECT origin FROM file_nodes WHERE id = ?', [$new]));

        // gespeichert und geprüft wie Uploads
        foreach ($this->db->all("SELECT id FROM blobs WHERE kind = 'file'") as $b) {
            $this->c->get(\Polder\Storage\StoreBlobHandler::class)->handle(['blob_id' => $b['id']]);
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file' AND state <> 'verified'"));
    }

    public function testCopyFromOtherPartitionVerifiesTheHash(): void
    {
        if (!is_dir('/dev/shm') || !is_writable('/dev/shm')) {
            self::markTestSkipped('Kein zweites Dateisystem (/dev/shm)');
        }
        $dir = '/dev/shm/polder-import-' . getmypid();
        $content = random_bytes(5000);
        $tmp = $this->tmpFile($content, $dir);
        try {
            // falscher Hash: Ausnahme, Datei bleibt liegen, nichts angelegt, Spool sauber
            try {
                $this->import->importFile($this->uid, 'a/b.bin', $tmp, hash('sha256', 'anders'), 5000, new \DateTimeImmutable(), 'upload');
                self::fail('Ausnahme erwartet');
            } catch (StorageException) {
            }
            self::assertFileExists($tmp);
            self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM file_nodes WHERE kind = 'file'"));
            self::assertSame([], glob($this->c->get(Spool::class)->root() . '/tmp/import-*') ?: []);

            $row = $this->import->importFile($this->uid, 'a/b.bin', $tmp, hash('sha256', $content), 5000, new \DateTimeImmutable(), 'upload');
            self::assertSame('created', $row['outcome']);
            self::assertFileDoesNotExist($tmp);
            self::assertSame($content, file_get_contents((string) $this->db->value("SELECT spool_path FROM blobs WHERE kind = 'file'")));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testInvalidArgumentsLeaveTheFile(): void
    {
        $tmp = $this->tmpFile('abc');
        $sha = hash('sha256', 'abc');
        foreach ([
            fn () => $this->import->importFile($this->uid, 'x.txt', $tmp, $sha, 4, new \DateTimeImmutable(), 'upload'),
            fn () => $this->import->importFile($this->uid, 'x.txt', $tmp, 'kaputt', 3, new \DateTimeImmutable(), 'upload'),
            fn () => $this->import->importFile($this->uid, 'x.txt', $tmp, $sha, 3, new \DateTimeImmutable(), 'unbekannt'),
            fn () => $this->import->importFile($this->uid, '/', $tmp, $sha, 3, new \DateTimeImmutable(), 'upload'),
            fn () => $this->import->importFile($this->uid, 'a/../b', $tmp, $sha, 3, new \DateTimeImmutable(), 'upload'),
        ] as $call) {
            try {
                $call();
                self::fail('Ausnahme erwartet');
            } catch (\InvalidArgumentException | ApiException) {
            }
            self::assertFileExists($tmp);
        }
        // Pfadteil ist eine Datei → 409 name_exists, Datei bleibt
        $this->import->importFile($this->uid, 'Datei', $this->tmpFile('x'), hash('sha256', 'x'), 1, new \DateTimeImmutable(), 'upload');
        try {
            $this->import->importFile($this->uid, 'Datei/x.txt', $tmp, $sha, 3, new \DateTimeImmutable(), 'upload');
            self::fail('Ausnahme erwartet');
        } catch (ApiException $e) {
            self::assertSame('name_exists', $e->errorCode);
        }
        self::assertFileExists($tmp);
        $this->expectException(\InvalidArgumentException::class);
        $this->import->ensureFolder($this->uid, '');
    }
}
