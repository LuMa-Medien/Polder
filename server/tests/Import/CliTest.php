<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

/** End-to-End über das echte CLI (bin/polder) als Unterprozess: Job einplanen, Worker, Status, Bericht. */
final class CliTest extends ImportTestCase
{
    private string $envFile;

    protected function tearDown(): void
    {
        putenv('POLDER_LANG');
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('POLDER_LANG=de'); // diese Tests prüfen die deutschen CLI-Ausgaben
        $this->envFile = POLDER_TEST_TMP . '/cli.env';
        $lines = [];
        foreach (POLDER_TEST_ENV as $k => $v) {
            $lines[] = $k . '="' . $v . '"';
        }
        // CLI-Tests mit 1 % Mindestfreiplatz (wie in der Testumgebung)
        $lines[] = 'SPOOL_MIN_FREE_PERCENT=1';
        file_put_contents($this->envFile, implode("\n", $lines) . "\n");
    }

    /** @return array{0: int, 1: string} Exit-Code und Ausgabe (stdout + stderr) */
    private function polder(string ...$args): array
    {
        $cmd = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/polder'], $args);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['POLDER_ENV_FILE' => $this->envFile, 'POLDER_LANG' => 'de', 'PATH' => (string) getenv('PATH')]);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        return [$code, $out];
    }

    public function testBackgroundImportViaJobQueueStatusAndReport(): void
    {
        $user = $this->createUser();
        TakeoutFixture::standard($this->dir);

        [$code, $out] = $this->polder('import:takeout', "--user=$user", $this->dir);
        self::assertSame(0, $code, $out);
        self::assertSame(1, preg_match('/Importlauf angelegt: ([0-9a-f-]{36})/', $out, $m), $out);
        $runId = $m[1];
        self::assertStringContainsString('Job import.run eingeplant', $out);
        $job = $this->db->one("SELECT * FROM jobs WHERE unique_key = ?", ['import:' . $runId]);
        self::assertNotNull($job);
        self::assertSame('import', $job['queue']);
        self::assertSame('import.run', $job['type']);
        self::assertSame(['run_id' => $runId, 'retry_errors' => false], json_decode((string) $job['payload'], true));

        // zweiter Aufruf mit --resume plant keinen zweiten Job
        [$code, $out] = $this->polder('import:takeout', "--resume=$runId");
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('bereits ein Job', $out);

        [$code, $out] = $this->polder('import:status', $runId);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('indexing', $out);

        // Worker der Queue import bearbeitet den Job
        [$code, $out] = $this->polder('worker:run', 'import', '--once');
        self::assertSame(0, $code, $out);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$runId]), $out);
        self::assertSame('done', $this->db->value("SELECT state FROM jobs WHERE unique_key = ?", ['import:' . $runId]));
        self::assertSame(13, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$user]));

        [$code, $out] = $this->polder('import:status');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString($runId, $out);
        [$code, $out] = $this->polder('import:status', $runId);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Statistik: 15 gesamt, 13 importiert, 1 Duplikate, 1 ohne JSON, 1 Fehler', $out);

        [$code, $out] = $this->polder('import:report', $runId);
        self::assertSame(0, $code, $out);
        // notes.txt (keine Mediendatei) ist nicht mehr übersprungen, sondern in „Google Fotos.tar.xz“ archiviert
        self::assertStringContainsString('Problemfälle (3)', $out);
        self::assertStringContainsString('Google Fotos.tar.xz', $out);
        self::assertStringContainsString('BROKEN.jpg', $out);
        self::assertStringContainsString('NOJSON.jpg', $out);

        $csv = POLDER_TEST_TMP . '/report.csv';
        [$code, $out] = $this->polder('import:report', $runId, "--csv=$csv");
        self::assertSame(0, $code, $out);
        $rows = array_map(fn (string $l) => str_getcsv($l, ',', '"', ''), file($csv, FILE_IGNORE_NEW_LINES) ?: []);
        self::assertSame(['Kategorie', 'ZIP', 'Eintrag', 'Grund'], $rows[0]);
        self::assertCount(4, $rows);
        $cats = array_column($rows, 0);
        self::assertContains('Fehler', $cats);
        self::assertContains('Ohne JSON', $cats);
    }

    public function testForegroundImportAndErrors(): void
    {
        $user = $this->createUser();
        TakeoutFixture::standard($this->dir);
        [$code, $out] = $this->polder('import:takeout', "--user=$user", '--foreground', $this->dir);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Phase 3/4 Importieren', $out);
        self::assertStringContainsString('Fertig: 15 Dateien, 13 importiert, 1 Duplikate, 1 ohne JSON, 1 Fehler', $out);

        [$code] = $this->polder('import:takeout', '--user=999999', $this->dir);
        self::assertSame(1, $code);
        [$code] = $this->polder('import:takeout', "--user=$user", $this->dir . '/nein');
        self::assertSame(1, $code);
        [$code] = $this->polder('import:takeout');
        self::assertSame(2, $code);
        [$code] = $this->polder('import:report', 'kein-uuid');
        self::assertSame(2, $code);
    }
}
