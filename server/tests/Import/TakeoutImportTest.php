<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Import\ImportInterrupted;
use Polder\Import\ImportOptions;
use Polder\Import\ImportReport;
use Polder\Jobs\JobQueue;
use Polder\Media\IngestService;
use Polder\Notify\Notifier;
use Polder\Storage\Spool;
use Polder\Storage\StoreBlobHandler;

final class TakeoutImportTest extends ImportTestCase
{
    private function sha(int $seed): string
    {
        return hash('sha256', TakeoutFixture::jpeg($seed));
    }

    /**
     * @param array<string, mixed> $snap
     * @return array<string, mixed>
     */
    private function entry(array $snap, string $basename, ?string $folderLike = null): array
    {
        foreach ($snap['entries'] as $e) {
            if ($e['basename'] === $basename && ($folderLike === null || str_contains((string) $e['folder'], $folderLike))) {
                $e['json'] = $e['json'] === null ? null : basename((string) $e['json']);
                $e['main'] = $e['main'] === null ? null : basename((string) $e['main']);
                return $e;
            }
        }
        self::fail("Eintrag $basename nicht gefunden");
    }

    public function testFullImportWithAllSpecialCases(): void
    {
        $user = $this->createUser();
        $fx = TakeoutFixture::standard($this->dir);
        $run = $this->importAll($user);

        $state = $this->db->one('SELECT * FROM import_runs WHERE id = ?', [$run]);
        self::assertSame('done', $state['state']);
        self::assertNotNull($state['finished_at']);
        $stats = json_decode((string) $state['stats'], true);
        self::assertSame(15, $stats['total']);
        self::assertSame(13, $stats['imported']);
        self::assertSame(1, $stats['duplicates']);
        self::assertSame(1, $stats['errors']);
        self::assertSame(1, $stats['without_json']);
        self::assertGreaterThan(10000, $stats['bytes']);
        self::assertSame(1, $stats['albums']);
        self::assertSame(1, $stats['orphan_json']);

        // 13 verschiedene Medien, 13 Blobs, alle Jobs eingeplant (+2 Speicher-Jobs: archive_browser.html als
        // übriges Produkt in Dateien/Google Takeout/Takeout.tar.xz, notes.txt aus dem Fotos-Ordner in „Google Fotos.tar.xz“)
        self::assertSame(13, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));
        self::assertSame(13, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'original'"));
        self::assertSame(15, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'storage.store'"));
        self::assertSame(13, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'preview.ensure' AND run_after <= now() + interval '5 seconds'"));
        self::assertSame(13, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'media.extract'"));

        // 1) Vollständige Metadaten, auch im Album vorhanden (Duplikat)
        $m1 = $this->mediaByName($user, 'IMG_0001.jpg');
        self::assertSame($this->sha(1), bin2hex((string) $m1['sha256']));
        self::assertSame('2019-01-01 00:00:00+00', $m1['taken_at']);
        self::assertSame('json', $m1['taken_at_source']);
        self::assertEqualsWithDelta(48.1, (float) $m1['latitude'], 1e-9);
        self::assertEqualsWithDelta(11.5, (float) $m1['longitude'], 1e-9);
        self::assertEqualsWithDelta(520.0, (float) $m1['altitude'], 1e-9);
        self::assertTrue($m1['is_favorite'], 'Favorit bleibt (ODER-Verknüpfung, Album-JSON sagt false)');
        self::assertSame('Strand', $m1['description'], 'Beschreibung nur setzen, wenn leer');
        self::assertNull($m1['archived_at']);
        self::assertNull($m1['trashed_at']);
        $sources = $this->db->all("SELECT * FROM media_sources WHERE media_id = ? ORDER BY created_at, takeout_path", [$m1['id']]);
        self::assertCount(2, $sources);
        $byPath = array_column($sources, null, 'takeout_path');
        $yearSrc = $byPath['Fotos von 2019/IMG_0001.jpg'];
        $albSrc = $byPath['Urlaub 2019/IMG_0001.jpg'];
        self::assertSame('google_takeout', $yearSrc['origin']);
        self::assertTrue($yearSrc['is_primary']);
        self::assertFalse($albSrc['is_primary']);
        self::assertNull($yearSrc['takeout_album'], 'Jahresordner ist kein Album');
        self::assertSame('Urlaub Sommer', $albSrc['takeout_album']);
        self::assertSame('WhatsApp Images', $yearSrc['takeout_device_folder']);
        self::assertSame('IMG_0001.jpg', $yearSrc['original_filename']);
        $raw = json_decode((string) $yearSrc['raw_json'], true);
        self::assertSame('Strand', $raw['description']);
        self::assertSame('3', $raw['imageViews'], 'komplettes JSON als raw_json');

        // Album + Album-Metadaten
        $albums = $this->db->all('SELECT * FROM albums WHERE user_id = ?', [$user]);
        self::assertCount(1, $albums);
        self::assertSame('google_takeout', $albums[0]['origin']);
        self::assertSame('Urlaub 2019', $albums[0]['external_ref']);
        self::assertSame('Urlaub Sommer', $albums[0]['title']);
        self::assertSame('Schöne Zeit', $albums[0]['description']);
        $items = $this->db->all('SELECT m.sha256 FROM album_items i JOIN media m ON m.id = i.media_id WHERE i.album_id = ?', [$albums[0]['id']]);
        $hashes = array_map(fn ($r) => bin2hex((string) $r['sha256']), $items);
        sort($hashes);
        $expect = [$this->sha(1), $this->sha(10)];
        sort($expect);
        self::assertSame($expect, $hashes);

        // Personen (je Nutzer eindeutig)
        $people = $this->db->all('SELECT name FROM people WHERE user_id = ? ORDER BY name', [$user]);
        self::assertSame(['Lisa', 'Max'], array_column($people, 'name'));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM media_people WHERE media_id = ?', [$m1['id']]));

        // 2) JSON in anderem ZIP (supplemental-metadata)
        $m2 = $this->mediaByName($user, 'IMG_0002.jpg');
        self::assertSame(gmdate('Y-m-d H:i:s', 1_547_000_000) . '+00', $m2['taken_at']);
        self::assertSame('json', $m2['taken_at_source']);

        // 3) gekürzter JSON-Name
        $m3 = $this->mediaByName($user, 'IMG_20190101_123456789_HDR.jpg');
        self::assertSame(gmdate('Y-m-d H:i:s', 1_548_000_000) . '+00', $m3['taken_at']);
        self::assertSame('json', $m3['taken_at_source']);

        // 4) Duplikatzähler: IMG_0003(1).jpg bekommt das Datum aus IMG_0003.jpg(1).json; Originalname = title
        $a = $this->db->one("SELECT m.taken_at FROM media m WHERE m.user_id = ? AND m.sha256 = ?", [$user, \Polder\Db\Database::bytes(hex2bin($this->sha(4)))]);
        $b = $this->db->one("SELECT m.taken_at FROM media m WHERE m.user_id = ? AND m.sha256 = ?", [$user, \Polder\Db\Database::bytes(hex2bin($this->sha(5)))]);
        self::assertSame(gmdate('Y-m-d H:i:s', 1_551_000_000) . '+00', $a['taken_at']);
        self::assertSame(gmdate('Y-m-d H:i:s', 1_552_000_000) . '+00', $b['taken_at']);

        // 5) bearbeitet: beide gespeichert, verknüpft, JSON geerbt (Datum), Originalname = Dateiname
        $orig = $this->db->one('SELECT * FROM media WHERE user_id = ? AND sha256 = ?', [$user, \Polder\Db\Database::bytes(hex2bin($this->sha(6)))]);
        $edit = $this->db->one('SELECT * FROM media WHERE user_id = ? AND sha256 = ?', [$user, \Polder\Db\Database::bytes(hex2bin($this->sha(7)))]);
        self::assertNotNull($orig);
        self::assertNotNull($edit);
        self::assertSame($orig['taken_at'], $edit['taken_at']);
        self::assertSame('json', $edit['taken_at_source']);
        self::assertSame('Original', $edit['description']);
        self::assertSame('IMG_0004-bearbeitet.jpg', $this->db->value('SELECT original_filename FROM media_sources WHERE media_id = ?', [$edit['id']]));
        $link = $this->db->all('SELECT * FROM media_links WHERE media_id = ?', [$edit['id']]);
        self::assertCount(1, $link);
        self::assertSame($orig['id'], $link[0]['related_media_id']);
        self::assertSame('edited_from', $link[0]['kind']);

        // 6) Bewegungsfoto: Video → Foto (motion_part), Video erbt Datum
        $photo = $this->db->one('SELECT * FROM media WHERE user_id = ? AND sha256 = ?', [$user, \Polder\Db\Database::bytes(hex2bin($this->sha(8)))]);
        $video = $this->db->one('SELECT * FROM media WHERE user_id = ? AND sha256 = ?', [$user, \Polder\Db\Database::bytes(hex2bin($fx['mp4_sha']))]);
        self::assertNotNull($video);
        self::assertSame('video', $video['media_type']);
        self::assertSame($photo['taken_at'], $video['taken_at']);
        $ml = $this->db->all('SELECT * FROM media_links WHERE media_id = ?', [$video['id']]);
        self::assertCount(1, $ml);
        self::assertSame(['motion_part', $photo['id']], [$ml[0]['kind'], $ml[0]['related_media_id']]);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM media_links'));

        // 7) ohne JSON: Dateizeit aus dem ZIP, im Bericht
        $nj = $this->db->one('SELECT * FROM media WHERE user_id = ? AND sha256 = ?', [$user, \Polder\Db\Database::bytes(hex2bin($this->sha(9)))]);
        self::assertSame('file', $nj['taken_at_source']);
        self::assertEqualsWithDelta($fx['mtime'], strtotime((string) $nj['taken_at']), 2);

        // Archiv / Papierkorb
        $arch = $this->mediaByName($user, 'ARCH.jpg');
        self::assertNotNull($arch['archived_at']);
        self::assertNull($arch['trashed_at']);
        $trash = $this->mediaByName($user, 'TRASH.jpg');
        self::assertNotNull($trash['trashed_at']);
        self::assertEqualsWithDelta(time(), strtotime((string) $trash['trashed_at']), 120, 'Papierkorb-Frist beginnt mit dem Import');
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM album_items WHERE media_id IN (?, ?)', [$arch['id'], $trash['id']]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM albums'));

        // Eintragszustände
        $snap = $this->snapshot($user, $run);
        self::assertSame('imported', $this->entry($snap, 'IMG_0001.jpg', 'Fotos von')['state']);
        self::assertSame('duplicate', $this->entry($snap, 'IMG_0001.jpg', 'Urlaub')['state']);
        self::assertNotNull($this->entry($snap, 'IMG_0001.jpg', 'Urlaub')['media_hash']);
        $br = $this->entry($snap, 'BROKEN.jpg');
        self::assertSame('error', $br['state']);
        self::assertStringContainsString('defekt', (string) $br['message']);
        // keine Mediendatei im Fotos-Ordner: nicht verworfen, sondern archiviert (übrige Produkte gewählt)
        self::assertSame('takeout', $this->entry($snap, 'notes.txt')['kind']);
        self::assertSame('imported', $this->entry($snap, 'notes.txt')['state']);
        self::assertSame('Google Fotos/Fotos von 2019', $this->entry($snap, 'notes.txt')['folder']);
        self::assertSame(['Google Fotos.tar.xz', 'Takeout.tar.xz'], array_column($this->db->all(
            "SELECT file_name FROM import_packs WHERE run_id = ? AND state = 'imported' ORDER BY file_name",
            [$run],
        ), 'file_name'));
        self::assertSame('skipped', $this->entry($snap, 'ORPHAN.jpg.json')['state']);
        self::assertSame('album_meta', $this->entry($snap, 'metadata.json')['kind']);
        self::assertSame('IMG_0004.jpg.json', $this->entry($snap, 'IMG_0004-bearbeitet.jpg')['json']);
        self::assertSame('edited', $this->entry($snap, 'IMG_0004-bearbeitet.jpg')['variant']);
        self::assertSame('motion', $this->entry($snap, 'PXL_20190505_101010.mp4')['variant']);
        self::assertNull($this->entry($snap, 'NOJSON.jpg')['json']);
        self::assertSame('IMG_0002.jpg.supplemental-metadata.json', $this->entry($snap, 'IMG_0002.jpg')['json']);
        self::assertSame('IMG_0003.jpg(1).json', $this->entry($snap, 'IMG_0003(1).jpg')['json']);

        // Bericht
        $problems = (new ImportReport($this->db))->problems($run);
        $cats = [];
        foreach ($problems as $p) {
            $cats[$p['category']][] = basename($p['entry']);
        }
        self::assertSame(['BROKEN.jpg'], $cats[ImportReport::CAT_ERROR]);
        self::assertSame(['NOJSON.jpg'], $cats[ImportReport::CAT_NO_JSON]);
        self::assertArrayNotHasKey(ImportReport::CAT_SKIPPED, $cats);
        self::assertSame(['ORPHAN.jpg.json'], $cats[ImportReport::CAT_ORPHAN_JSON]);

        // Benachrichtigung
        self::assertSame([[Notifier::INFO, 'Takeout-Import abgeschlossen', '13 Dateien importiert, 1 Duplikat, 2 Probleme; Google Takeout: 1 Archiv(e)']], $this->notes);

        // keine Arbeitsdateien übrig
        self::assertSame([], glob($this->c->get(Spool::class)->root() . '/tmp/imp-*') ?: []);

        // erneuter Aufruf eines abgeschlossenen Laufs ändert nichts und benachrichtigt nicht noch einmal
        $this->runner()->run($run);
        self::assertCount(1, $this->notes);
    }

    public function testImportedFilesAreStoredByWorker(): void
    {
        $user = $this->createUser();
        TakeoutFixture::standard($this->dir);
        $this->importAll($user);
        $jobs = $this->c->get(JobQueue::class);
        $handler = $this->c->get(StoreBlobHandler::class);
        $n = 0;
        while (($job = $jobs->reserve('storage', 't')) !== null) {
            $handler->handle($job['payload']);
            $jobs->complete($job['id']);
            $n++;
        }
        // 13 Originale + Dateien/Google Takeout/Takeout.tar.xz (archive_browser.html) + Google Fotos.tar.xz (notes.txt)
        self::assertSame(15, $n);
        self::assertSame(15, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'verified'"));
        self::assertSame(13, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'verified' AND kind = 'original'"));
    }

    public function testDuplicateOfPhoneBackupKeepsOneMediumAndAddsSource(): void
    {
        $user = $this->createUser();
        TakeoutFixture::standard($this->dir);
        // dasselbe Foto wurde schon vom Handy gesichert (ohne Favorit/Ort/Beschreibung)
        $bytes = TakeoutFixture::jpeg(1);
        $tmp = $this->c->get(Spool::class)->path('tmp', 'phone-1');
        file_put_contents($tmp, $bytes);
        $this->c->get(IngestService::class)->ingest($user, $tmp, hash('sha256', $bytes, true),
            ['taken_at' => '2019-01-01T00:00:00Z', 'taken_at_source' => 'exif'],
            ['origin' => 'device', 'original_filename' => '20190101_000000.jpg', 'relative_path' => 'DCIM/Camera/']);

        $run = $this->importAll($user);
        self::assertSame(13, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]), 'ein Medium weniger neu angelegt (13 − 1 + 1 vom Handy)');
        $m = $this->mediaByName($user, '20190101_000000.jpg');
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM media_sources WHERE media_id = ?', [$m['id']]));
        self::assertSame('device', $this->db->value('SELECT origin FROM media_sources WHERE media_id = ? AND is_primary', [$m['id']]));
        self::assertTrue($m['is_favorite']);
        self::assertSame('Strand', $m['description']);
        self::assertEqualsWithDelta(48.1, (float) $m['latitude'], 1e-9);
        self::assertSame('exif', $m['taken_at_source']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM media_people WHERE media_id = ?', [$m['id']]));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM album_items WHERE media_id = ?', [$m['id']]) + 1, 'Album-Zuordnung ergänzt');
        $stats = json_decode((string) $this->db->value('SELECT stats FROM import_runs WHERE id = ?', [$run]), true);
        self::assertSame(2, $stats['duplicates']);
        self::assertSame(12, $stats['imported']);
    }

    public function testUnpackedDirectoryGivesSameResultAsZips(): void
    {
        $zipDir = $this->dir . '/zips';
        $outDir = $this->dir . '/unpacked';
        mkdir($zipDir);
        mkdir($outDir);
        TakeoutFixture::standard($zipDir);
        foreach (glob($zipDir . '/*.zip') ?: [] as $z) {
            $zip = new \ZipArchive();
            $zip->open($z);
            // der defekte Eintrag lässt sich nicht entpacken: ersatzweise defekte Datei kleiner schreiben
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with($name, '/')) {
                    continue;
                }
                $stream = $zip->getStream($name);
                $data = $stream === false ? '' : (string) @stream_get_contents($stream);
                if (str_ends_with($name, 'BROKEN.jpg')) {
                    $data = substr($data, 0, 2000); // „abgeschnittene“ Datei: kleiner als in der Quelle angegeben ist hier egal
                }
                @mkdir(dirname("$outDir/$name"), 0777, true);
                file_put_contents("$outDir/$name", $data);
                touch("$outDir/$name", (int) ($zip->statIndex($i)['mtime'] ?? time()));
            }
            $zip->close();
        }
        $u1 = $this->createNamedUser('a@example.org');
        $u2 = $this->createNamedUser('b@example.org');
        $r1 = $this->importAll($u1, $zipDir);
        $r2 = $this->importAll($u2, $outDir);
        $s1 = $this->snapshot($u1, $r1, false);
        $s2 = $this->snapshot($u2, $r2, false);
        // Unterschied nur beim defekten Eintrag: im ZIP CRC-Fehler, im Ordner eine (verkürzte) lesbare Datei
        foreach (['entries', 'stats', 'media', 'sources'] as $k) {
            $s1[$k] = array_values(array_filter($s1[$k], fn ($r) => !str_contains(json_encode($r, JSON_UNESCAPED_UNICODE) ?: '', 'BROKEN')));
            $s2[$k] = array_values(array_filter($s2[$k], fn ($r) => !str_contains(json_encode($r, JSON_UNESCAPED_UNICODE) ?: '', 'BROKEN')));
        }
        unset($s1['stats'], $s2['stats']);
        // die verkürzte BROKEN.jpg wurde im Ordner importiert (ein Medium mehr)
        $s2['media'] = array_values(array_filter($s2['media'], fn ($m) => $m['size'] !== 2000));
        $s2['blobs'] = $s1['blobs'];
        self::assertEquals($s1, $s2);
    }

    public function testSpoolThrottleWaitsForStorageWorker(): void
    {
        $user = $this->createUser();
        TakeoutFixture::standard($this->dir);
        $jobs = $this->c->get(JobQueue::class);
        $handler = $this->c->get(StoreBlobHandler::class);
        $sleeps = 0;
        $maxPendingSeen = 0;
        $guard = $this->c->get(\Polder\Import\SpoolGuard::class);
        /** @var array<string, class-string<\Polder\Jobs\JobHandler>> $handlers */
        $handlers = require dirname(__DIR__, 2) . '/config/jobs.php';
        // Storage- und Medien-Worker: gesicherte Takeout-Originale bleiben im Spool, bis Metadaten und
        // Vorschauen erledigt sind (Review 2, M8) – erst dann ist der Platz wieder frei
        $drain = function (int $s) use (&$sleeps, $jobs, $handler, $handlers): void {
            self::assertSame(30, $s);
            $sleeps++;
            while (($job = $jobs->reserve('storage', 't')) !== null) {
                $handler->handle($job['payload']);
                $jobs->complete($job['id']);
            }
            $this->db->exec("UPDATE jobs SET run_after = now() WHERE queue = 'media' AND state = 'queued'");
            while (($job = $jobs->reserve('media', 't')) !== null) {
                try {
                    $this->c->get($handlers[$job['type']])->handle($job['payload']);
                    $jobs->complete($job['id']);
                } catch (\Polder\Jobs\RetryLater) {
                    $jobs->postpone($job['id'], 3600, 'Test');
                }
            }
        };
        $opts = new ImportOptions(maxPendingBytes: 1, sleep: $drain, afterEntry: function () use ($guard, &$maxPendingSeen): void {
            $maxPendingSeen = max($maxPendingSeen, $guard->pendingBytes());
        });
        $run = $this->importAll($user, null, $opts);
        self::assertGreaterThan(5, $sleeps, 'vor fast jeder Datei musste der Storage-Worker erst hinterherkommen');
        self::assertLessThan(20000, $maxPendingSeen, 'es wartet nie mehr als eine Datei im Spool');
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$run]));
        self::assertSame(13, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));
    }

    public function testImportWaitsWhileSpoolIsFull(): void
    {
        $user = $this->createUser();
        TakeoutFixture::zip($this->dir . '/a.zip', [
            'Takeout/Google Fotos/Fotos von 2020/big.mp4' => random_bytes(2000),
            'Takeout/Google Fotos/Fotos von 2020/big.mp4.json' => TakeoutFixture::json('big.mp4', 1_580_000_000),
        ]);
        // Spool mit 100 % Mindestfreiplatz: es passt nichts, der Import wartet (Schleife mit sleep) und legt nichts an
        $spool = new Spool(POLDER_TEST_TMP . '/spool', 100, 100);
        $runner = new \Polder\Import\ImportRunner(
            $this->db, $spool, $this->c->get(IngestService::class), $this->c->get(Notifier::class),
            $this->c->get(\Psr\Log\LoggerInterface::class), new \Polder\Import\ExifDateProbe(),
            new \Polder\Import\SpoolGuard($this->db, $spool, $this->c->get(\Psr\Log\LoggerInterface::class)),
            $this->c->get(\Polder\Import\DriveImporter::class), $this->c->get(\Polder\Import\TakeoutPacker::class),
            $this->c->get(\Polder\Storage\DirectStore::class),
        );
        $waits = 0;
        $id = $runner->createRun($user, $this->dir);
        try {
            $runner->run($id, new ImportOptions(sleep: function () use (&$waits): void {
                if (++$waits > 3) {
                    throw new ImportInterrupted('Test: Abbruch nach drei Wartezyklen');
                }
            }));
            self::fail('Abbruch erwartet');
        } catch (ImportInterrupted) {
        }
        self::assertSame(4, $waits);
        self::assertSame('importing', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media'));
    }

    public function testLargeVideoIsStreamedNotLoadedIntoMemory(): void
    {
        $user = $this->createUser();
        $size = 96 * 1024 * 1024;
        // Datei in Stücken schreiben (Test selbst soll nicht 96 MB im Speicher halten)
        $big = $this->dir . '/big.bin';
        $fh = fopen($big, 'wb');
        $chunk = random_bytes(1024 * 1024);
        for ($i = 0; $i < 96; $i++) {
            fwrite($fh, $chunk . pack('N', $i));
        }
        fclose($fh);
        $zipPath = $this->dir . '/z/takeout-001.zip';
        mkdir(dirname($zipPath));
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFile($big, 'Takeout/Google Fotos/Fotos von 2021/huge.mp4');
        $zip->setCompressionName('Takeout/Google Fotos/Fotos von 2021/huge.mp4', \ZipArchive::CM_DEFLATE);
        $zip->addFromString('Takeout/Google Fotos/Fotos von 2021/huge.mp4.json', TakeoutFixture::json('huge.mp4', 1_620_000_000));
        $zip->close();
        $expected = hash_file('sha256', $big);
        unlink($big);

        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $run = $this->importAll($user, dirname($zipPath));
        $peak = memory_get_peak_usage() - $before;
        self::assertLessThan(24 * 1024 * 1024, $peak, 'Streaming: Spitzenverbrauch weit unter der Dateigröße');
        $m = $this->mediaByName($user, 'huge.mp4');
        self::assertSame($expected, bin2hex((string) $m['sha256']));
        self::assertGreaterThan($size, (int) $m['size']);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$run]));
    }

    public function testExifDateUsedWhenNoJson(): void
    {
        if (trim((string) shell_exec('command -v exiftool')) === '') {
            self::markTestSkipped('exiftool nicht installiert');
        }
        $user = $this->createUser();
        $jpg = $this->dir . '/with-exif.jpg';
        file_put_contents($jpg, TakeoutFixture::jpeg(77));
        exec('exiftool -q -overwrite_original -DateTimeOriginal="2018:07:04 12:00:00" -OffsetTimeOriginal="+02:00" ' . escapeshellarg($jpg));
        $bytes = (string) file_get_contents($jpg);
        $notAnImage = random_bytes(500);
        TakeoutFixture::zip($this->dir . '/z/a.zip', [
            'Takeout/Google Fotos/Fotos von 2018/exif.jpg' => $bytes,
            'Takeout/Google Fotos/Fotos von 2018/garbage.jpg' => ['data' => $notAnImage, 'mtime' => 1_400_000_000],
        ]);
        unlink($jpg);
        $this->importAll($user, $this->dir . '/z');
        $m = $this->mediaByName($user, 'exif.jpg');
        self::assertSame('exif', $m['taken_at_source']);
        self::assertSame('2018-07-04 10:00:00+00', $m['taken_at']);
        self::assertSame(120, (int) $m['taken_at_offset_min']);
        $g = $this->mediaByName($user, 'garbage.jpg');
        self::assertSame('file', $g['taken_at_source'], 'Nicht-Bild: exiftool scheitert, Dateizeit als Rückfall');
    }

    /**
     * ZIP mit den JSON-Dateien ist beim Zuordnen nicht erreichbar (Freigabe weg): früher „JSON nicht lesbar“ als Fehler
     * und die Fotos kamen ohne Metadaten (Aufnahmezeit aus der Datei); jetzt hält der Lauf an und ordnet später richtig zu.
     */
    public function testUnreachableJsonZipDuringMatchingStopsRun(): void
    {
        TakeoutFixture::standard($this->dir);
        $ref = $this->createNamedUser('ref@example.org');
        $refRun = $this->importAll($ref);

        $user = $this->createUser();
        $id = $this->startRun($user);
        try {
            $this->runner()->run($id, new ImportOptions(shouldStop: fn (): bool => $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]) === 'matching'));
            self::fail('Abbruch erwartet');
        } catch (ImportInterrupted) {
        }
        $zip2 = $this->dir . '/takeout-20250101T000000Z-002.zip';
        $away = POLDER_TEST_TMP . '/weg-' . bin2hex(random_bytes(4)) . '.zip';
        rename($zip2, $away);
        try {
            $this->runner()->run($id);
            self::fail('ImportFailed erwartet');
        } catch (\Polder\Import\ImportFailed $e) {
            self::assertStringContainsString('Import-Quelle nicht mehr erreichbar', $e->getMessage());
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'json' AND state = 'error'", [$id]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));
        rename($away, $zip2);
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertSame($this->snapshot($ref, $refRun)['media'], $this->snapshot($user, $id)['media'], 'gleiche Metadaten wie ohne Ausfall');
    }

    public function testMissingSourceDirectoryFailsRun(): void
    {
        $user = $this->createUser();
        $id = $this->startRun($user, $this->dir . '/gibt-es-nicht');
        try {
            $this->runner()->run($id);
            self::fail('ImportFailed erwartet');
        } catch (\Polder\Import\ImportFailed) {
        }
        self::assertSame('failed', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        // Verzeichnis nachliefern, fortsetzen
        mkdir($this->dir . '/gibt-es-nicht');
        TakeoutFixture::zip($this->dir . '/gibt-es-nicht/a.zip', ['Takeout/Google Fotos/Fotos von 2020/a.jpg' => TakeoutFixture::jpeg(3)]);
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media'));
    }
}
