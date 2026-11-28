<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\LmcReader;
use Polder\Crypto\Uuid;
use Polder\Storage\DirectSegmentWriter;
use Polder\Storage\StorageBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LMC1 Version 2 (geteilte Ablage): Segmentdateien schreiben und lesen, Bereiche über Segmentgrenzen,
 * Schutz gegen Abschneiden/Anhängen/Vertauschen, Teil-Entschlüsselung; Version 1 bleibt unverändert.
 */
final class SegmentedFormatTest extends TestCase
{
    private const CHUNK = LmcFormat::DEFAULT_CHUNK;
    private string $dir;
    private KeyRing $keys;
    private StorageBox $box;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/polder-seg-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/box', 0777, true);
        KeyRing::generate($this->dir . '/keys', 1);
        $this->keys = new KeyRing($this->dir . '/keys', 1);
        $this->box = new StorageBox($this->dir . '/box', $this->dir . '/box/.marker', $this->dir . '/storage.state', null, 0);
        $this->box->initialize();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * Inhalt als geteilte Ablage schreiben (Segmente in Stücken von $piece Bytes, je Segment ein Schreiber wie beim
     * Upload) und die Kopfdatei; liefert den Pfad der Kopfdatei.
     */
    private function writeSegmented(string $plain, int $exp, int $piece = 300_000): string
    {
        $id = Uuid::v4();
        ['pre' => $pre, 'dek' => $dek] = LmcFormat::newHead($this->keys, $id, strlen($plain), $exp);
        $head = LmcFormat::openHead($pre, $this->keys);
        $key = StorageBox::keyFor($id);
        $segBytes = self::CHUNK << $exp;
        for ($off = 0; $off < max(1, strlen($plain)); $off += $segBytes) {
            $w = new DirectSegmentWriter($this->box, $key, $head, $off);
            $seg = substr($plain, $off, $segBytes);
            for ($p = 0; $p < strlen($seg); $p += $piece) {
                $w->push(substr($seg, $p, $piece));
            }
            if ($plain === '') {
                $w->push('');
            }
            self::assertFalse($w->hasOpenSegment());
        }
        $this->box->writeAtomically($key, function ($fh) use ($pre, $dek): void {
            LmcFormat::writeHead($fh, $pre, $dek, ['name' => 'film.mp4']);
        });
        return $this->box->pathFor($key);
    }

    /** @return array<string, array{int, int}> */
    public static function layouts(): array
    {
        return [
            'leer' => [0, 0],
            'ein Byte' => [1, 0],
            'genau ein Segment' => [2 * self::CHUNK, 1],
            'mehrere Segmente, Rest' => [5 * self::CHUNK + 12345, 1],
            'ein Chunk je Segment' => [3 * self::CHUNK + 1, 0],
            'großes Segment' => [3 * self::CHUNK, 3],
        ];
    }

    #[DataProvider('layouts')]
    public function testRoundTripRangesAndFullVerification(int $size, int $exp): void
    {
        $plain = $size > 0 ? random_bytes($size) : '';
        $path = $this->writeSegmented($plain, $exp);
        $r = new LmcReader($path, $this->keys);
        self::assertSame([2, $exp, $size, ['name' => 'film.mp4']], [$r->version(), $r->segmentExp(), $r->plainSize(), $r->meta()]);
        self::assertSame(hash('sha256', $plain, true), $r->verifyAll());
        self::assertSame(LmcFormat::segmentCount($size, self::CHUNK, $exp), count(glob($path . '.s*') ?: []));
        if ($size > 0) {
            foreach ([[0, $size - 1], [max(0, (self::CHUNK << $exp) - 3), min($size - 1, (self::CHUNK << $exp) + 3)], [intdiv($size, 2), $size - 1]] as [$a, $b]) {
                self::assertSame(substr($plain, $a, $b - $a + 1), implode('', iterator_to_array($r->iterateRange($a, $b), false)), "Bereich $a-$b");
            }
        }
    }

    public function testDamagedLayoutsAreDetected(): void
    {
        $plain = random_bytes(5 * self::CHUNK + 99);
        $cases = [
            'abgeschnitten' => fn (string $p) => file_put_contents($p . '.s2', substr((string) file_get_contents($p . '.s2'), 0, -1)),
            'angehängt' => fn (string $p) => file_put_contents($p . '.s1', 'x', FILE_APPEND),
            'Segment zu viel' => fn (string $p) => file_put_contents($p . '.s3', 'x'),
            'vertauscht' => function (string $p): void {
                $a = (string) file_get_contents($p . '.s0');
                file_put_contents($p . '.s0', (string) file_get_contents($p . '.s1'));
                file_put_contents($p . '.s1', $a);
            },
            'Kopf mit Chunks dahinter' => fn (string $p) => file_put_contents($p, 'x', FILE_APPEND),
        ];
        foreach ($cases as $name => $damage) {
            $path = $this->writeSegmented($plain, 1);
            $damage($path);
            try {
                (new LmcReader($path, $this->keys))->verifyAll();
                self::fail("Nicht erkannt: $name");
            } catch (CryptoException) {
                $this->addToAssertionCount(1);
            }
        }
        // Segment fremder Datei (gleiche Größe, gleicher Index): Tag passt nicht (Datei-ID in AD)
        $a = $this->writeSegmented($plain, 1);
        $b = $this->writeSegmented($plain, 1);
        copy($b . '.s1', $a . '.s1');
        $this->expectException(CryptoException::class);
        (new LmcReader($a, $this->keys))->verifyAll();
    }

    public function testPartialDecryptionIsSparse(): void
    {
        $plain = random_bytes(8 * self::CHUNK + 7);
        $path = $this->writeSegmented($plain, 1);
        $target = $this->dir . '/partial.mp4';
        $written = (new LmcReader($path, $this->keys))->decryptPartialTo($target, self::CHUNK + 5, self::CHUNK);
        self::assertSame(2 * self::CHUNK + 5, $written);
        $data = (string) file_get_contents($target);
        self::assertSame(strlen($plain), strlen($data));
        self::assertSame(substr($plain, 0, self::CHUNK + 5), substr($data, 0, self::CHUNK + 5));
        self::assertSame(substr($plain, -self::CHUNK), substr($data, -self::CHUNK));
        self::assertSame(str_repeat("\0", 1000), substr($data, 3 * self::CHUNK, 1000));
    }

    public function testVersion1IsUnchangedAndStillReadable(): void
    {
        $plain = random_bytes(3 * 4096 + 5);
        file_put_contents($this->dir . '/plain', $plain);
        $fh = fopen($this->dir . '/v1', 'wb');
        self::assertNotFalse($fh);
        $id = Uuid::v4();
        LmcFormat::encrypt($this->dir . '/plain', $fh, $id, ['a' => 1], $this->keys, 4096);
        fclose($fh);
        $raw = (string) file_get_contents($this->dir . '/v1');
        self::assertSame("LMC1\x01\x00", substr($raw, 0, 6));
        self::assertSame(128 + strlen('{"a":1}') + 16 + strlen($plain) + 4 * 16, strlen($raw), 'Layout wie bisher');
        $r = new LmcReader($this->dir . '/v1', $this->keys);
        self::assertSame([1, null], [$r->version(), $r->segmentExp()]);
        self::assertSame(hash('sha256', $plain, true), $r->verifyAll());
    }

    public function testSameChunkReEncryptsToIdenticalBytes(): void
    {
        // Wiederholtes Schreiben eines unbestätigten Segments mit gleichem Inhalt erzeugt dieselben Bytes
        ['pre' => $pre, 'dek' => $dek] = LmcFormat::newHead($this->keys, Uuid::v4(), 10, 0);
        $h = LmcFormat::openHead($pre, $this->keys);
        self::assertSame(
            LmcFormat::encryptChunk($dek, $h['fid'], $h['prefix'], 0, true, 'abcdefghij'),
            LmcFormat::encryptChunk($h['dek'], $h['fid'], $h['prefix'], 0, true, 'abcdefghij'),
        );
    }

    public function testInvalidSegmentExponentIsRejected(): void
    {
        ['pre' => $pre] = LmcFormat::newHead($this->keys, Uuid::v4(), 10, 0);
        $bad = substr($pre, 0, 5) . chr(11) . substr($pre, 6);
        $this->expectException(CryptoException::class);
        LmcFormat::openHead($bad, $this->keys);
    }
}
