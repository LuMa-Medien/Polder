<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Packs\PacksCompactHandler;
use Polder\Storage\StorageBox;
use Polder\Tests\Http\HttpTestCase;
use Polder\Tests\Http\MediaFlowTest;

final class PacksCompactTest extends HttpTestCase
{
    public function testSegmentsAreMergedOnlyAfterNewPackIsVerified(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $thumbs = [];
        // drei Segmente im selben Monat
        for ($seg = 0; $seg < 3; $seg++) {
            $id = $this->uploadViaApi($token, random_bytes(100 + $seg), "s$seg.jpg");
            $thumbs[$id] = MediaFlowTest::webp(20 + $seg, 10, 0x101010 * ($seg + 1));
            $this->request('PUT', "/media/$id/previews/thumb", $thumbs[$id], ['Content-Type' => 'image/webp'], $token);
            $this->runJobs(['packs.build']);
            $this->runJobs(['storage.store']);
        }
        self::assertSame(3, (int) $this->db->value("SELECT count(*) FROM preview_packs WHERE state = 'active'"));
        self::assertSame([1, 2, 3], array_map('intval', array_column($this->db->all('SELECT segment FROM preview_packs ORDER BY segment'), 'segment')));
        $oldBlobs = array_column($this->db->all("SELECT blob_id FROM preview_packs"), 'blob_id');

        // ein Medium endgültig löschen → fällt beim Zusammenfassen weg
        $gone = array_key_first($thumbs);
        $this->request('DELETE', "/media/$gone", null, [], $token);
        $this->request('DELETE', "/trash/$gone", null, [], $token);
        unset($thumbs[$gone]);

        // Schritt 1: neues Paket im Spool, alte bleiben aktiv – bis auf das nun leere Segment
        // (alle seine Medien gelöscht), das sofort abgelöst wird
        $this->c->get(PacksCompactHandler::class)->handle([]);
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM preview_packs WHERE state = 'active'"));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM system_state WHERE key LIKE 'compact:%'"));
        $newBlob = (string) $this->db->value("SELECT id FROM blobs WHERE kind = 'pack' AND state = 'spooled'");
        // erneuter Lauf vor der Prüfung ändert nichts
        $this->c->get(PacksCompactHandler::class)->handle([]);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'pack' AND state = 'spooled'"));
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM preview_packs WHERE state = 'active'"));

        // Schritt 2 nach Speicherung + Prüfung
        $this->runJobs(['storage.store']);
        self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$newBlob]));
        $this->runJobs(['packs.compact']); // finalize_only
        $active = $this->db->all("SELECT * FROM preview_packs WHERE state = 'active'");
        self::assertCount(1, $active);
        self::assertSame($newBlob, $active[0]['id']);
        self::assertSame(4, $active[0]['segment']);
        self::assertSame(2, $active[0]['entry_count']);
        self::assertSame(3, (int) $this->db->value("SELECT count(*) FROM preview_packs WHERE state = 'superseded'"));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM system_state WHERE key LIKE 'compact:%'"));

        // alte Blobs werden gelöscht
        $this->runJobs(['storage.delete']);
        $box = $this->c->get(StorageBox::class);
        foreach ($oldBlobs as $b) {
            self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$b]));
            self::assertFalse($box->exists(StorageBox::keyFor((string) $b)));
        }

        // Vorschauen weiterhin abrufbar (aus dem neuen Paket)
        $this->c->get(\Polder\Packs\PreviewsCleanupHandler::class)->handle([]);
        foreach ($thumbs as $id => $data) {
            self::assertSame($data, (string) $this->request('GET', "/media/$id/previews/thumb", null, [], $token)->getBody());
        }
        $packs = $this->json($this->request('GET', '/packs', null, [], $token))['packs'];
        self::assertCount(1, $packs);
        $res = $this->request('GET', "/packs/{$packs[0]['id']}", null, [], $token);
        self::assertSame('2', $res->getHeaderLine('X-Entry-Count'));
    }

    public function testFailedNewPackIsDiscarded(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        for ($seg = 0; $seg < 2; $seg++) {
            $id = $this->uploadViaApi($token, random_bytes(100 + $seg), "s$seg.jpg");
            $this->request('PUT', "/media/$id/previews/thumb", MediaFlowTest::webp(), ['Content-Type' => 'image/webp'], $token);
            $this->runJobs(['packs.build']);
            $this->runJobs(['storage.store']);
        }
        $this->c->get(PacksCompactHandler::class)->handle([]);
        $newBlob = (string) $this->db->value("SELECT id FROM blobs WHERE kind = 'pack' AND state = 'spooled'");
        $this->db->exec("UPDATE blobs SET state = 'failed' WHERE id = ?", [$newBlob]);
        $this->c->get(PacksCompactHandler::class)->finalizePending();
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM preview_packs WHERE state = 'active'"));
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$newBlob]));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM system_state WHERE key LIKE 'compact:%'"));
    }
}
