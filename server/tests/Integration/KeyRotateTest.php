<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcReader;
use Polder\Crypto\PackFormat;
use Polder\Storage\KeyRotator;
use Polder\Storage\StorageBox;
use Polder\Tests\Http\HttpTestCase;
use Polder\Tests\Http\MediaFlowTest;

final class KeyRotateTest extends HttpTestCase
{
    public function testRotateAllBlobsToNewKekVersion(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $content = random_bytes(5000);
        $m = $this->uploadViaApi($token, $content, 'a.jpg');
        $this->request('PUT', "/media/$m/previews/thumb", MediaFlowTest::webp(), ['Content-Type' => 'image/webp'], $token);
        $this->runJobs(['packs.build']);
        $this->runJobs(['storage.store']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM blobs WHERE kek_version = 1'));

        $rotator = $this->c->get(KeyRotator::class);
        try {
            $rotator->rotate(2);
            self::fail('Schlüssel 2 existiert noch nicht');
        } catch (CryptoException) {
        }
        if (!is_file(POLDER_TEST_TMP . '/keys/kek-2')) {
            KeyRing::generate(POLDER_TEST_TMP . '/keys', 2);
        }
        // Simulierter Abbruch mitten im Umschreiben: Kopf beschädigt, Sicherung vorhanden
        $box = $this->c->get(StorageBox::class);
        $orig = $this->db->one("SELECT * FROM blobs WHERE kind = 'original'");
        $path = $box->pathFor($orig['storage_key']);
        $head = (string) file_get_contents($path, false, null, 0, 108);
        $this->db->exec("INSERT INTO system_state (key, value) VALUES ('key-rotate:pending', ?::jsonb)",
            [['blob_id' => $orig['id'], 'path' => $path, 'kind' => 'original', 'header' => base64_encode($head)]]);
        $fh = fopen($path, 'r+b');
        self::assertNotFalse($fh);
        fseek($fh, 40);
        fwrite($fh, str_repeat("\0", 30));
        fclose($fh);

        $r = $rotator->rotate(2);
        self::assertSame(2, $r['rotated']);
        self::assertSame([], $r['failed']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM blobs WHERE kek_version = 2'));

        $keys2 = new KeyRing(POLDER_TEST_TMP . '/keys', 2);
        $reader = new LmcReader($path, $keys2);
        self::assertSame(2, $reader->kekVersion());
        self::assertSame(hash('sha256', $content, true), $reader->verifyAll());
        $pack = $this->db->one("SELECT * FROM blobs WHERE kind = 'pack'");
        self::assertSame(2, PackFormat::kekVersion($box->pathFor($pack['storage_key'])));

        // Abruf funktioniert weiter (KeyRing liest alte und neue Versionen)
        self::assertSame($content, (string) $this->request('GET', "/media/$m/original", null, [], $token)->getBody());
        self::assertSame(MediaFlowTest::webp(), (string) $this->request('GET', "/media/$m/previews/thumb", null, [], $token)->getBody());
        // erneuter Lauf: nichts mehr zu tun
        self::assertSame(0, $rotator->rotate(2)['rotated']);
    }
}
