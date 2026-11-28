<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Import\ImportInterrupted;
use Polder\Import\ImportOptions;
use Polder\Import\ImportReport;
use Polder\Import\TakeoutPacker;
use Polder\Import\XzCompressor;
use Polder\Storage\Spool;

/**
 * Takeout-Import der Produktgruppen Drive und „übrige Produkte“ (Konzept Dateien/Backup, Abschnitt 4):
 * Drive → Dateien/Google Drive, übrige → TAR → .tar.xz in Dateien/Google Takeout, Wiederaufnahme, Teilung, Bericht.
 */
final class TakeoutProductsTest extends ImportTestCase
{
    private int $seq = 0;

    protected function tearDown(): void
    {
        putenv('POLDER_LANG');
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('POLDER_LANG=de'); // diese Tests prüfen die deutschen CLI-Ausgaben
        if (!(new XzCompressor(new \Psr\Log\NullLogger()))->available()) {
            self::markTestSkipped('xz ist nicht installiert');
        }
    }

    private function newUser(): int
    {
        return $this->createUser('active', 'p' . (++$this->seq) . '@example.org');
    }

    /** @param list<string>|null $products */
    private function start(int $user, ?array $products = null, ?string $dir = null): string
    {
        return $this->runner()->createRun($user, $dir ?? $this->dir, null, $products);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Hilfen: Dateien lesen
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Alle Knoten eines Nutzers mit Pfad.
     *
     * @return array<string, array<string, mixed>> Pfad → Zeile (kind, sha, size, modified_at, origin, versions)
     */
    private function tree(int $user): array
    {
        $rows = $this->db->all(
            "WITH RECURSIVE t AS (
                SELECT id, name::text AS path FROM file_nodes WHERE owner_id = ? AND parent_id IS NULL AND trashed_at IS NULL
                UNION ALL
                SELECT n.id, t.path || '/' || n.name FROM file_nodes n JOIN t ON n.parent_id = t.id WHERE n.trashed_at IS NULL
             )
             SELECT t.path, n.kind, n.size, n.modified_at, n.origin, encode(v.sha256, 'hex') AS sha,
                    (SELECT count(*) FROM file_versions x WHERE x.node_id = n.id) AS versions
             FROM t JOIN file_nodes n ON n.id = t.id LEFT JOIN file_versions v ON v.id = n.current_version_id
             ORDER BY t.path",
            [$user],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['path']] = $r;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** Inhalt der aktuellen Version (Blob liegt in den Tests noch im Spool). */
    private function content(int $user, string $path): string
    {
        $tree = $this->tree($user);
        self::assertArrayHasKey($path, $tree, "$path fehlt in Dateien");
        $p = $this->db->value(
            "WITH RECURSIVE t AS (
                SELECT id, name::text AS path FROM file_nodes WHERE owner_id = ? AND parent_id IS NULL AND trashed_at IS NULL
                UNION ALL
                SELECT n.id, t.path || '/' || n.name FROM file_nodes n JOIN t ON n.parent_id = t.id WHERE n.trashed_at IS NULL
             )
             SELECT b.spool_path FROM t JOIN file_nodes n ON n.id = t.id JOIN file_versions v ON v.id = n.current_version_id
             JOIN blobs b ON b.id = v.blob_id WHERE t.path = ?",
            [$user, $path],
        );
        self::assertIsString($p);
        return (string) file_get_contents($p);
    }

    /**
     * .tar.xz aus Dateien entpacken (System-tar) und alle Einträge liefern.
     *
     * @return array<string, array{data: string|null, mtime: int}> Pfad → Inhalt (null = Ordner)
     */
    private function untar(int $user, string $path): array
    {
        $dir = POLDER_TEST_TMP . '/untar-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $file = $dir . '.tar.xz';
        file_put_contents($file, $this->content($user, $path));
        $proc = proc_open(['tar', '-xJf', $file, '-C', $dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $err = (string) stream_get_contents($pipes[2]);
        stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($proc), "tar: $err");
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            $out[$rel . ($f->isDir() ? '/' : '')] = ['data' => $f->isDir() ? null : (string) file_get_contents($f->getPathname()), 'mtime' => $f->getMTime()];
        }
        ksort($out);
        TakeoutFixture::rmrf($dir);
        @unlink($file);
        return $out;
    }

    /** @return array<string, mixed> Endzustand der Dateien eines Nutzers (für Vergleiche nach Wiederaufnahme) */
    private function filesSnapshot(int $user, bool $withVersions = true): array
    {
        return array_map(
            // Ordner: Änderungszeit = Anlagezeitpunkt, für den Vergleich ohne Bedeutung
            static fn (array $r): array => [$r['kind'], $r['sha'], $r['size'], $r['kind'] === 'folder' ? null : $r['modified_at'], $r['origin'], $withVersions ? $r['versions'] : null],
            $this->tree($user),
        );
    }

    /** @return array<string, string> Eintrag → Zustand (ohne Fotos) */
    private function entryStates(string $runId): array
    {
        $out = [];
        foreach ($this->db->all("SELECT zip_path, entry_name, state FROM import_entries WHERE run_id = ? AND kind IN ('drive', 'drive_folder', 'takeout') ORDER BY id", [$runId]) as $r) {
            $out[$r['zip_path'] . ':' . $r['entry_name']] = (string) $r['state'];
        }
        return $out;
    }

    private function cli(string ...$argv): string
    {
        $mem = fopen('php://memory', 'w+b');
        self::assertIsResource($mem);
        $this->c->get(Application::class)->run(array_merge(['polder'], $argv), new Output($mem, $mem));
        rewind($mem);
        return (string) stream_get_contents($mem);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Gesamtablauf
    // ---------------------------------------------------------------------------------------------------------

    public function testAllThreeProductGroupsEndToEnd(): void
    {
        $data = TakeoutFixture::products($this->dir);
        $user = $this->newUser();
        $id = $this->start($user);
        $log = [];
        $this->runner()->run($id, new ImportOptions(progress: function (string $l) use (&$log): void {
            $log[] = $l;
        }));
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));

        // Fotos wie bisher
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));

        // Drive → Dateien/Google Drive
        $tree = $this->tree($user);
        $g = 'Google Drive/';
        self::assertSame('folder', $tree['Google Drive']['kind']);
        self::assertSame('google_drive', $tree['Google Drive']['origin']);
        self::assertSame($data['pdf'], $this->content($user, $g . 'Meine Ablage/Belege/Rechnung.pdf'));
        self::assertSame('2020-09-13 12:26:40+00', $tree[$g . 'Meine Ablage/Belege/Rechnung.pdf']['modified_at']);
        self::assertSame(1, (int) $tree[$g . 'Meine Ablage/Belege/Rechnung.pdf']['versions'], 'gleicher Pfad + Inhalt in zwei Teilen: keine zweite Version');
        self::assertSame('google_drive', $tree[$g . 'Meine Ablage/Belege/Rechnung.pdf']['origin']);
        self::assertSame('folder', $tree[$g . 'Meine Ablage/Leer']['kind'], 'leerer Ordner übernommen');
        self::assertSame([], array_filter(array_keys($tree), static fn (string $p): bool => str_starts_with($p, $g . 'Meine Ablage/Leer/')));
        self::assertSame('Notiz vom Laptop', $this->content($user, $g . 'Computer/Mein Laptop/Dokumente/notiz.txt'));
        self::assertSame('2021-01-07 06:13:20+00', $tree[$g . 'Computer/Mein Laptop/Dokumente/notiz.txt']['modified_at']);
        self::assertSame('NFD-Name', $this->content($user, $g . "Meine Ablage/M\u{00FC}ller.txt"), 'NFD → NFC');
        self::assertSame('Bericht groß geschrieben', $this->content($user, $g . 'Meine Ablage/Bericht.docx'));
        self::assertSame('bericht klein geschrieben', $this->content($user, $g . 'Meine Ablage/bericht (2).docx'));
        self::assertSame('Backslash im Namen', $this->content($user, $g . "Meine Ablage/R\u{00FC}ck\u{FF3C}Schritt.txt"));
        $long = array_values(array_filter(array_keys($tree), static fn (string $p): bool => str_starts_with($p, $g . 'Meine Ablage/Sehr langer')));
        self::assertCount(1, $long);
        $longName = substr($long[0], strlen($g . 'Meine Ablage/'));
        self::assertLessThanOrEqual(255, strlen($longName));
        self::assertStringEndsWith('….txt', $longName);
        self::assertTrue(mb_check_encoding($longName, 'UTF-8'));
        self::assertSame('Datei namens Projekt', $this->content($user, $g . 'Meine Ablage/Projekt'));
        self::assertSame('Plan im Ordner Projekt', $this->content($user, $g . 'Meine Ablage/Projekt (2)/plan.txt'));
        self::assertSame('Fassung 2', $this->content($user, $g . 'Meine Ablage/Version.txt'));
        self::assertSame(2, (int) $tree[$g . 'Meine Ablage/Version.txt']['versions'], 'gleicher Pfad, anderer Inhalt: neue Version');

        // Übrige Produkte → Dateien/Google Takeout/<Produkt>.tar.xz
        $t = 'Google Takeout/';
        $archives = array_values(array_filter(array_keys($tree), static fn (string $p): bool => str_starts_with($p, $t)));
        self::assertSame([
            $t . 'Chrome.tar.xz', $t . 'Kalender.tar.xz', $t . 'Mail.tar.xz', $t . 'Sonstiges.tar.xz', $t . 'Takeout.tar.xz', $t . 'YouTube und YouTube Music.tar.xz',
        ], $archives);
        self::assertSame('google_takeout', $tree[$t . 'Mail.tar.xz']['origin']);
        self::assertSame('application/x-xz', $this->db->value("SELECT mime FROM file_nodes WHERE owner_id = ? AND name = 'Mail.tar.xz'", [$user]));
        $mail = $this->untar($user, $t . 'Mail.tar.xz');
        self::assertSame(['Mail/', 'Mail/Alle Mails.mbox', 'Mail/Leerer Ordner/', 'Mail/Teil2.mbox'], array_keys($mail));
        self::assertSame($data['mbox1'], $mail['Mail/Alle Mails.mbox']['data']);
        self::assertSame(1_630_000_000, $mail['Mail/Alle Mails.mbox']['mtime'], 'mtime im TAR erhalten');
        self::assertSame($data['mbox2'], $mail['Mail/Teil2.mbox']['data']);
        $cal = $this->untar($user, $t . 'Kalender.tar.xz');
        self::assertSame("BEGIN:VCALENDAR\nVERSION:1\n", $cal['Kalender/Privat.ics']['data']);
        self::assertSame("BEGIN:VCALENDAR\nVERSION:2\n", $cal['Kalender/Privat (2).ics']['data'], 'gleicher Pfad, anderer Inhalt: Ausweichname');
        self::assertSame(['archive_browser.html'], array_keys($this->untar($user, $t . 'Takeout.tar.xz')), 'gleicher Inhalt nur einmal');
        self::assertSame('außerhalb von Takeout', $this->untar($user, $t . 'Sonstiges.tar.xz')['Unerwartet/liesmich.txt']['data']);
        self::assertSame($data['clip'], $this->untar($user, $t . 'YouTube und YouTube Music.tar.xz')['YouTube und YouTube Music/Videos/clip.mp4']['data']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM media WHERE user_id = ? AND file_ext = 'mp4'", [$user]), 'Video eines anderen Produkts ist kein Foto-Import');
        self::assertSame('2021-12-20 11:33:20+00', $tree[$t . 'Kalender.tar.xz']['modified_at'], 'Änderungszeit = jüngster Eintrag');

        // Zustände, Arbeitsfläche, Speicher-Jobs
        $states = $this->entryStates($id);
        self::assertSame('duplicate', $states['takeout-20250101T000000Z-002.zip:Takeout/Drive/Meine Ablage/Belege/Rechnung.pdf']);
        self::assertSame('imported', $states['takeout-20250101T000000Z-002.zip:Takeout/Drive/Meine Ablage/Version.txt']);
        self::assertSame('duplicate', $states['takeout-20250101T000000Z-002.zip:Takeout/archive_browser.html']);
        self::assertSame([], array_filter($states, static fn (string $s): bool => !in_array($s, ['imported', 'duplicate'], true)));
        self::assertDirectoryDoesNotExist($this->dir . '/.luma-staging', 'Arbeitsfläche aufgeräumt');
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_packs WHERE run_id = ? AND state <> 'imported'", [$id]));
        self::assertGreaterThan(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'storage.store'"));
        self::assertSame([], glob($this->c->get(Spool::class)->root() . '/tmp/*') ?: [], 'keine Arbeitsdateien im Spool');
        self::assertNotEmpty(array_filter($log, static fn (string $l): bool => str_contains($l, 'xz')), 'xz-Fortschritt im Log');
        // Videos (schon komprimiert): schnelles xz -0; Mail: xz -9
        $xzStart = array_values(array_filter($log, static fn (string $l): bool => str_contains($l, 'xz läuft')));
        self::assertCount(1, array_filter($xzStart, static fn (string $l): bool => str_contains($l, 'YouTube und YouTube Music.tar.xz') && str_contains($l, 'xz -0')));
        self::assertCount(1, array_filter($xzStart, static fn (string $l): bool => str_contains($l, 'xz -0')));

        // Bericht
        $report = new ImportReport($this->db);
        $groups = $report->groupStats($id);
        self::assertSame(1, $groups['photos']['entries']);
        self::assertSame(13, $groups['drive']['entries']);
        self::assertSame(13, $groups['drive']['done']);
        self::assertSame(10, $groups['other']['entries']);
        self::assertSame(6, $groups['other']['parts_done']);
        // Solange die Dateien nur im Spool liegen, dürfen die ZIPs nicht gelöscht werden
        $c = $report->completion($id);
        self::assertFalse($c['complete']);
        self::assertCount(1, $c['missing']);
        self::assertStringContainsString('noch nicht geprüft auf der Storage Box', $c['missing'][0]);
        self::assertStringContainsString('ZIP-Dateien NICHT löschen', $this->cli('import:status', $id));
        self::assertGreaterThan(0, $this->storeAll());
        self::assertSame(['complete' => true, 'missing' => [], 'notes' => []], $report->completion($id));
        // ein laufender Handy-Upload (kein Takeout) hält den Bericht nicht auf
        $this->db->exec(
            "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path) VALUES (gen_random_uuid(), ?, 'handy-1', 'original', 10, 'spooled', '/x')",
            [$user],
        );
        self::assertTrue($report->completion($id)['complete']);
        $notes = array_column(array_filter($report->problems($id), static fn (array $p): bool => $p['category'] === ImportReport::CAT_NOTE), 'reason');
        self::assertNotEmpty(array_filter($notes, static fn (string $n): bool => str_contains($n, "R\u{00FC}ck\u{FF3C}Schritt.txt")), 'Bereinigung im Bericht');
        self::assertNotEmpty(array_filter($notes, static fn (string $n): bool => str_contains($n, 'bericht (2).docx')));
        self::assertNotEmpty(array_filter($notes, static fn (string $n): bool => str_contains($n, 'Privat (2).ics')));
        self::assertNotEmpty(array_filter($notes, static fn (string $n): bool => str_contains($n, 'neue Version')));
        self::assertSame('Takeout-Import abgeschlossen', $this->notes[0][1]);
        self::assertStringContainsString('Google Drive: 13 Einträge; Google Takeout: 5 Archiv(e)', $this->notes[0][2]);

        $status = $this->cli('import:status', $id);
        self::assertStringContainsString('Google Drive', $status);
        self::assertStringContainsString('Übrige Produkte', $status);
        self::assertStringContainsString(\Polder\I18n\Translator::t(ImportReport::ZIPS_DELETABLE), $status);
        $rep = $this->cli('import:report', $id);
        self::assertStringContainsString('Mail.tar.xz', $rep);
        self::assertStringContainsString(\Polder\I18n\Translator::t(ImportReport::ZIPS_DELETABLE), $rep);

        // derselbe Export noch einmal (neuer Lauf): keine neuen Dateien, gleiche Inhalte. (Pfade, die im Export
        // mehrfach mit verschiedenem Inhalt vorkommen, bekommen dabei erneut Versionen – wie im Konzept vorgesehen.)
        $before = $this->filesSnapshot($user, false);
        $id2 = $this->start($user);
        $this->runner()->run($id2);
        self::assertEquals($before, $this->filesSnapshot($user, false));
        self::assertSame(1, (int) $this->tree($user)['Google Takeout/Mail.tar.xz']['versions']);
    }

    public function testOnlyPhotosSelectedLeavesOtherGroupsAndSaysSo(): void
    {
        TakeoutFixture::products($this->dir);
        $user = $this->newUser();
        $id = $this->start($user, ['photos']);
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_nodes WHERE owner_id = ?', [$user]));
        self::assertDirectoryDoesNotExist($this->dir . '/.luma-staging');
        $c = (new ImportReport($this->db))->completion($id);
        self::assertFalse($c['complete']);
        self::assertCount(3, $c['missing']);
        self::assertStringContainsString('Google Drive: nicht ausgewählt – 12 Einträge', $c['missing'][0]);
        self::assertStringContainsString('Übrige Produkte: nicht ausgewählt – 9 Einträge', $c['missing'][1]);
        self::assertStringContainsString('1 Datei(en) aus dem Takeout noch nicht geprüft auf der Storage Box', $c['missing'][2]);
        $status = $this->cli('import:status', $id);
        self::assertStringContainsString('ZIP-Dateien NICHT löschen', $status);
        self::assertStringContainsString('nicht ausgewählt', $status);
        // Statistik der Fotos unverändert
        self::assertSame(0, (new ImportReport($this->db))->computeStats($id)['errors']);
    }

    /**
     * Dateien im Fotos-Ordner, die weder Medien noch JSON-Begleiter sind, gingen bisher nur als „übersprungen“ in den
     * Bericht – nach dem Löschen der ZIPs wären sie verloren. Mit den übrigen Produkten werden sie archiviert.
     */
    public function testNonMediaFilesInPhotosFolderAreArchivedNotDropped(): void
    {
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', [
            'Takeout/Google Fotos/Fotos von 2020/A.jpg' => TakeoutFixture::jpeg(31),
            'Takeout/Google Fotos/Fotos von 2020/A.jpg.json' => TakeoutFixture::json('A.jpg', 1_590_000_000),
            'Takeout/Google Fotos/Fotos von 2020/scan.pdf' => 'PDF im Fotos-Ordner',
            'Takeout/Google Fotos/print-subscriptions.json' => '{"subscriptions": []}',
            'Takeout/Google Fotos/Geteilte Alben/shared_album_comments.json' => '{"comments": ["schön"]}',
            'Takeout/Archiv_browser.html' => '<html>Übersicht</html>',
        ]);
        $user = $this->newUser();
        $id = $this->start($user);
        $this->runner()->run($id);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));
        $files = $this->untar($user, 'Google Takeout/Google Fotos.tar.xz');
        self::assertSame([
            'Google Fotos/Fotos von 2020/scan.pdf', 'Google Fotos/Geteilte Alben/shared_album_comments.json', 'Google Fotos/print-subscriptions.json',
        ], array_keys(array_filter($files, static fn (array $f): bool => $f['data'] !== null)), 'nur die Nicht-Medien, Fotos und ihre JSON-Dateien nicht doppelt');
        self::assertSame('PDF im Fotos-Ordner', $files['Google Fotos/Fotos von 2020/scan.pdf']['data']);
        self::assertSame(['Archiv_browser.html'], array_keys($this->untar($user, 'Google Takeout/Takeout.tar.xz')));
        self::assertSame(0, (new ImportReport($this->db))->computeStats($id)['skipped']);
        $this->storeAll();
        self::assertTrue((new ImportReport($this->db))->completion($id)['complete']);

        // nur Fotos gewählt: Verhalten wie bisher (übersprungen, im Bericht)
        $user2 = $this->newUser();
        $id2 = $this->start($user2, ['photos']);
        $this->runner()->run($id2);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user2]));
        self::assertSame(1, (new ImportReport($this->db))->computeStats($id2)['skipped']);
        $row = $this->db->one("SELECT state, message FROM import_entries WHERE run_id = ? AND basename = 'scan.pdf'", [$id2]) ?? [];
        // in der DB steht ein Marker (Schlüssel + Parameter), dargestellt in der Sprache des Empfängers
        self::assertSame('import.msg.type_unsupported?{"ext":"pdf"}', $row['message']);
        self::assertSame(['skipped', 'Dateityp nicht unterstützt (.pdf)'], [$row['state'], \Polder\I18n\Translator::render((string) $row['message'])]);
    }

    /**
     * ZIP-Dateien, die erst nach dem Indizieren in die Quelle kommen (Kopieren auf die Freigabe noch nicht fertig), hat der
     * Lauf nie gesehen: der Bericht darf die ZIPs dann nicht für löschbar erklären, --resume übernimmt sie.
     */
    public function testZipAddedAfterRunIsReportedAndResumed(): void
    {
        TakeoutFixture::products($this->dir);
        $late = $this->dir . '/takeout-20250101T000000Z-002.zip';
        $away = POLDER_TEST_TMP . '/spaeter-' . bin2hex(random_bytes(4)) . '.zip';
        rename($late, $away);
        $user = $this->newUser();
        $id = $this->start($user);
        $this->runner()->run($id);
        $this->storeAll();
        $report = new ImportReport($this->db);
        self::assertSame([], $report->completion($id)['missing']);

        rename($away, $late);
        $c = $report->completion($id);
        self::assertFalse($c['complete']);
        self::assertSame(['1 Quelle(n) noch nicht gelesen, z. B. takeout-20250101T000000Z-002.zip (nach dem Start hinzugekommen? fortsetzen: import:takeout --resume)'], $c['missing']);
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]), 'ohne --resume unverändert');

        $out = $this->cli('import:takeout', "--resume=$id", '--foreground');
        self::assertStringContainsString('1 noch nicht gelesene Quelle(n) (ZIP-Dateien) werden übernommen', $out);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertSame('bericht klein geschrieben', $this->content($user, 'Google Drive/Meine Ablage/bericht (2).docx'));
        self::assertSame('Fassung 2', $this->content($user, 'Google Drive/Meine Ablage/Version.txt'));
        self::assertArrayHasKey('Mail/Teil2.mbox', $this->untar($user, 'Google Takeout/Mail Teil 2.tar.xz'));
        $this->storeAll();
        self::assertTrue($report->completion($id)['complete']);

        // Quelle nicht mehr eingebunden: Bericht bleibt „fertig“, mit Hinweis
        TakeoutFixture::rmrf($this->dir);
        self::assertSame(['complete' => true, 'missing' => [], 'notes' => ['Import-Quelle nicht erreichbar – nicht geprüft, ob alle ZIP-Dateien gelesen wurden']], $report->completion($id));
        mkdir($this->dir);
    }

    /**
     * Neustart ohne eingebundene Freigabe: /mnt/import ist dann ein leeres Verzeichnis, der Job läuft automatisch weiter.
     * Der Lauf muss anhalten – nicht jede Datei als Fehler vermerken, die Arbeitsfläche verwerfen oder ungelesene ZIPs übergehen.
     */
    public function testUnmountedSourceStopsRunInsteadOfMarkingEverythingAsError(): void
    {
        TakeoutFixture::products($this->dir);
        $refUser = $this->newUser();
        $this->runner()->run($this->start($refUser));
        $ref = $this->filesSnapshot($refUser);

        $u = $this->newUser();
        $id = $this->start($u);
        $n = 0;
        try {
            $this->runner()->run($id, new ImportOptions(shouldStop: function () use (&$n): bool {
                return ++$n > 12; // mitten in Drive bzw. beim Füllen der Arbeitsfläche
            }));
            self::fail('Abbruch erwartet');
        } catch (ImportInterrupted) {
        }
        $before = $this->entryStates($id);
        $mounted = $this->dir . '-eingebunden';
        rename($this->dir, $mounted);
        mkdir($this->dir); // leerer Einhängepunkt
        foreach ([1, 2] as $attempt) {
            try {
                $this->runner()->run($id);
                self::fail('ImportFailed erwartet');
            } catch (\Polder\Import\ImportFailed $e) {
                self::assertStringContainsString('Freigabe nicht eingebunden?', $e->getMessage());
            }
            self::assertSame($before, $this->entryStates($id), "Versuch $attempt: kein Eintrag verändert");
            self::assertSame('failed', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        }
        rmdir($this->dir);
        rename($mounted, $this->dir);
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertEquals($ref, $this->filesSnapshot($u));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND state = 'error' AND kind <> 'media'", [$id]));
    }

    /**
     * Freigabe fällt mitten im Lauf weg (NAS-Neustart): nicht jede weitere Datei als Fehler vermerken, sondern anhalten;
     * nach dem Wiedereinbinden setzt --resume fort, Ergebnis wie ohne Ausfall.
     */
    public function testSourceVanishingMidRunStopsWithoutMarkingErrors(): void
    {
        TakeoutFixture::products($this->dir);
        $refUser = $this->newUser();
        $this->runner()->run($this->start($refUser));
        $ref = $this->filesSnapshot($refUser);

        $mounted = $this->dir . '-eingebunden';
        $vanish = function (int $after) use ($mounted): ImportOptions {
            $n = 0;
            return new ImportOptions(afterEntry: function () use (&$n, $after, $mounted): void {
                if (++$n === $after) {
                    rename($this->dir, $mounted);
                    mkdir($this->dir);
                }
            });
        };
        $restore = function () use ($mounted): void {
            rmdir($this->dir);
            rename($mounted, $this->dir);
        };
        // (1) alle Gruppen, Ausfall mitten in Drive (bereits offene ZIPs lesen lokal weiter, das nächste scheitert)
        $u = $this->newUser();
        $id = $this->start($u);
        // (2) nur übrige Produkte, Ausfall beim Füllen der Arbeitsfläche
        $u2 = $this->newUser();
        $id2 = $this->start($u2, ['other']);
        foreach ([[$id, 3], [$id2, 1]] as [$run, $after]) {
            try {
                $this->runner()->run($run, $vanish($after));
                self::fail('ImportFailed erwartet');
            } catch (\Polder\Import\ImportFailed $e) {
                // Quelle oder (auf derselben Freigabe) Arbeitsfläche – beides hält den Lauf an
                self::assertMatchesRegularExpression('/Import-Quelle nicht mehr erreichbar|Arbeitsfläche/', $e->getMessage());
            }
            self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND state = 'error'", [$run]), 'keine Fehler verbucht');
            $restore();
            $this->runner()->run($run);
            self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$run]));
        }
        self::assertEquals($ref, $this->filesSnapshot($u));
        self::assertSame(['Mail/', 'Mail/Alle Mails.mbox', 'Mail/Leerer Ordner/', 'Mail/Teil2.mbox'], array_keys($this->untar($u2, 'Google Takeout/Mail.tar.xz')));
    }

    public function testEmptySourceDirectoryFailsRun(): void
    {
        $user = $this->newUser();
        $id = $this->start($user);
        $this->expectException(\Polder\Import\ImportFailed::class);
        $this->expectExceptionMessage('Keine ZIP-Dateien im Importverzeichnis');
        $this->runner()->run($id);
    }

    public function testDriveOnlyFromUnpackedFolderWithEmptyDirsAndStagingIgnored(): void
    {
        $root = $this->dir . '/entpackt';
        mkdir("$root/Takeout/Drive/Ordner/Unterordner", 0777, true);
        mkdir("$root/Takeout/Drive/Leer", 0777, true);
        file_put_contents("$root/Takeout/Drive/Ordner/Unterordner/a.txt", 'A');
        file_put_contents("$root/Takeout/Drive/Ordner/Steuer\x01zeichen.txt", 'S');
        touch("$root/Takeout/Drive/Ordner/Unterordner/a.txt", 1_500_000_000);
        // Reste einer Arbeitsfläche dürfen nie als Quelle gelesen werden
        mkdir("$root/.luma-staging/alt", 0777, true);
        file_put_contents("$root/.luma-staging/alt/Mail.1.tar", 'kein Takeout');
        $user = $this->newUser();
        $id = $this->start($user, ['drive'], $root);
        $this->runner()->run($id);
        $tree = $this->tree($user);
        self::assertSame([
            'Google Drive', 'Google Drive/Leer', 'Google Drive/Ordner', 'Google Drive/Ordner/Steuer_zeichen.txt', 'Google Drive/Ordner/Unterordner', 'Google Drive/Ordner/Unterordner/a.txt',
        ], array_keys($tree));
        self::assertSame('S', $this->content($user, 'Google Drive/Ordner/Steuer_zeichen.txt'));
        self::assertSame('2017-07-14 02:40:00+00', $tree['Google Drive/Ordner/Unterordner/a.txt']['modified_at']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND entry_name LIKE '%polder-staging%'", [$id]));
        $this->storeAll();
        self::assertTrue((new ImportReport($this->db))->completion($id)['complete']);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Wiederaufnahme
    // ---------------------------------------------------------------------------------------------------------

    public function testDriveAbortAfterEveryEntryThenResume(): void
    {
        TakeoutFixture::products($this->dir);
        $refUser = $this->newUser();
        $refRun = $this->start($refUser, ['drive']);
        $this->runner()->run($refRun);
        $ref = $this->filesSnapshot($refUser);
        $refStates = $this->entryStates($refRun);
        $total = count($refStates);
        self::assertSame(13, $total);

        for ($n = 1; $n < $total; $n++) {
            $u = $this->newUser();
            $id = $this->start($u, ['drive']);
            $count = 0;
            try {
                $this->runner()->run($id, new ImportOptions(afterEntry: function () use (&$count, $n): void {
                    if (++$count === $n) {
                        throw new ImportInterrupted("Abbruch nach $n Einträgen");
                    }
                }));
                self::fail("Abbruch nach $n erwartet");
            } catch (ImportInterrupted) {
            }
            self::assertSame($n, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind IN ('drive', 'drive_folder') AND state <> 'indexed'", [$id]));
            $this->runner()->run($id);
            self::assertEquals($ref, $this->filesSnapshot($u), "Dateien nach Abbruch bei Eintrag $n weichen ab");
            self::assertSame(array_values($refStates), array_values($this->entryStates($id)), "Zustände nach Abbruch bei Eintrag $n");
        }

        // Absturz direkt nach importFile, vor dem Statusvermerk: nichts doppelt, gleicher Endzustand
        for ($n = 1; $n <= 12; $n++) {
            $u = $this->newUser();
            $id = $this->start($u, ['drive']);
            $count = 0;
            try {
                $this->runner()->run($id, new ImportOptions(afterIngest: function () use (&$count, $n): void {
                    if (++$count === $n) {
                        throw new ImportInterrupted("Absturz nach importFile $n");
                    }
                }));
                self::fail("Abbruch nach importFile $n erwartet");
            } catch (ImportInterrupted) {
            }
            $this->runner()->run($id);
            self::assertEquals($ref, $this->filesSnapshot($u), "Dateien nach Absturz bei importFile $n weichen ab");
            self::assertSame(array_values($refStates), array_values($this->entryStates($id)), "Zustände nach Absturz bei importFile $n");
        }
        self::assertSame([], glob($this->c->get(Spool::class)->root() . '/tmp/*') ?: []);
    }

    /** Abbruch beim Füllen der TARs – hart (ohne Verbuchen, angefangener Eintrag im TAR) und sanft (Stopp-Signal). */
    public function testStagingAbortTruncatesTarAndResumesIdentically(): void
    {
        TakeoutFixture::products($this->dir);
        $refUser = $this->newUser();
        $this->runner()->run($this->start($refUser, ['other']));
        $ref = $this->filesSnapshot($refUser);
        self::assertCount(7, $ref); // Ordner + 6 Archive

        foreach ([true, false] as $hard) {
            for ($n = 1; $n <= 10; $n++) {
                $u = $this->newUser();
                $id = $this->start($u, ['other']);
                $count = 0;
                $stop = false;
                try {
                    $this->runner()->run($id, new ImportOptions(
                        afterEntry: function () use (&$count, &$stop, $n, $hard): void {
                            if (++$count === $n) {
                                if ($hard) {
                                    throw new ImportInterrupted('harter Abbruch');
                                }
                                $stop = true;
                            }
                        },
                        shouldStop: function () use (&$stop): bool {
                            return $stop;
                        },
                    ));
                    self::fail("Abbruch nach $n erwartet");
                } catch (ImportInterrupted) {
                }
                $staging = TakeoutPacker::stagingDir($this->db->one('SELECT * FROM import_runs WHERE id = ?', [$id]) ?? []);
                $tars = glob($staging . '/*.tar') ?: [];
                if (!$hard && $n < 10) {
                    // sanft: TAR-Länge = verbuchter Stand
                    $confirmed = (int) $this->db->value('SELECT coalesce(sum(tar_bytes), 0) FROM import_packs WHERE run_id = ?', [$id]);
                    $sizes = array_sum(array_map('filesize', $tars));
                    self::assertSame($confirmed, $sizes, "n=$n");
                    self::assertGreaterThan(0, $confirmed);
                }
                // angefangenen Eintrag simulieren: Müll am Ende jedes TARs
                foreach ($tars as $tar) {
                    file_put_contents($tar, random_bytes(700), FILE_APPEND);
                }
                $this->runner()->run($id);
                self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
                self::assertEquals($ref, $this->filesSnapshot($u), ($hard ? 'hart' : 'sanft') . ", Abbruch nach $n Einträgen");
                self::assertDirectoryDoesNotExist($staging);
            }
        }
    }

    public function testLostStagingDirIsRebuiltAndPackInterruptResumes(): void
    {
        TakeoutFixture::products($this->dir);
        $refUser = $this->newUser();
        $this->runner()->run($this->start($refUser, ['other']));
        $ref = $this->filesSnapshot($refUser);

        // Arbeitsfläche nach dem Füllen verloren (z. B. Freigabe neu eingebunden): Einträge werden erneut gelesen
        $u = $this->newUser();
        $id = $this->start($u, ['other']);
        $stop = false;
        try {
            $this->runner()->run($id, new ImportOptions(shouldStop: function () use (&$stop, $id): bool {
                return $stop || ($stop = $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]) === 'packing');
            }));
            self::fail('Abbruch beim Packen erwartet');
        } catch (ImportInterrupted) {
        }
        self::assertSame('packing', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        $staging = TakeoutPacker::stagingDir($this->db->one('SELECT * FROM import_runs WHERE id = ?', [$id]) ?? []);
        self::assertNotEmpty(glob($staging . '/*.tar') ?: []);
        TakeoutFixture::rmrf($staging);
        // ganze Arbeitsfläche weg: wie eine nicht eingebundene Freigabe – anhalten statt alles neu zu lesen
        try {
            $this->runner()->run($id);
            self::fail('ImportFailed erwartet');
        } catch (\Polder\Import\ImportFailed $e) {
            self::assertStringContainsString('fehlt (Freigabe nicht eingebunden?)', $e->getMessage());
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'takeout' AND state = 'indexed'", [$id]), 'nichts zurückgesetzt');
        // wirklich verloren: leer anlegen, dann wird neu gelesen
        mkdir($staging, 0777, true);
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertEquals($ref, $this->filesSnapshot($u));

        // Abbruch zwischen zwei Teilen: übernommene Teile bleiben, der Rest folgt, nichts doppelt
        $u2 = $this->newUser();
        $id2 = $this->start($u2, ['other']);
        $stop = false;
        try {
            $this->runner()->run($id2, new ImportOptions(shouldStop: function () use (&$stop, $id2): bool {
                return $stop || ($stop = (int) $this->db->value("SELECT count(*) FROM import_packs WHERE run_id = ? AND state = 'imported'", [$id2]) >= 2);
            }));
            self::fail('Abbruch beim Packen erwartet');
        } catch (ImportInterrupted) {
        }
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM import_packs WHERE run_id = ? AND state = 'imported'", [$id2]));
        $open = array_filter((new ImportReport($this->db))->completion($id2)['missing'], static fn (string $m): bool => str_starts_with($m, 'Übrige Produkte'));
        self::assertSame([
            'Übrige Produkte: 6 Einträge noch offen',
            'Übrige Produkte: 4 von 6 Archiv-Teilen noch nicht in „Dateien/Google Takeout“',
        ], array_values($open));
        $this->runner()->run($id2);
        self::assertEquals($ref, $this->filesSnapshot($u2));
        $c = (new ImportReport($this->db))->completion($id2);
        // nur Fotos und Drive fehlen (nicht ausgewählt) – die übrigen Produkte sind vollständig
        self::assertFalse($c['complete']);
        self::assertSame([], array_filter($c['missing'], static fn (string $m): bool => str_starts_with($m, 'Übrige Produkte') || str_starts_with($m, 'Lauf')));
    }

    /** Absturz nach der Übernahme eines gepackten Teils, vor dem Vermerk: kein zweites xz, keine zweite Version. */
    public function testPackCrashAfterImportDoesNotRecompress(): void
    {
        TakeoutFixture::products($this->dir);
        $refUser = $this->newUser();
        $this->runner()->run($this->start($refUser, ['other']));
        $ref = $this->filesSnapshot($refUser);

        $u = $this->newUser();
        $id = $this->start($u, ['other']);
        try {
            $this->runner()->run($id, new ImportOptions(afterIngest: function (array $p): void {
                throw new ImportInterrupted('Absturz nach Übernahme von ' . $p['product']);
            }));
            self::fail('Abbruch erwartet');
        } catch (ImportInterrupted) {
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_packs WHERE run_id = ? AND state = 'imported'", [$id]));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM file_nodes WHERE owner_id = ? AND name LIKE '%.tar.xz'", [$u]));
        $log = [];
        $this->runner()->run($id, new ImportOptions(progress: function (string $l) use (&$log): void {
            $log[] = $l;
        }));
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertCount(1, array_filter($log, static fn (string $l): bool => str_contains($l, '(bereits übernommen)')));
        self::assertCount(5, array_filter($log, static fn (string $l): bool => str_contains($l, 'xz läuft')), 'nur die übrigen 5 Teile werden komprimiert');
        self::assertEquals($ref, $this->filesSnapshot($u), 'gleiche Dateien, je eine Version');
        self::assertDirectoryDoesNotExist(TakeoutPacker::stagingDir($this->db->one('SELECT * FROM import_runs WHERE id = ?', [$id]) ?? []));
    }

    /** Defekte Einträge (CRC) in Drive und übrigen Produkten: Lauf endet, Bericht nennt sie, --resume versucht sie erneut. */
    public function testDefectiveEntriesAreReportedAndRetriedAfterDone(): void
    {
        $drive = random_bytes(5000);
        $mbox = random_bytes(6000);
        $entries = [
            'Takeout/Drive/Meine Ablage/ok.txt' => 'gut',
            'Takeout/Drive/Meine Ablage/defekt.bin' => $drive,
            'Takeout/Mail/gut.mbox' => 'From a@example.org',
            'Takeout/Mail/defekt.mbox' => $mbox,
        ];
        $zip = $this->dir . '/takeout-001.zip';
        TakeoutFixture::zip($zip, $entries);
        TakeoutFixture::corrupt($zip, $drive);
        TakeoutFixture::corrupt($zip, $mbox);
        $user = $this->newUser();
        $id = $this->start($user, ['drive', 'other']);
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        $tree = $this->tree($user);
        self::assertArrayHasKey('Google Drive/Meine Ablage/ok.txt', $tree);
        self::assertArrayNotHasKey('Google Drive/Meine Ablage/defekt.bin', $tree);
        self::assertSame(['Mail/', 'Mail/gut.mbox'], array_keys($this->untar($user, 'Google Takeout/Mail.tar.xz')), 'defekter Eintrag nicht im Archiv');
        $report = new ImportReport($this->db);
        $c = $report->completion($id);
        self::assertFalse($c['complete']);
        self::assertContains('Google Drive: 1 Fehler (Bericht: import:report, erneut versuchen: import:takeout --resume)', $c['missing']);
        self::assertContains('Übrige Produkte: 1 Fehler (Bericht: import:report, erneut versuchen: import:takeout --resume)', $c['missing']);
        $errors = array_filter($report->problems($id), static fn (array $p): bool => $p['category'] === ImportReport::CAT_ERROR);
        self::assertSame(['Takeout/Drive/Meine Ablage/defekt.bin', 'Takeout/Mail/defekt.mbox'], array_column($errors, 'entry'));
        self::assertStringContainsString('CRC', implode(' ', array_column($errors, 'reason')));
        self::assertStringContainsString('ZIP-Dateien NICHT löschen', $this->cli('import:report', $id));

        // Ohne Fehler-Wiederholung bleibt ein abgeschlossener Lauf abgeschlossen
        $this->runner()->run($id);
        self::assertArrayNotHasKey('Google Drive/Meine Ablage/defekt.bin', $this->tree($user));

        // Export erneut heruntergeladen (gleiche Namen, jetzt heil): --resume übernimmt die fehlenden Einträge
        TakeoutFixture::zip($zip, $entries);
        $out = $this->cli('import:takeout', "--resume=$id", '--foreground');
        self::assertStringContainsString('2 fehlerhafte Einträge (Drive/übrige Produkte) werden erneut versucht', $out);
        self::assertStringContainsString('noch nicht geprüft auf der Storage Box', $out, 'neue Dateien liegen noch im Spool');
        self::assertStringNotContainsString(\Polder\I18n\Translator::t(ImportReport::ZIPS_DELETABLE), $out);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertSame($drive, $this->content($user, 'Google Drive/Meine Ablage/defekt.bin'));
        $tree = $this->tree($user);
        self::assertSame(['Google Takeout/Mail Teil 2.tar.xz', 'Google Takeout/Mail.tar.xz'], array_values(array_filter(
            array_keys($tree),
            static fn (string $p): bool => str_starts_with($p, 'Google Takeout/'),
        )));
        self::assertSame($mbox, $this->untar($user, 'Google Takeout/Mail Teil 2.tar.xz')['Mail/defekt.mbox']['data']);
        $this->storeAll();
        self::assertTrue($report->completion($id)['complete']);
        self::assertStringContainsString(\Polder\I18n\Translator::t(ImportReport::ZIPS_DELETABLE), $this->cli('import:report', $id));
    }

    public function testCliOptionsForProductsAndStaging(): void
    {
        TakeoutFixture::products($this->dir);
        $user = $this->newUser();
        self::assertStringContainsString('Unbekannte Produktgruppe: fotos', $this->cli('import:takeout', "--user=$user", '--products=fotos', $this->dir));
        self::assertStringContainsString('absoluten Pfad', $this->cli('import:takeout', "--user=$user", '--staging-dir=relativ', $this->dir));
        self::assertStringContainsString('nicht innerhalb der Quelle', $this->cli('import:takeout', "--user=$user", "--staging-dir={$this->dir}/arbeit", $this->dir));
        self::assertStringContainsString('größer als 0', $this->cli('import:takeout', "--user=$user", '--part-gb=0', $this->dir));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM import_runs WHERE user_id = ?', [$user]));

        $staging = POLDER_TEST_TMP . '/arbeitsflaeche-' . bin2hex(random_bytes(3));
        $out = $this->cli('import:takeout', "--user=$user", '--products=other,drive', "--staging-dir=$staging/", '--part-gb=0.5', $this->dir);
        self::assertSame(1, preg_match('/Importlauf angelegt: ([0-9a-f-]{36}) \(Produktgruppen: drive, other\)/', $out, $m), $out);
        $run = $this->db->one('SELECT products, staging_dir, stats FROM import_runs WHERE id = ?', [$m[1]]);
        self::assertNotNull($run);
        self::assertSame('{drive,other}', $run['products']);
        self::assertSame($staging, $run['staging_dir']);
        self::assertSame(0.5, json_decode((string) $run['stats'], true)['options']['part_gb']);
        self::assertStringContainsString('gilt nur beim Anlegen', $this->cli('import:takeout', "--resume={$m[1]}", '--products=photos'));

        // ohne „other“ keine Arbeitsfläche
        $out = $this->cli('import:takeout', "--user=$user", '--products=photos', $this->dir);
        self::assertSame(1, preg_match('/Importlauf angelegt: ([0-9a-f-]{36})/', $out, $m), $out);
        self::assertNull($this->db->value('SELECT staging_dir FROM import_runs WHERE id = ?', [$m[1]]));
        self::assertStringNotContainsString('WARNUNG: Im Importverzeichnis', $out);

        // halb kopierter Download neben den ZIPs: Warnung beim Anlegen
        file_put_contents($this->dir . '/takeout-20250101T000000Z-003.zip.crdownload', 'halb');
        $out = $this->cli('import:takeout', "--user=$user", '--products=photos', $this->dir);
        self::assertStringContainsString('WARNUNG: Im Importverzeichnis liegen neben den ZIP-Dateien 1 weitere Datei(en), z. B. takeout-20250101T000000Z-003.zip.crdownload', $out);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Teilung großer Produkte
    // ---------------------------------------------------------------------------------------------------------

    public function testLargeProductIsSplitAtEntryBoundaries(): void
    {
        $entries = [];
        $want = [];
        foreach (['m1', 'm2', 'gross', 'm3', 'm4'] as $i => $name) {
            $data = $name === 'gross' ? random_bytes(10_000) : str_repeat(chr(65 + $i), 1500);
            $entries["Takeout/Mail/$name.mbox"] = ['data' => $data, 'mtime' => 1_650_000_000 + 2 * $i];
            $want["Mail/$name.mbox"] = $data;
        }
        $entries['Takeout/Kalender/k.ics'] = 'BEGIN:VCALENDAR';
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', $entries);
        $user = $this->newUser();
        $limit = 6200;
        $id = $this->start($user, ['other']);
        $this->runner()->run($id, new ImportOptions(partBytes: $limit));

        $tree = $this->tree($user);
        self::assertSame(['Google Takeout', 'Google Takeout/Kalender.tar.xz', 'Google Takeout/Mail Teil 1.tar.xz', 'Google Takeout/Mail Teil 2.tar.xz', 'Google Takeout/Mail Teil 3.tar.xz'], array_keys($tree));
        $got = [];
        foreach ([1, 2, 3] as $part) {
            $files = $this->untar($user, "Google Takeout/Mail Teil $part.tar.xz");
            $content = array_filter($files, static fn (array $f): bool => $f['data'] !== null);
            // TAR-Größe (unkomprimiert) je Teil höchstens die Grenze – außer ein einzelner Eintrag ist selbst größer
            $tarBytes = (int) $this->db->value('SELECT tar_bytes FROM import_packs WHERE run_id = ? AND product = ? AND part = ?', [$id, 'Mail', $part]) + 1024;
            if (count($content) > 1) {
                self::assertLessThanOrEqual($limit, $tarBytes, "Teil $part");
            }
            foreach ($content as $p => $f) {
                $got[$p] = $f['data'];
            }
        }
        ksort($got);
        ksort($want);
        self::assertSame($want, $got, 'alle Einträge genau einmal, an Eintragsgrenzen geschnitten');
        self::assertSame(['Mail/gross.mbox'], array_keys(array_filter($this->untar($user, 'Google Takeout/Mail Teil 2.tar.xz'), static fn (array $f): bool => $f['data'] !== null)));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Spool-Grenze
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Eine gepackte Datei, die als Ganzes nicht in den Spool passt (ein einzelnes großes Postfach lässt sich nicht an
     * Eintragsgrenzen teilen), wird in Stücken übernommen; Absturz nach einem Stück, vor dem Vermerk: keine Doppelarbeit,
     * kein zweites xz, Stücke ergeben zusammengesetzt das vollständige Archiv.
     */
    public function testPackedFileTooBigForSpoolIsImportedInPieces(): void
    {
        $mbox = random_bytes(300_000);
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', [
            'Takeout/Mail/Alle Mails.mbox' => ['data' => $mbox, 'mtime' => 1_650_000_000],
            'Takeout/Kalender/k.ics' => 'BEGIN:VCALENDAR',
        ]);
        $user = $this->newUser();
        $id = $this->start($user, ['other']);
        $piece = 100_000;
        $pieces = 0;
        try {
            $this->runner()->run($id, new ImportOptions(spoolFileBytes: $piece, afterIngest: function (array $p) use (&$pieces): void {
                if (isset($p['piece']) && ++$pieces === 2) {
                    throw new ImportInterrupted('Absturz nach Stück 2, vor dem Vermerk');
                }
            }));
            self::fail('Abbruch erwartet');
        } catch (ImportInterrupted) {
        }
        self::assertSame(1, (int) $this->db->value("SELECT pieces_done FROM import_packs WHERE run_id = ? AND product = 'Mail'", [$id]));
        $log = [];
        $this->runner()->run($id, new ImportOptions(spoolFileBytes: $piece, progress: function (string $l) use (&$log): void {
            $log[] = $l;
        }));
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        self::assertSame([], array_filter($log, static fn (string $l): bool => str_contains($l, 'Mail.tar.xz') && str_contains($l, 'xz läuft')), 'kein zweites xz');

        $tree = $this->tree($user);
        $names = array_values(array_filter(array_keys($tree), static fn (string $p): bool => str_starts_with($p, 'Google Takeout/Mail')));
        self::assertSame(['Google Takeout/Mail.tar.xz.001', 'Google Takeout/Mail.tar.xz.002', 'Google Takeout/Mail.tar.xz.003', 'Google Takeout/Mail.tar.xz.004'], $names);
        $xz = '';
        foreach ($names as $n) {
            self::assertSame(1, (int) $tree[$n]['versions'], "$n: keine zweite Version");
            self::assertLessThanOrEqual($piece, (int) $tree[$n]['size']);
            $xz .= $this->content($user, $n);
        }
        $pack = $this->db->one("SELECT * FROM import_packs WHERE run_id = ? AND product = 'Mail'", [$id]) ?? [];
        self::assertSame('imported', $pack['state']);
        self::assertSame((int) $pack['xz_bytes'], strlen($xz));
        self::assertSame(bin2hex((string) $pack['sha256']), hash('sha256', $xz), 'Stücke zusammengesetzt = gepackte Datei');
        self::assertSame($this->db->value("SELECT id FROM file_nodes WHERE owner_id = ? AND name = 'Mail.tar.xz.001'", [$user]), $pack['file_node_id'], 'Einträge zeigen auf das erste Stück');
        // zusammengesetzt entpackbar
        $dir = POLDER_TEST_TMP . '/stuecke-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/Mail.tar.xz", $xz);
        exec('tar -xJf ' . escapeshellarg("$dir/Mail.tar.xz") . ' -C ' . escapeshellarg($dir), $o, $rc);
        self::assertSame(0, $rc);
        self::assertSame($mbox, file_get_contents("$dir/Mail/Alle Mails.mbox"));
        TakeoutFixture::rmrf($dir);

        self::assertArrayHasKey('Google Takeout/Kalender.tar.xz', $tree, 'kleine Datei als Ganzes');
        self::assertSame('imported', $this->db->value("SELECT DISTINCT state FROM import_entries WHERE run_id = ? AND kind = 'takeout' AND product = 'Mail'", [$id]));
        self::assertStringContainsString('Mail.tar.xz (Stücke .001–.004, 4 übernommen)', $this->cli('import:report', $id));
        self::assertSame([], glob($this->c->get(Spool::class)->root() . '/tmp/imp-*') ?: []);
        self::assertDirectoryDoesNotExist(TakeoutPacker::stagingDir($this->db->one('SELECT * FROM import_runs WHERE id = ?', [$id]) ?? []));
    }

    public function testPieceNames(): void
    {
        self::assertSame('Mail.tar.xz.001', TakeoutPacker::pieceName('Mail.tar.xz', 1, 4));
        self::assertSame('Mail.tar.xz.0042', TakeoutPacker::pieceName('Mail.tar.xz', 42, 1000));
    }

    public function testDriveWaitsWhileSpoolIsFull(): void
    {
        TakeoutFixture::zip($this->dir . '/a.zip', ['Takeout/Drive/a.txt' => random_bytes(2000)]);
        $user = $this->newUser();
        $spool = new Spool(POLDER_TEST_TMP . '/spool', 100, 100);
        $log = $this->c->get(\Psr\Log\LoggerInterface::class);
        $guard = new \Polder\Import\SpoolGuard($this->db, $spool, $log);
        $drive = new \Polder\Import\DriveImporter($this->db, $spool, $this->c->get(\Polder\Files\FileImportService::class), $guard, $log, $this->c->get(\Polder\Storage\DirectStore::class));
        $runner = new \Polder\Import\ImportRunner(
            $this->db, $spool, $this->c->get(\Polder\Media\IngestService::class), $this->c->get(\Polder\Notify\Notifier::class), $log,
            new \Polder\Import\ExifDateProbe(), $guard, $drive, $this->c->get(TakeoutPacker::class), $this->c->get(\Polder\Storage\DirectStore::class),
        );
        $waits = 0;
        $id = $runner->createRun($user, $this->dir, null, ['drive']);
        try {
            $runner->run($id, new ImportOptions(sleep: function () use (&$waits): void {
                if (++$waits > 2) {
                    throw new ImportInterrupted('Test: Abbruch nach zwei Wartezyklen');
                }
            }));
            self::fail('Abbruch erwartet');
        } catch (ImportInterrupted) {
        }
        self::assertSame(3, $waits);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM file_nodes WHERE kind = 'file'"));
        // mit normalem Spool geht es weiter
        $this->runner()->run($id);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM file_nodes WHERE kind = 'file' AND owner_id = ?", [$user]));
    }
}
