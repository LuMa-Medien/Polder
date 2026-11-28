<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Crypto\KeyRing;
use Polder\Crypto\PackReader;
use Polder\Jobs\JobQueue;
use Polder\Media\IngestService;
use Polder\Media\MediaExtractHandler;
use Polder\Media\MediaDeleter;
use Polder\Media\PreviewStore;
use Polder\Packs\PacksBuildHandler;
use Polder\Packs\PacksCompactHandler;
use Polder\Packs\PreviewsCleanupHandler;
use Polder\Storage\StorageBox;
use Polder\Tests\Http\HttpTestCase;

/**
 * Review Runde 2 – Vorschau-Pakete: Paketbau ohne liegengebliebene Vorschauen, Zusammenfassen
 * (Löschungen, Größengrenze, defekte Gruppe), Vorschauen folgen dem Aufnahmedatum.
 */
final class Review2PacksTest extends HttpTestCase
{
    private int $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
    }

    /** @return array<string, mixed> Medienzeile mit Vorschau „thumb“ */
    private function mediaWithThumb(string $takenAt, int $n): array
    {
        [$path, $sha] = $this->spoolFile(1000 + $n);
        $r = $this->c->get(IngestService::class)->ingest($this->uid, $path, $sha, ['taken_at' => $takenAt], ['original_filename' => "m$n.jpg"]);
        $m = $this->db->one('SELECT * FROM media WHERE id = ?', [$r['media_id']]);
        self::assertNotNull($m);
        $this->c->get(PreviewStore::class)->store($m, 'thumb', 'RIFF' . pack('V', 20) . 'WEBPVP8 ' . $r['media_id'], 'webp', 10, 10, 'device');
        return $m;
    }

    private function build(string $period): void
    {
        $this->c->get(PacksBuildHandler::class)->handle(['user_id' => $this->uid, 'period' => $period, 'variant' => 'thumb']);
    }

    /** @return list<string> Medien-IDs im Index des Pakets auf der Box */
    private function packIndex(string $blobId): array
    {
        $key = (string) $this->db->value('SELECT storage_key FROM blobs WHERE id = ?', [$blobId]);
        $reader = new PackReader($this->c->get(StorageBox::class)->pathFor($key), $this->c->get(KeyRing::class));
        return array_column($reader->index(), 'm');
    }

    // M2: Ein-Segment-Monat – Vorschau eines endgültig gelöschten Mediums verschwindet von der Box
    public function testDeletedPreviewLeavesSingleSegmentPack(): void
    {
        $a = $this->mediaWithThumb('2020-05-01T08:00:00Z', 1);
        $b = $this->mediaWithThumb('2020-05-02T08:00:00Z', 2);
        $this->build('2020-05');
        $this->runJobs(['storage.store']);
        $old = (string) $this->db->value('SELECT blob_id FROM preview_packs WHERE user_id = ?', [$this->uid]);

        $this->db->exec('UPDATE media SET trashed_at = now() WHERE id = ?', [$a['id']]);
        $this->c->get(MediaDeleter::class)->purge($this->uid, (string) $a['id']);
        $this->c->get(PacksCompactHandler::class)->handle([]);
        $this->runJobs(['storage.store']);
        $this->c->get(PacksCompactHandler::class)->handle(['finalize_only' => true]);
        $this->runJobs(['storage.delete']);

        $active = $this->db->all("SELECT blob_id FROM preview_packs WHERE state = 'active'");
        self::assertCount(1, $active);
        $new = (string) $active[0]['blob_id'];
        self::assertNotSame($old, $new);
        self::assertSame([(string) $b['id']], $this->packIndex($new));
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$old]));
    }

    // M2: vollständig gelöschtes Segment wird ohne neues Paket abgelöst
    public function testEmptySegmentIsRetired(): void
    {
        $a = $this->mediaWithThumb('2020-06-01T08:00:00Z', 1);
        $this->build('2020-06');
        $this->runJobs(['storage.store']);
        $this->db->exec('UPDATE media SET trashed_at = now() WHERE id = ?', [$a['id']]);
        $this->c->get(MediaDeleter::class)->purge($this->uid, (string) $a['id']);
        $this->c->get(PacksCompactHandler::class)->handle([]);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM preview_packs WHERE state = 'active'"));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM system_state WHERE key LIKE 'compact:%'"));
    }

    // M3: Vorschau trifft ein, während packs.build für denselben Monat läuft → Folgejob
    public function testPreviewArrivingDuringBuildGetsFollowUpJob(): void
    {
        $this->mediaWithThumb('2021-03-01T08:00:00Z', 1);
        $this->db->exec("UPDATE jobs SET run_after = now() WHERE type = 'packs.build'");
        $q = $this->c->get(JobQueue::class);
        $job = $q->reserve('packs', 'test@host:1');
        self::assertNotNull($job);
        // Der Handler liest seine Vorschauen; danach (Job noch „running“) kommt eine weitere
        $this->c->get(PacksBuildHandler::class)->handle($job['payload']);
        $this->mediaWithThumb('2021-03-02T08:00:00Z', 2);
        $q->complete($job['id']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE unique_key LIKE 'packs.build-next:%' AND state = 'queued'"));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'packs.build' AND state = 'queued'"));
        $this->runJobs(['packs.build']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM previews WHERE pack_id IS NULL'));
    }

    // M3: Sicherheitsnetz – liegengebliebene Vorschauen bekommen stündlich einen Bau-Job
    public function testCleanupSweepsUnpackedPreviews(): void
    {
        $this->mediaWithThumb('2021-04-01T08:00:00Z', 1);
        $this->db->exec("DELETE FROM jobs WHERE type = 'packs.build'");
        $this->db->exec("UPDATE previews SET created_at = now() - interval '1 hour'");
        $this->c->get(PreviewsCleanupHandler::class)->handle([]);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'packs.build' AND state = 'queued'"));
    }

    // N2: Segmentgröße begrenzt (Bytes) – Rest kommt in ein Folgesegment
    public function testBuildRespectsByteLimit(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->mediaWithThumb('2021-05-0' . ($i + 1) . 'T08:00:00Z', $i);
        }
        // Größenangaben so, dass nur zwei Vorschauen in ein Segment passen
        $this->db->exec('UPDATE previews SET size = ?', [intdiv(PacksBuildHandler::MAX_BYTES, 2)]);
        $this->db->exec("DELETE FROM jobs WHERE type = 'packs.build'");
        $this->build('2021-05');
        self::assertSame(2, (int) $this->db->value('SELECT entry_count FROM preview_packs'));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM previews WHERE pack_id IS NULL'));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'packs.build' AND state = 'queued' AND unique_key LIKE 'packs.build%'"));
    }

    // M4: eine defekte Gruppe blockiert die übrigen nicht
    public function testCompactionContinuesAfterBadGroup(): void
    {
        foreach (['2019-01', '2020-01'] as $k => $period) {
            for ($seg = 0; $seg < 2; $seg++) {
                $this->mediaWithThumb($period . '-0' . ($seg + 1) . 'T08:00:00Z', $k * 10 + $seg);
                $this->build($period);
            }
        }
        $this->runJobs(['storage.store']);
        $key = (string) $this->db->value("SELECT b.storage_key FROM preview_packs pp JOIN blobs b ON b.id = pp.blob_id WHERE pp.period = '2019-01' ORDER BY segment LIMIT 1");
        @unlink($this->c->get(StorageBox::class)->pathFor($key));
        $this->c->get(PacksCompactHandler::class)->handle([]);
        $plans = $this->db->all("SELECT value->>'period' AS p FROM system_state WHERE key LIKE 'compact:%'");
        self::assertSame(['2020-01'], array_column($plans, 'p'));
    }

    // Vertrag N1: media.extract ändert das Datum → Vorschauen ziehen in den neuen Monat um
    public function testPreviewsFollowChangedTakenAt(): void
    {
        $m = $this->mediaWithThumb('2024-01-31T23:30:00Z', 1);
        $this->db->exec("UPDATE media SET taken_at_source = 'upload' WHERE id = ?", [$m['id']]);
        $m2 = $this->mediaWithThumb('2024-01-15T08:00:00Z', 2);
        $this->db->exec("UPDATE media SET taken_at_source = 'upload' WHERE id = ?", [$m2['id']]);
        // m2 ist bereits verpackt (Januar)
        $this->build('2024-01');
        $this->db->exec('UPDATE previews SET pack_id = NULL, pack_index = NULL, pack_offset = NULL, pack_length = NULL WHERE media_id = ?', [$m['id']]);
        $h = $this->c->get(MediaExtractHandler::class);
        // EXIF mit Offset: 2024-02-01 01:30 +02:00 → UTC 2024-01-31T23:30 … Ortszeit Februar
        $row = $this->db->one('SELECT * FROM media WHERE id = ?', [$m['id']]);
        self::assertTrue($h->apply((array) $row, ['exif_local' => '2024-02-01 01:30:00', 'exif_offset_min' => 120]));
        $this->c->get(\Polder\Media\PreviewPeriods::class)->follow((string) $m['id']);
        self::assertSame('2024-02', $this->db->value('SELECT period FROM previews WHERE media_id = ?', [$m['id']]));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'packs.build' AND payload->>'period' = '2024-02'"));

        // verpackte Vorschau: aus dem Paket zurück in den Spool, neuer Monat
        $row2 = $this->db->one('SELECT * FROM media WHERE id = ?', [$m2['id']]);
        $h->apply((array) $row2, ['exif_local' => '2024-03-10 10:00:00', 'exif_offset_min' => 60]);
        $this->c->get(\Polder\Media\PreviewPeriods::class)->follow((string) $m2['id']);
        $p = $this->db->one('SELECT period, pack_id, spool_path FROM previews WHERE media_id = ?', [$m2['id']]);
        self::assertSame('2024-03', $p['period']);
        self::assertNull($p['pack_id']);
        self::assertFileExists((string) $p['spool_path']);
        self::assertStringEndsWith((string) $m2['id'], (string) file_get_contents((string) $p['spool_path']));
    }
}
