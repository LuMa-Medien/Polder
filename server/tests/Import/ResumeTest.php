<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Import\ImportInterrupted;
use Polder\Import\ImportOptions;
use Polder\Storage\Spool;

/** Abbruch (z. B. kill) an beliebiger Stelle und Fortsetzen: Endzustand identisch zum Durchlauf ohne Abbruch. */
final class ResumeTest extends ImportTestCase
{
    private int $seq = 0;

    private function newUser(): int
    {
        return $this->createUser('active', 'u' . (++$this->seq) . '@example.org');
    }

    /**
     * Endzustand eines kompletten Durchlaufs ohne Abbruch (Referenz).
     *
     * @return array<string, mixed>
     */
    private function reference(): array
    {
        $u = $this->newUser();
        $run = $this->importAll($u);
        return $this->snapshot($u, $run);
    }

    private function assertNoLeftovers(): void
    {
        self::assertSame([], glob($this->c->get(Spool::class)->root() . '/tmp/imp-*') ?: [], 'keine Arbeitsdateien im Spool');
    }

    public function testAbortAfterNthFileThenResume(): void
    {
        TakeoutFixture::standard($this->dir);
        $ref = $this->reference();
        $total = $ref['stats']['total'];
        self::assertSame(15, $total);

        for ($n = 1; $n < $total; $n++) {
            $u = $this->newUser();
            $id = $this->startRun($u);
            $count = 0;
            try {
                $this->runner()->run($id, new ImportOptions(afterEntry: function () use (&$count, $n): void {
                    if (++$count === $n) {
                        throw new ImportInterrupted("Abbruch nach $n Dateien");
                    }
                }));
                self::fail("Abbruch nach $n erwartet");
            } catch (ImportInterrupted) {
            }
            self::assertSame('importing', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]), "n=$n");
            self::assertSame($n, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'media' AND state <> 'matched'", [$id]), "n=$n");

            $this->runner()->run($id, new ImportOptions(retryErrors: $n % 2 === 0));
            self::assertEquals($ref, $this->snapshot($u, $id), "Endzustand nach Abbruch bei Datei $n weicht ab");
            self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        }
        $this->assertNoLeftovers();
    }

    /** kill -9 genau zwischen IngestService::ingest und dem Statusvermerk: nichts doppelt, nichts verloren. */
    public function testCrashRightAfterIngestThenResume(): void
    {
        TakeoutFixture::standard($this->dir);
        $ref = $this->reference();
        $ingests = $ref['stats']['total'] - $ref['stats']['errors']; // der defekte Eintrag erreicht den Ingest nie

        for ($n = 1; $n <= $ingests; $n++) {
            $u = $this->newUser();
            $id = $this->startRun($u);
            $count = 0;
            $crashed = false;
            try {
                $this->runner()->run($id, new ImportOptions(afterIngest: function () use (&$count, $n): void {
                    if (++$count === $n) {
                        throw new ImportInterrupted("Absturz nach Ingest Nr. $n");
                    }
                }));
            } catch (ImportInterrupted) {
                $crashed = true;
            }
            self::assertTrue($crashed, "Absturz Nr. $n erwartet");
            // Der Ingest ist verbucht, der Eintrag noch 'matched'
            self::assertSame('matched', $this->db->value("SELECT state FROM import_entries WHERE run_id = ? AND kind = 'media' AND state = 'matched' ORDER BY id LIMIT 1", [$id]));

            $this->runner()->run($id);
            self::assertEquals($ref, $this->snapshot($u, $id), "Endzustand nach Absturz bei Datei $n weicht ab");
            // keine doppelten Medien/Blobs
            self::assertSame($ref['blobs'], (int) $this->db->value("SELECT count(*) FROM blobs WHERE user_id = ? AND kind = 'original'", [$u]));
            self::assertSame($ref['blobs'], (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$u]));
        }
        $this->assertNoLeftovers();
    }

    public function testAbortDuringIndexingAndMatching(): void
    {
        TakeoutFixture::standard($this->dir);
        $ref = $this->reference();

        // Abbruch in Phase 1: erste Quelle indiziert, zweite noch nicht
        $u = $this->newUser();
        $id = $this->startRun($u);
        $calls = 0;
        try {
            $this->runner()->run($id, new ImportOptions(shouldStop: function () use (&$calls): bool {
                return ++$calls >= 2;
            }));
            self::fail('Abbruch erwartet');
        } catch (ImportInterrupted) {
        }
        self::assertSame('indexing', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        $stats = json_decode((string) $this->db->value('SELECT stats FROM import_runs WHERE id = ?', [$id]), true);
        self::assertCount(1, $stats['indexed_sources']);
        $this->runner()->run($id);
        self::assertEquals($ref, $this->snapshot($u, $id));

        // Abbruch in Phase 2: nach 0 bis 3 von 4 Ordnern
        foreach ([0, 1, 2, 3] as $folders) {
            $u = $this->newUser();
            $id = $this->startRun($u);
            $n = 0;
            $db = $this->db;
            try {
                $this->runner()->run($id, new ImportOptions(shouldStop: function () use (&$n, $db, $id, $folders): bool {
                    return $db->value('SELECT state FROM import_runs WHERE id = ?', [$id]) === 'matching' && ++$n > $folders;
                }));
                self::fail('Abbruch erwartet');
            } catch (ImportInterrupted) {
            }
            self::assertSame('matching', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
            $this->runner()->run($id);
            self::assertEquals($ref, $this->snapshot($u, $id), "Abbruch nach $folders Ordnern");
        }
    }

    public function testRepeatedAbortsAndLeftoverTmpFilesAreCleaned(): void
    {
        TakeoutFixture::standard($this->dir);
        $ref = $this->reference();
        $u = $this->newUser();
        $id = $this->startRun($u);
        $spool = $this->c->get(Spool::class);
        for ($round = 1; $round <= 4; $round++) {
            $count = 0;
            // übrig gebliebene Teil-Kopie eines „gekillten“ Prozesses
            file_put_contents($spool->path('tmp', 'imp-' . $id . '-deadbeef' . $round), 'halb kopiert');
            try {
                $this->runner()->run($id, new ImportOptions(afterEntry: function () use (&$count): void {
                    if (++$count === 3) {
                        throw new ImportInterrupted('Abbruch');
                    }
                }));
                break;
            } catch (ImportInterrupted) {
            }
        }
        $this->runner()->run($id);
        self::assertEquals($ref, $this->snapshot($u, $id));
        $this->assertNoLeftovers();
    }

    public function testSecondRunnerIsLockedOut(): void
    {
        TakeoutFixture::standard($this->dir);
        $u = $this->newUser();
        $id = $this->startRun($u);
        $other = new \PDO(POLDER_TEST_ENV['DB_DSN'], POLDER_TEST_ENV['DB_USER'], POLDER_TEST_ENV['DB_PASSWORD']);
        // Sperre aus einer zweiten Verbindung halten (wie ein parallel laufender Prozess)
        $other->query('SELECT pg_advisory_lock(1280134465, hashtext(' . $other->quote($id) . '))');
        try {
            $this->runner()->run($id);
            self::fail('ImportLocked erwartet');
        } catch (\Polder\Import\ImportLocked) {
        }
        self::assertSame('indexing', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
        $other->query('SELECT pg_advisory_unlock_all()');
        $this->runner()->run($id);
        self::assertSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$id]));
    }
}
