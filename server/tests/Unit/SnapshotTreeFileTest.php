<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Backup\SnapshotTreeBuilder;
use Polder\Backup\SnapshotTreeKey;
use Polder\Backup\SnapshotTreeReader;
use Polder\Backup\TreeCorrupt;
use Polder\Crypto\KeyRing;
use PHPUnit\Framework\TestCase;

/**
 * Dateiformat des Ordnerbaum-Zwischenspeichers: große Snapshots gestreamt mit begrenztem Speicher, viele Indexblöcke,
 * zu große Ordner, Sortierung wie ls, Manipulation und Schlüsselwechsel.
 */
final class SnapshotTreeFileTest extends TestCase
{
    private const REPO = '0b7f3a52-9c1e-4d2a-8f00-1234567890ab';
    private string $dir;
    private KeyRing $keys;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/polder-tree-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        KeyRing::generate($this->dir . '/keys', 1);
        KeyRing::generate($this->dir . '/keys', 2);
        $this->keys = new KeyRing($this->dir . '/keys', 1);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function key(?KeyRing $keys = null): SnapshotTreeKey
    {
        return SnapshotTreeKey::derive($keys ?? $this->keys, 7, self::REPO, str_repeat('ab', 32), 1);
    }

    /**
     * restic-Ausgabe in unhandlichen Stücken (Zeilen über Stückgrenzen hinweg).
     *
     * @param iterable<array<string, mixed>> $nodes
     * @return \Generator<int, string>
     */
    private static function chunks(iterable $nodes): \Generator
    {
        yield '{"message_type":"snapshot","struct_type":"snapshot","id":"x"}' . "\n";
        $buf = '';
        foreach ($nodes as $n) {
            $buf .= json_encode($n + ['struct_type' => 'node', 'message_type' => 'node'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            if (strlen($buf) > 7777) {
                yield substr($buf, 0, 5000);
                $buf = substr($buf, 5000);
            }
        }
        yield $buf;
    }

    /**
     * @param iterable<string> $chunks
     * @return array{state: string, entries: int, dirs: int, bytes: int}
     */
    private function build(iterable $chunks, int $max = 2_000_000, ?SnapshotTreeKey $key = null): array
    {
        return (new SnapshotTreeBuilder($key ?? $this->key(), $max))->build($chunks, $this->dir . '/tree', $this->dir . '/work');
    }

    public function testLargeSnapshotStreamedWithBoundedMemory(): void
    {
        $dirs = 6000; // mehr als zwei Indexblöcke
        $big = SnapshotTreeBuilder::MAX_DIR_ENTRIES + 5;
        $nodes = (function () use ($dirs, $big): \Generator {
            yield ['name' => 'data', 'type' => 'dir', 'path' => '/data', 'mtime' => '2026-01-02T03:04:05.999999999+01:00'];
            for ($d = 0; $d < $dirs; $d++) {
                yield ['name' => "d$d", 'type' => 'dir', 'path' => "/data/d$d"];
                for ($f = 0; $f < 20; $f++) {
                    yield ['name' => "f$f.bin", 'type' => 'file', 'path' => "/data/d$d/f$f.bin", 'size' => $d * 100 + $f, 'mtime' => '2026-10-01T10:00:00Z'];
                }
            }
            yield ['name' => 'riesig', 'type' => 'dir', 'path' => '/riesig'];
            for ($i = 0; $i < $big; $i++) {
                yield ['name' => "x$i", 'type' => 'file', 'path' => "/riesig/x$i", 'size' => 1];
            }
        })();
        $mem = memory_get_usage();
        $r = $this->build(self::chunks($nodes));
        self::assertSame('ready', $r['state']);
        self::assertSame(1 + $dirs * 21 + 1 + $big, $r['entries']);
        self::assertSame($dirs + 3, $r['dirs']); // + /, /data, /riesig
        self::assertLessThan(160 * 1048576, memory_get_peak_usage() - $mem, 'Speicher begrenzt');
        self::assertDirectoryDoesNotExist($this->dir . '/work', 'Arbeitsdateien entfernt');

        $tree = SnapshotTreeReader::open($this->dir . '/tree', $this->key());
        self::assertNotNull($tree);
        self::assertSame($r['entries'], $tree->entries());
        $root = $tree->dir('/');
        self::assertSame(['data', 'riesig'], array_column($root['entries'] ?? [], 'name'));
        self::assertSame('2026-01-02T02:04:05Z', $root['entries'][0]['mtime'] ?? null);
        foreach ([0, 1234, 5999] as $d) {
            $e = $tree->dir("/data/d$d");
            self::assertNotNull($e);
            self::assertSame(20, $e['count']);
            $f19 = ($e['entries'] ?? [])[11] ?? null; // Namensordnung: f0, f1, f10 … f19, f2 …
            self::assertSame(['name' => 'f19.bin', 'size' => $d * 100 + 19], ['name' => $f19['name'] ?? null, 'size' => $f19['size'] ?? null]);
        }
        self::assertCount($dirs, $tree->dir('/data')['entries'] ?? []);
        // zu großer Ordner: nur Anzahl, Liste kommt dann direkt von restic
        self::assertSame(['count' => $big, 'entries' => null], $tree->dir('/riesig'));
        self::assertNull($tree->dir('/data/d6000'));
        self::assertNull($tree->dir('/data/d1/f1.bin'), 'Datei ist kein Ordner');
        self::assertSame(['count' => 20, 'entries' => null], $tree->dir('/data/d7', false));
    }

    public function testSortingTypesAndSkippedNodes(): void
    {
        $nodes = [
            ['name' => 'b.txt', 'type' => 'file', 'path' => '/b.txt', 'size' => 2],
            ['name' => 'Zeta', 'type' => 'dir', 'path' => '/Zeta'],
            ['name' => 'A.txt', 'type' => 'file', 'path' => '/A.txt', 'size' => 1],
            ['name' => 'alpha', 'type' => 'dir', 'path' => '/alpha'],
            ['name' => 'pipe', 'type' => 'fifo', 'path' => '/pipe'],
            ['name' => 'l', 'type' => 'symlink', 'path' => '/l', 'size' => 99],
            ['name' => 'ü', 'type' => 'file', 'path' => '/ü', 'mtime' => 'kaputt'],
        ];
        $r = $this->build(self::chunks($nodes));
        self::assertSame(7, $r['entries']);
        $tree = SnapshotTreeReader::open($this->dir . '/tree', $this->key());
        self::assertNotNull($tree);
        $list = $tree->dir('/')['entries'] ?? [];
        self::assertSame(['alpha', 'Zeta', 'A.txt', 'b.txt', 'l', 'ü'], array_column($list, 'name'));
        self::assertSame([null, null, 1, 2, null, 0], array_column($list, 'size'));
        self::assertNull($list[5]['mtime']);
        self::assertSame([], $tree->dir('/alpha')['entries'] ?? null);
    }

    public function testEntryLimit(): void
    {
        $nodes = (function (): \Generator {
            for ($i = 0; $i < 100; $i++) {
                yield ['name' => "f$i", 'type' => 'file', 'path' => "/f$i"];
            }
        })();
        self::assertSame('too_large', $this->build(self::chunks($nodes), 50)['state']);
        self::assertFileDoesNotExist($this->dir . '/tree');
        self::assertDirectoryDoesNotExist($this->dir . '/work');
    }

    public function testTamperingAndOtherKeys(): void
    {
        $this->build(self::chunks([['name' => 'geheim', 'type' => 'dir', 'path' => '/geheim'], ['name' => 'x', 'type' => 'file', 'path' => '/geheim/x']]));
        $file = $this->dir . '/tree';
        $raw = (string) file_get_contents($file);
        self::assertStringNotContainsString('geheim', $raw);
        // anderer Hauptschlüssel (key:rotate) bzw. andere Passwortversion → nicht lesbar
        self::assertNull(SnapshotTreeReader::open($file, $this->key(new KeyRing($this->dir . '/keys', 2))));
        self::assertNull(SnapshotTreeReader::open($file, SnapshotTreeKey::derive($this->keys, 7, self::REPO, str_repeat('ab', 32), 2)));
        // ein Bit im Ordner-Stück gekippt → beschädigt
        $bad = $raw;
        $bad[40] = chr(ord($bad[40]) ^ 1);
        file_put_contents($file, $bad);
        $tree = SnapshotTreeReader::open($file, $this->key());
        self::assertNotNull($tree, 'Meta ist unverändert');
        $this->expectException(TreeCorrupt::class);
        foreach (['/', '/geheim'] as $p) {
            $tree->dir($p);
        }
    }

    public function testTruncatedFile(): void
    {
        $this->build(self::chunks([['name' => 'a', 'type' => 'dir', 'path' => '/a']]));
        $raw = (string) file_get_contents($this->dir . '/tree');
        file_put_contents($this->dir . '/tree', substr($raw, 0, -5));
        self::assertNull(SnapshotTreeReader::open($this->dir . '/tree', $this->key()));
        file_put_contents($this->dir . '/tree', '');
        self::assertNull(SnapshotTreeReader::open($this->dir . '/tree', $this->key()));
    }
}
