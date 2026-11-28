<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\LmcReader;
use Polder\Crypto\PackReader;
use Polder\Crypto\PackWriter;
use Polder\Crypto\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    private string $dir;
    private KeyRing $keys;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/polder-crypto-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        KeyRing::generate($this->dir . '/keys', 1);
        $this->keys = new KeyRing($this->dir . '/keys', 1);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array<string, array{int}> */
    public static function sizes(): array
    {
        return ['leer' => [0], 'klein' => [1], 'genau ein Chunk' => [4096], 'mehrere' => [4096 * 3 + 17]];
    }

    #[DataProvider('sizes')]
    public function testRoundTripAndRanges(int $size): void
    {
        $plain = $size > 0 ? random_bytes($size) : '';
        $src = $this->dir . '/plain';
        file_put_contents($src, $plain);
        $id = Uuid::v4();
        $enc = $this->dir . '/enc';
        $fh = fopen($enc, 'wb');
        $res = LmcFormat::encrypt($src, $fh, $id, ['name' => 'Bild.jpg'], $this->keys, 4096);
        fclose($fh);
        self::assertSame(hash('sha256', $plain, true), $res['sha256']);
        self::assertSame(filesize($enc), $res['size_enc']);

        $r = new LmcReader($enc, $this->keys);
        self::assertSame($id, $r->fileId());
        self::assertSame(['name' => 'Bild.jpg'], $r->meta());
        self::assertSame(hash('sha256', $plain, true), $r->verifyAll());

        if ($size > 0) {
            foreach ([[0, $size - 1], [0, 0], [$size - 1, $size - 1], [intdiv($size, 3), intdiv($size, 3) * 2]] as [$a, $b]) {
                $buf = '';
                $r->streamRange($a, $b, function (string $d) use (&$buf) { $buf .= $d; });
                self::assertSame(substr($plain, $a, $b - $a + 1), $buf, "Bereich $a-$b");
            }
        }
    }

    public function testTamperingIsDetected(): void
    {
        $src = $this->dir . '/plain';
        file_put_contents($src, random_bytes(10000));
        $enc = $this->dir . '/enc';
        $fh = fopen($enc, 'wb');
        LmcFormat::encrypt($src, $fh, Uuid::v4(), [], $this->keys, 4096);
        fclose($fh);
        $data = file_get_contents($enc);
        $data[strlen($data) - 100] = chr(ord($data[strlen($data) - 100]) ^ 1);
        file_put_contents($enc, $data);
        $this->expectException(CryptoException::class);
        (new LmcReader($enc, $this->keys))->verifyAll();
    }

    public function testTruncationIsDetected(): void
    {
        $src = $this->dir . '/plain';
        file_put_contents($src, random_bytes(10000));
        $enc = $this->dir . '/enc';
        $fh = fopen($enc, 'wb');
        LmcFormat::encrypt($src, $fh, Uuid::v4(), [], $this->keys, 4096);
        fclose($fh);
        // Letzten Chunk komplett entfernen → Größe im Kopf passt nicht mehr
        $data = file_get_contents($enc);
        file_put_contents($enc, substr($data, 0, strlen($data) - (10000 - 8192) - 16));
        $this->expectException(CryptoException::class);
        (new LmcReader($enc, $this->keys))->verifyAll();
    }

    public function testWrongKeyFails(): void
    {
        $src = $this->dir . '/plain';
        file_put_contents($src, 'abc');
        $enc = $this->dir . '/enc';
        $fh = fopen($enc, 'wb');
        LmcFormat::encrypt($src, $fh, Uuid::v4(), [], $this->keys);
        fclose($fh);
        KeyRing::generate($this->dir . '/other', 1);
        $this->expectException(CryptoException::class);
        new LmcReader($enc, new KeyRing($this->dir . '/other', 1));
    }

    public function testRewrapToNewKeyVersion(): void
    {
        $src = $this->dir . '/plain';
        file_put_contents($src, random_bytes(5000));
        $enc = $this->dir . '/enc';
        $fh = fopen($enc, 'wb');
        LmcFormat::encrypt($src, $fh, Uuid::v4(), ['a' => 1], $this->keys, 4096);
        fclose($fh);
        KeyRing::generate($this->dir . '/keys', 2);
        $keys2 = new KeyRing($this->dir . '/keys', 2);
        LmcFormat::rewrap($enc, $keys2, 2);
        $r = new LmcReader($enc, $keys2);
        self::assertSame(2, $r->kekVersion());
        self::assertSame(hash_file('sha256', $src, true), $r->verifyAll());
    }

    public function testPackRoundTrip(): void
    {
        $pid = Uuid::v4();
        $w = new PackWriter($this->dir . '/pack', $pid, $this->keys);
        $items = [];
        for ($i = 0; $i < 5; $i++) {
            $m = Uuid::v4();
            $d = random_bytes(1000 + $i);
            $items[] = [$m, $d, $w->add($m, $i % 2 ? 'large' : 'thumb', $d)];
        }
        $size = $w->finish();
        self::assertSame(filesize($this->dir . '/pack'), $size);
        $r = new PackReader($this->dir . '/pack', $this->keys);
        self::assertSame(5, $r->verifyAll());
        foreach ($items as $n => [$m, $d, $pos]) {
            $e = $r->entry($pos['index'], $pos['offset'], $pos['length']);
            self::assertSame($m, $e['media_id']);
            self::assertSame($d, $e['data']);
            self::assertSame($n % 2 ? 'large' : 'thumb', $e['variant']);
        }
    }
}
