<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Import\ImportFailed;
use Polder\Import\ImportOptions;
use Polder\Import\ImportRunHandler;
use Polder\Media\IngestService;
use Polder\Notify\Notifier;
use Polder\Storage\Spool;

/** Regressionstests zu den Review-Befunden (Papierkorb/Archiv, defekte Quellen, Namen, Zip-Bombe, Benachrichtigungen). */
final class ReviewRegressionTest extends ImportTestCase
{
    private const P = 'Takeout/Google Fotos/';

    /**
     * @param array<string, mixed> $jsonExtra
     * @return array<string, string>
     */
    private function jpegPair(string $folder, string $name, int $seed, int $ts, array $jsonExtra = []): array
    {
        return [
            self::P . "$folder/$name" => TakeoutFixture::jpeg($seed),
            self::P . "$folder/$name.json" => TakeoutFixture::json($name, $ts, $jsonExtra),
        ];
    }

    private function trashed(int $user, string $name): bool
    {
        return $this->mediaByName($user, $name)['trashed_at'] !== null;
    }

    private function archived(int $user, string $name): bool
    {
        return $this->mediaByName($user, $name)['archived_at'] !== null;
    }

    public function testAlbumsNamedBinOrArchiveWithMetadataAreNotTrashedOrArchived(): void
    {
        $user = $this->createUser();
        $entries = [];
        foreach (['Bin' => 1, 'Papierkorb' => 2, 'Archiv' => 3] as $album => $seed) {
            $entries[self::P . "$album/metadata.json"] = TakeoutFixture::albumMeta("Album $album");
            $entries += $this->jpegPair($album, "in_$album.jpg", $seed, 1_600_000_000 + $seed);
        }
        // Unterordner namens „Trash“ ohne Metadaten ist ebenfalls nur ein Album
        $entries += $this->jpegPair('Urlaub/Trash', 'sub.jpg', 4, 1_600_000_010);
        // echter Papierkorb und echtes Archiv direkt unter dem Produktordner (ohne Metadaten)
        $entries += $this->jpegPair('Trash', 'real_trash.jpg', 5, 1_600_000_020);
        $entries += $this->jpegPair('Archive', 'real_archive.jpg', 6, 1_600_000_030);
        TakeoutFixture::zip($this->dir . '/a.zip', $entries);
        $this->importAll($user);

        foreach (['in_Bin.jpg', 'in_Papierkorb.jpg', 'in_Archiv.jpg', 'sub.jpg'] as $n) {
            self::assertFalse($this->trashed($user, $n), "$n darf nicht im Papierkorb landen");
            self::assertFalse($this->archived($user, $n), "$n darf nicht archiviert werden");
        }
        self::assertTrue($this->trashed($user, 'real_trash.jpg'));
        self::assertTrue($this->archived($user, 'real_archive.jpg'));
        $titles = array_column($this->db->all('SELECT title FROM albums WHERE user_id = ? ORDER BY title', [$user]), 'title');
        self::assertSame(['Album Archiv', 'Album Bin', 'Album Papierkorb', 'Trash'], $titles);
    }

    /** @return iterable<string, array{bool}> */
    public static function zipOrders(): iterable
    {
        yield 'Papierkorb/Archiv zuerst' => [true];
        yield 'Jahresordner zuerst' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('zipOrders')]
    public function testDuplicateInNormalFolderLiftsTrashAndArchiveRegardlessOfOrder(bool $specialFirst): void
    {
        $user = $this->createUser();
        $special = $this->jpegPair('Papierkorb', 'both_t.jpg', 1, 1_600_000_001, ['trashed' => true])
            + $this->jpegPair('Archive', 'both_a.jpg', 2, 1_600_000_002, ['archived' => true])
            + $this->jpegPair('Papierkorb', 'only_t.jpg', 3, 1_600_000_003, ['trashed' => true])
            + $this->jpegPair('Archive', 'only_a.jpg', 4, 1_600_000_004, ['archived' => true]);
        $normal = $this->jpegPair('Fotos von 2020', 'both_t.jpg', 1, 1_600_000_001)
            + $this->jpegPair('Fotos von 2020', 'both_a.jpg', 2, 1_600_000_002);
        // zweites ZIP: Reihenfolge über die ZIP-Nummern steuern
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', $specialFirst ? $special : $normal);
        TakeoutFixture::zip($this->dir . '/takeout-002.zip', $specialFirst ? $normal : $special);
        $this->importAll($user);

        self::assertFalse($this->trashed($user, 'both_t.jpg'), 'in normalem Ordner vorhanden → nicht im Papierkorb');
        self::assertFalse($this->archived($user, 'both_a.jpg'), 'in normalem Ordner vorhanden → nicht archiviert');
        self::assertTrue($this->trashed($user, 'only_t.jpg'));
        self::assertTrue($this->archived($user, 'only_a.jpg'));
        self::assertSame(4, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));
    }

    public function testTrashStateNotFromThisRunIsKept(): void
    {
        $user = $this->createUser();
        // Medium existiert bereits (z. B. vom Handy) und wurde vom Nutzer in den Papierkorb gelegt
        $bytes = TakeoutFixture::jpeg(1);
        $tmp = $this->c->get(Spool::class)->path('tmp', 'pre-1');
        file_put_contents($tmp, $bytes);
        $this->c->get(IngestService::class)->ingest($user, $tmp, hash('sha256', $bytes, true),
            ['taken_at' => '2020-01-01T00:00:00Z', 'trashed' => true, 'archived' => true],
            ['origin' => 'device', 'original_filename' => 'pre.jpg']);
        TakeoutFixture::zip($this->dir . '/a.zip', $this->jpegPair('Fotos von 2020', 'x.jpg', 1, 1_577_836_800));
        $this->importAll($user);
        $m = $this->mediaByName($user, 'pre.jpg');
        self::assertNotNull($m['trashed_at']);
        self::assertNotNull($m['archived_at']);
    }

    public function testUnreadableZipIsReportedNotMarkedIndexedAndRunNotDone(): void
    {
        $user = $this->createUser();
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', $this->jpegPair('Fotos von 2020', 'good.jpg', 1, 1_577_836_800));
        file_put_contents($this->dir . '/takeout-002.zip', random_bytes(2000)); // kein ZIP
        $id = $this->startRun($user);
        try {
            $this->runner()->run($id);
            self::fail('ImportFailed erwartet: Lauf unvollständig');
        } catch (ImportFailed $e) {
            self::assertStringContainsString('1 Quelle', $e->getMessage());
        }
        $run = $this->db->one('SELECT * FROM import_runs WHERE id = ?', [$id]);
        self::assertSame('failed', $run['state']);
        $stats = json_decode((string) $run['stats'], true);
        self::assertSame(['takeout-001.zip'], $stats['indexed_sources'], 'defektes ZIP gilt nicht als indiziert');
        self::assertSame(1, $stats['errors']);
        self::assertSame(1, $stats['imported'], 'lesbare Daten sind trotzdem importiert');
        self::assertSame([], $this->notes, 'kein „abgeschlossen“ für einen unvollständigen Lauf');
        $problem = $this->db->one("SELECT * FROM import_entries WHERE run_id = ? AND state = 'error'", [$id]);
        self::assertSame('takeout-002.zip', $problem['zip_path']);
        self::assertStringContainsString('Quelle nicht lesbar', \Polder\I18n\Translator::render((string) $problem['message']));
        self::assertSame(1, count((new \Polder\Import\ImportReport($this->db))->problems($id)));

        // defektes ZIP durch ein gültiges ersetzen (Medium + JSON) und fortsetzen: nur dieses ZIP wird erneut gelesen
        TakeoutFixture::zip($this->dir . '/takeout-002.zip', [
            self::P . 'Fotos von 2020/late.jpg' => TakeoutFixture::jpeg(2),
            self::P . 'Fotos von 2020/late.jpg.json' => TakeoutFixture::json('late.jpg', 1_577_900_000),
        ]);
        $this->runner()->run($id);
        $run = $this->db->one('SELECT * FROM import_runs WHERE id = ?', [$id]);
        self::assertSame('done', $run['state']);
        $stats = json_decode((string) $run['stats'], true);
        self::assertSame(2, $stats['imported']);
        self::assertSame(0, $stats['errors']);
        self::assertSame(['takeout-001.zip', 'takeout-002.zip'], $stats['indexed_sources']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND state = 'error'", [$id]));
        $late = $this->mediaByName($user, 'late.jpg');
        self::assertSame('json', $late['taken_at_source']);
        self::assertCount(1, $this->notes);
    }

    public function testJsonFromEarlierSourceMatchesMediaOfLateDeliveredSource(): void
    {
        $user = $this->createUser();
        // ZIP 1 enthält nur das JSON (Waise), ZIP 2 ist zunächst defekt und liefert später das Medium
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', [self::P . 'Fotos von 2020/late.jpg.json' => TakeoutFixture::json('late.jpg', 1_577_900_000)]);
        file_put_contents($this->dir . '/takeout-002.zip', 'kaputt');
        $id = $this->startRun($user);
        try {
            $this->runner()->run($id);
            self::fail('ImportFailed erwartet');
        } catch (ImportFailed) {
        }
        self::assertSame('skipped', $this->db->value("SELECT state FROM import_entries WHERE run_id = ? AND kind = 'json'", [$id]));
        TakeoutFixture::zip($this->dir . '/takeout-002.zip', [self::P . 'Fotos von 2020/late.jpg' => TakeoutFixture::jpeg(2)]);
        $this->runner()->run($id);
        $m = $this->mediaByName($user, 'late.jpg');
        self::assertSame('json', $m['taken_at_source'], 'JSON aus dem früheren ZIP wird dem nachgelieferten Medium zugeordnet');
        self::assertSame('matched', $this->db->value("SELECT state FROM import_entries WHERE run_id = ? AND kind = 'json'", [$id]));
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
    }

    public function testInvalidUtf8FilenamesAreImportedWithConvertedName(): void
    {
        $user = $this->createUser();
        $folder = $this->dir . '/src/Takeout/Google Fotos/Fotos von 2019';
        mkdir($folder, 0777, true);
        $latin1 = "Fr\xFChst\xFCck.jpg";   // „Frühstück.jpg“ in Latin-1, kein gültiges UTF-8
        file_put_contents("$folder/$latin1", TakeoutFixture::jpeg(1));
        file_put_contents("$folder/$latin1.json", TakeoutFixture::json("Fr\u{00FC}hst\u{00FC}ck.jpg", 1_546_300_800));
        $id = $this->importAll($user, $this->dir . '/src');

        $m = $this->mediaByName($user, "Fr\u{00FC}hst\u{00FC}ck.jpg");
        self::assertSame('json', $m['taken_at_source'], 'JSON (ebenfalls Latin-1-Dateiname) wurde zugeordnet');
        $src = $this->db->one('SELECT * FROM media_sources WHERE media_id = ?', [$m['id']]);
        $raw = json_decode((string) $src['raw_json'], true);
        self::assertSame(bin2hex("Takeout/Google Fotos/Fotos von 2019/$latin1"), $raw['_luma']['original_name_hex']);
        self::assertTrue(mb_check_encoding((string) $src['takeout_path'], 'UTF-8'));
        $e = $this->db->one("SELECT * FROM import_entries WHERE run_id = ? AND kind = 'media'", [$id]);
        self::assertSame('imported', $e['state']);
        self::assertStringContainsString('UTF-8', \Polder\I18n\Translator::render((string) $e['message']));
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
    }

    public function testEntryLargerThanDeclaredSizeIsAbortedImmediately(): void
    {
        $user = $this->createUser();
        TakeoutFixture::zip($this->dir . '/a.zip', $this->jpegPair('Fotos von 2020', 'x.jpg', 1, 1_577_836_800) + $this->jpegPair('Fotos von 2020', 'ok.jpg', 2, 1_577_836_900));
        $id = $this->startRun($user);
        $db = $this->db;
        try {
            $this->runner()->run($id, new ImportOptions(shouldStop: fn (): bool => $db->value('SELECT state FROM import_runs WHERE id = ?', [$id]) === 'importing'));
            self::fail('Abbruch vor dem Import erwartet');
        } catch (\Polder\Import\ImportInterrupted) {
        }
        // das Verzeichnis „behauptet“ weniger Bytes, als der Strom tatsächlich liefert
        $db->exec("UPDATE import_entries SET size = 10 WHERE run_id = ? AND basename = 'x.jpg'", [$id]);
        $this->runner()->run($id);

        $e = $db->one("SELECT * FROM import_entries WHERE run_id = ? AND basename = 'x.jpg'", [$id]);
        self::assertSame('error', $e['state']);
        self::assertStringContainsString('größer', (string) $e['message']);
        self::assertSame('imported', $db->value("SELECT state FROM import_entries WHERE run_id = ? AND basename = 'ok.jpg'", [$id]));
        self::assertSame(1, (int) $db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));
        self::assertSame([], glob($this->c->get(Spool::class)->root() . '/tmp/imp-*') ?: []);
    }

    public function testNotificationsContainOnlyNumbersAndRunId(): void
    {
        $user = $this->createUser();
        $secretDir = $this->dir . '/geheimer-urlaub-ordner';
        $id = $this->startRun($user, $secretDir); // existiert nicht → ImportFailed
        $this->c->get(ImportRunHandler::class)->handle(['run_id' => $id]);
        self::assertCount(1, $this->notes);
        [$level, $title, $body] = $this->notes[0];
        self::assertSame(Notifier::WARNING, $level);
        self::assertSame("Lauf $id ist fehlgeschlagen oder unvollständig. Details: bin/polder import:status $id", $body);
        self::assertStringNotContainsString('geheimer', $title . $body);
        self::assertSame('failed', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));

        // unerwarteter Fehler (hier: Tabelle fehlt → PDOException mit SQL-Text): der weitergereichte Text ist neutral
        mkdir($secretDir);
        TakeoutFixture::zip($secretDir . '/a.zip', $this->jpegPair('Fotos von 2020', 'x.jpg', 1, 1_577_836_800));
        $this->db->exec('ALTER TABLE import_entries RENAME TO import_entries_tmp');
        try {
            $this->c->get(ImportRunHandler::class)->handle(['run_id' => $id]);
            self::fail('Ausnahme erwartet');
        } catch (\RuntimeException $e) {
            self::assertSame("Importlauf $id: interner Fehler (Details im Log)", $e->getMessage());
            self::assertStringNotContainsString('import_entries', $e->getMessage());
        } finally {
            $this->db->exec('ALTER TABLE import_entries_tmp RENAME TO import_entries');
        }
    }

    public function testSuccessNotificationHasNoFileNames(): void
    {
        $user = $this->createUser();
        TakeoutFixture::zip($this->dir . '/a.zip', $this->jpegPair('Fotos von 2020', 'streng_geheim.jpg', 1, 1_577_836_800));
        $this->importAll($user);
        self::assertCount(1, $this->notes);
        self::assertMatchesRegularExpression('/^\d+ Datei(en)? importiert, \d+ Duplikat(e)?, \d+ Problem(e)?$/', $this->notes[0][2]);
        self::assertStringNotContainsString('geheim', $this->notes[0][1] . $this->notes[0][2]);
    }
}
