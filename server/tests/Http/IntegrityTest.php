<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Packs\PreviewsCleanupHandler;
use Polder\Storage\StorageBox;

/**
 * Review-Befund 5: Box-Datei passt nicht zum Datensatz (z. B. vertauscht, falsch zurückgespielt)
 * → nie fremde Daten ausliefern, 500 + kritischer Alarm.
 */
final class IntegrityTest extends HttpTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    private function boxPathOfMedia(string $mediaId): string
    {
        $key = (string) $this->db->value('SELECT b.storage_key FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$mediaId]);
        return $this->c->get(StorageBox::class)->pathFor($key);
    }

    public function testOriginalWithForeignFileIdIsNeverServed(): void
    {
        $contentA = random_bytes(4000);
        $contentB = random_bytes(4000); // gleiche Größe: nur die Datei-ID verrät den Tausch
        $a = $this->uploadViaApi($this->token, $contentA, 'a.jpg');
        $b = $this->uploadViaApi($this->token, $contentB, 'b.jpg');
        $this->runJobs(['storage.store']);
        self::assertSame($contentA, (string) $this->request('GET', "/media/$a/original", null, [], $this->token)->getBody());

        copy($this->boxPathOfMedia($b), $this->boxPathOfMedia($a));
        $res = $this->request('GET', "/media/$a/original", null, [], $this->token);
        $this->assertError($res, 500, 'internal');
        self::assertStringNotContainsString($contentB, (string) $res->getBody());
        self::assertSame(['File does not match the record'], $this->notifier->titles());
        self::assertSame('critical', $this->notifier->sent[0]['level']);
        self::assertStringStartsWith('blob-mismatch:', (string) $this->notifier->sent[0]['dedupe']);
    }

    public function testOriginalWithWrongSizeIsNeverServed(): void
    {
        $a = $this->uploadViaApi($this->token, random_bytes(4000), 'a.jpg');
        $this->runJobs(['storage.store']);
        $this->db->exec('UPDATE blobs SET size_plain = size_plain + 1 WHERE id = (SELECT original_blob_id FROM media WHERE id = ?)', [$a]);
        $this->assertError($this->request('GET', "/media/$a/original", null, [], $this->token), 500, 'internal');
        self::assertSame(['File does not match the record'], $this->notifier->titles());
    }

    public function testPreviewsFromForeignPackAreNeverServed(): void
    {
        $a = $this->uploadViaApi($this->token, random_bytes(500), 'a.jpg', ['takenAt' => '2024-05-01T08:00:00Z']);
        $b = $this->uploadViaApi($this->token, random_bytes(501), 'b.jpg', ['takenAt' => '2023-01-10T08:00:00Z']);
        $thumb = MediaFlowTest::webp(32, 24, 0x112233);
        foreach ([$a, $b] as $m) {
            self::assertSame(204, $this->request('PUT', "/media/$m/previews/thumb", $thumb, ['Content-Type' => 'image/webp'], $this->token)->getStatusCode());
        }
        $this->runJobs(['packs.build']);
        $this->runJobs(['storage.store']);
        $this->c->get(PreviewsCleanupHandler::class)->handle([]);
        $packA = $this->db->one('SELECT pp.id, b.storage_key FROM previews p JOIN preview_packs pp ON pp.id = p.pack_id JOIN blobs b ON b.id = pp.blob_id WHERE p.media_id = ?', [$a]);
        $packB = $this->db->one('SELECT pp.id, b.storage_key FROM previews p JOIN preview_packs pp ON pp.id = p.pack_id JOIN blobs b ON b.id = pp.blob_id WHERE p.media_id = ?', [$b]);
        self::assertNotNull($packA);
        self::assertNotNull($packB);
        self::assertSame(200, $this->request('GET', "/media/$a/previews/thumb", null, [], $this->token)->getStatusCode());

        $box = $this->c->get(StorageBox::class);
        copy($box->pathFor($packB['storage_key']), $box->pathFor($packA['storage_key']));

        $this->assertError($this->request('GET', "/media/$a/previews/thumb", null, [], $this->token), 500, 'internal');
        // LMB1-Download: Fehler vor dem Senden, nicht mitten im Strom mit fremden Daten
        $res = $this->request('GET', "/packs/{$packA['id']}", null, [], $this->token);
        $this->assertError($res, 500, 'internal');
        self::assertContains('File does not match the record', $this->notifier->titles());
        self::assertSame('critical', $this->notifier->sent[0]['level']);
    }
}
