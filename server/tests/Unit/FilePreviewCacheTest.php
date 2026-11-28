<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Crypto\KeyRing;
use Polder\Crypto\Uuid;
use Polder\Files\FilePreviewCache;
use PHPUnit\Framework\TestCase;

/** Zwischenspeicher der Datei-Vorschauen: verschlüsselt, an die Blob-ID gebunden, mit Größengrenze. */
final class FilePreviewCacheTest extends TestCase
{
    private string $dir;
    private KeyRing $keys;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/polder-fpc-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        KeyRing::generate($this->dir . '/keys', 1);
        KeyRing::generate($this->dir . '/keys', 2);
        $this->keys = new KeyRing($this->dir . '/keys', 1);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function cache(int $thumbBytes = 1_000_000, int $largeBytes = 1_000_000, ?KeyRing $keys = null): FilePreviewCache
    {
        return new FilePreviewCache($keys ?? $this->keys, $this->dir . '/cache', $thumbBytes, $largeBytes);
    }

    private function file(string $id, string $variant): string
    {
        return $this->dir . '/cache/' . $variant . '/' . substr($id, 0, 2) . '/' . $id;
    }

    private static function webp(int $bytes): string
    {
        return 'RIFF' . pack('V', $bytes - 8) . 'WEBPVP8 ' . random_bytes($bytes - 16);
    }

    public function testRoundTripEncryptedAndBoundToBlob(): void
    {
        $c = $this->cache();
        $id = Uuid::v4();
        $data = self::webp(5000);
        self::assertNull($c->get($id, 'thumb', 5000));
        $c->put($id, 'thumb', $data);
        self::assertSame($data, $c->get($id, 'thumb', 5000));
        self::assertNull($c->get($id, 'large', 5000), 'Varianten getrennt');

        // auf der Platte verschlüsselt (kein WebP-Kopf, kein Stück des Inhalts)
        $raw = (string) file_get_contents($this->file($id, 'thumb'));
        self::assertStringStartsWith('LPC1', $raw);
        self::assertStringNotContainsString('WEBP', $raw);
        self::assertStringNotContainsString(substr($data, 100, 64), $raw);
        self::assertSame([], glob($this->dir . '/cache/thumb/*/.tmp-*'), 'keine temporären Reste');

        // unter eine andere ID kopiert: passt nicht (AD bindet an die Blob-ID) und wird entfernt
        $other = Uuid::v4();
        @mkdir(dirname($this->file($other, 'thumb')), 0777, true);
        copy($this->file($id, 'thumb'), $this->file($other, 'thumb'));
        self::assertNull($c->get($other, 'thumb', 5000));
        self::assertFileDoesNotExist($this->file($other, 'thumb'));

        // falsche Größe laut Datenbank bzw. verändert → kein Treffer, Eintrag weg
        self::assertNull($c->get($id, 'thumb', 4999));
        self::assertFileDoesNotExist($this->file($id, 'thumb'));
        $c->put($id, 'thumb', $data);
        $raw = (string) file_get_contents($this->file($id, 'thumb'));
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        file_put_contents($this->file($id, 'thumb'), $raw);
        self::assertNull($c->get($id, 'thumb', 5000));

        // Schlüsselwechsel: alter Eintrag gilt als Fehlschlag
        $c->put($id, 'thumb', $data);
        self::assertNull($this->cache(keys: new KeyRing($this->dir . '/keys', 2))->get($id, 'thumb', 5000));
        self::assertFileDoesNotExist($this->file($id, 'thumb'));

        // Löschen entfernt beide Varianten; ungültige IDs/Varianten werden nie zu Pfaden
        $c->put($id, 'thumb', $data);
        $c->put($id, 'large', $data);
        $c->forget($id);
        self::assertNull($c->get($id, 'thumb', 5000));
        self::assertNull($c->get($id, 'large', 5000));
        $c->put('../../etc', 'thumb', $data);
        $c->put($id, '../x', $data);
        self::assertSame([], glob($this->dir . '/cache/*/*/*'));
    }

    public function testSizeLimitPrunesLeastRecentlyUsedAndLargeCanBeOff(): void
    {
        // 10 Einträge à ≈ 2 KiB in 10 KiB: aufräumen auf höchstens 90 %, die ältesten zuerst
        $c = $this->cache(10_240, 0);
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $id = Uuid::v4();
            $c->put($id, 'thumb', self::webp(1000));
            touch($this->file($id, 'thumb'), time() - 10_000 + $i * 100);
            $ids[] = $id;
        }
        // zuletzt benutzt: der älteste wird gelesen und damit aufgefrischt
        self::assertNotNull($c->get($ids[0], 'thumb', 1000));
        for ($i = 0; $i < 10; $i++) {
            $id = Uuid::v4();
            $c->put($id, 'thumb', self::webp(1000));
            touch($this->file($id, 'thumb'), time() - 1000 + $i * 10);
            $ids[] = $id;
        }
        $stats = $c->prune();
        self::assertLessThanOrEqual(10_240 * 0.9, $stats['bytes']);
        self::assertGreaterThan(0, $stats['removed']);
        self::assertFileExists($this->file($ids[0], 'thumb'), 'gerade benutzt: bleibt');
        self::assertFileDoesNotExist($this->file($ids[1], 'thumb'), 'am längsten unbenutzt: weg');
        self::assertFileExists($this->file($ids[19], 'thumb'), 'neuester bleibt');

        // liegengebliebene temporäre Datei wird nach einer Stunde gelöscht
        $tmp = dirname($this->file($ids[19], 'thumb')) . '/.tmp-abc';
        file_put_contents($tmp, 'x');
        touch($tmp, time() - 7200);
        $c->prune();
        self::assertFileDoesNotExist($tmp);

        // large aus (0): nichts abgelegt; einzelne Einträge über 10 % der Grenze ebenfalls nicht
        $id = Uuid::v4();
        $c->put($id, 'large', self::webp(100));
        self::assertFileDoesNotExist($this->file($id, 'large'));
        $c->put($id, 'thumb', self::webp(2000));
        self::assertFileDoesNotExist($this->file($id, 'thumb'));
    }

    public function testPruneWhileWritingIsThrottled(): void
    {
        $c = $this->cache(10_240, 0);
        $first = Uuid::v4();
        $c->put($first, 'thumb', self::webp(1000));
        self::assertFileExists($this->dir . '/cache/.pruned');
        // binnen PRUNE_INTERVAL kein erneutes Aufräumen beim Schreiben (Grenze darf kurz überschritten sein)
        for ($i = 0; $i < 15; $i++) {
            $c->put(Uuid::v4(), 'thumb', self::webp(1000));
        }
        self::assertCount(16, glob($this->dir . '/cache/thumb/*/*') ?: []);
        // Merker abgelaufen → das nächste Schreiben räumt auf
        touch($this->dir . '/cache/.pruned', time() - FilePreviewCache::PRUNE_INTERVAL - 1);
        $c->put(Uuid::v4(), 'thumb', self::webp(1000));
        $bytes = array_sum(array_map('filesize', glob($this->dir . '/cache/thumb/*/*') ?: []));
        self::assertLessThanOrEqual(10_240 * 0.9, $bytes);
    }
}
