<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Import\ImportOptions;
use Polder\I18n\Translator;
use Polder\Import\ImportRunner;
use Polder\Notify\Notifier;
use Polder\Tests\TestCase;

/** Gemeinsame Hilfen der Import-Integrationstests. */
abstract class ImportTestCase extends TestCase
{
    protected string $dir;
    /** @var list<array{string, string, string}> */
    protected array $notes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Translator::force('de'); // diese Tests prüfen die deutschen Ausgaben; Englisch: TakeoutI18nTest
        // Testrechner können fast volle Platten haben: Mindestfreiplatz des Spools für Tests auf 1 % senken
        $this->c->set(\Polder\Storage\Spool::class, new \Polder\Storage\Spool(POLDER_TEST_TMP . '/spool', 1, 2));
        $this->dir = POLDER_TEST_TMP . '/takeout-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->notes = [];
        $notes = &$this->notes;
        $this->c->set(Notifier::class, new class ($notes) implements Notifier {
            /** @param list<array{string, string, string}> $notes */
            public function __construct(private array &$notes)
            {
            }

            public function send(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): void
            {
                // wie beim Versand: Marker in der Sprache des Empfängers (hier die des Tests) darstellen
                $this->notes[] = [$level, Translator::render($title), Translator::render($body)];
            }

            public function sendReported(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): bool
            {
                $this->send($level, $title, $body, $dedupeKey, $dedupeSeconds);
                return true;
            }

            /** @return list<array{string, string, string}> */
            public function sent(): array
            {
                return $this->notes;
            }
        });
    }

    protected function tearDown(): void
    {
        TakeoutFixture::rmrf($this->dir);
        parent::tearDown();
    }

    protected function runner(): ImportRunner
    {
        return $this->c->get(ImportRunner::class);
    }

    protected function startRun(int $user, ?string $dir = null): string
    {
        return $this->runner()->createRun($user, $dir ?? $this->dir);
    }

    protected function importAll(int $user, ?string $dir = null, ?ImportOptions $opts = null): string
    {
        $id = $this->startRun($user, $dir);
        $this->runner()->run($id, $opts);
        return $id;
    }

    /** @return array<string, mixed> */
    protected function mediaByName(int $user, string $originalFilename): array
    {
        $row = $this->db->one(
            "SELECT m.* FROM media m JOIN media_sources s ON s.media_id = m.id
             WHERE m.user_id = ? AND s.original_filename = ? ORDER BY s.created_at LIMIT 1",
            [$user, $originalFilename],
        );
        self::assertNotNull($row, "Medium $originalFilename nicht gefunden");
        return $row;
    }

    /**
     * Normalisierter Endzustand eines Nutzers (unabhängig von zufälligen IDs und Laufnummern) für Vergleiche.
     *
     * @return array<string, mixed>
     */
    protected function snapshot(int $user, string $runId, bool $withZipPath = true): array
    {
        $hex = fn (string $col): string => "encode($col, 'hex')";
        $snap = [];
        $snap['media'] = $this->db->all(
            "SELECT encode(sha256, 'hex') AS h, media_type, mime, file_ext, size, taken_at, taken_at_source, taken_at_offset_min, latitude, longitude, altitude,
                    description, is_favorite, archived_at IS NOT NULL AS archived, trashed_at IS NOT NULL AS trashed
             FROM media WHERE user_id = ? ORDER BY h",
            [$user],
        );
        $snap['sources'] = $this->db->all(
            "SELECT encode(m.sha256, 'hex') AS h, s.origin, s.takeout_path, s.takeout_album, s.takeout_device_folder, s.original_filename, s.is_primary, s.raw_json::text AS raw
             FROM media_sources s JOIN media m ON m.id = s.media_id WHERE m.user_id = ? ORDER BY h, s.takeout_path",
            [$user],
        );
        $snap['albums'] = $this->db->all(
            "SELECT a.external_ref, a.title, a.description, a.origin,
                    (SELECT string_agg(encode(m.sha256, 'hex'), ',' ORDER BY m.sha256) FROM album_items i JOIN media m ON m.id = i.media_id WHERE i.album_id = a.id) AS items
             FROM albums a WHERE a.user_id = ? ORDER BY a.external_ref",
            [$user],
        );
        $snap['people'] = $this->db->all(
            "SELECT p.name, (SELECT string_agg(encode(m.sha256, 'hex'), ',' ORDER BY m.sha256) FROM media_people mp JOIN media m ON m.id = mp.media_id WHERE mp.person_id = p.id) AS items
             FROM people p WHERE p.user_id = ? ORDER BY p.name",
            [$user],
        );
        $snap['links'] = $this->db->all(
            "SELECT encode(a.sha256, 'hex') AS a, encode(b.sha256, 'hex') AS b, l.kind
             FROM media_links l JOIN media a ON a.id = l.media_id JOIN media b ON b.id = l.related_media_id
             WHERE a.user_id = ? ORDER BY a, b, l.kind",
            [$user],
        );
        $snap['entries'] = $this->db->all(
            "SELECT " . ($withZipPath ? 'zip_path, ' : '') . "entry_name, folder, basename, size, kind, variant, state, message, encode(sha256, 'hex') AS h,
                    (SELECT j.entry_name FROM import_entries j WHERE j.id = e.json_entry_id) AS json,
                    (SELECT j.entry_name FROM import_entries j WHERE j.id = e.main_entry_id) AS main,
                    (SELECT encode(m.sha256, 'hex') FROM media m WHERE m.id = e.media_id) AS media_hash
             FROM import_entries e WHERE run_id = ? ORDER BY entry_name",
            [$runId],
        );
        $stats = json_decode((string) $this->db->value('SELECT stats FROM import_runs WHERE id = ?', [$runId]), true);
        unset($stats['progress'], $stats['options'], $stats['indexed_sources']);
        ksort($stats);
        $snap['stats'] = $stats;
        $snap['blobs'] = (int) $this->db->value("SELECT count(*) FROM blobs WHERE user_id = ? AND kind = 'original'", [$user]);
        return $snap;
    }

    /** Storage-Worker spielen: alle Speicher-Jobs ausführen (Blobs danach „verified“ auf der Test-Box). */
    protected function storeAll(): int
    {
        $jobs = $this->c->get(\Polder\Jobs\JobQueue::class);
        $handler = $this->c->get(\Polder\Storage\StoreBlobHandler::class);
        $n = 0;
        while (($job = $jobs->reserve('storage', 't')) !== null) {
            $handler->handle($job['payload']);
            $jobs->complete($job['id']);
            $n++;
        }
        return $n;
    }

    protected function createNamedUser(string $email): int
    {
        return $this->createUser('active', $email);
    }
}
