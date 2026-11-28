<?php

declare(strict_types=1);

namespace Polder\Backup;

/**
 * Liest eine Datei des Ordnerbaum-Zwischenspeichers (Format siehe SnapshotTreeBuilder). Je Ordner: Binärsuche im
 * Blockverzeichnis (Meta-Stück), ein Indexblock, ein Ordner-Stück – entschlüsselt wird nur, was gebraucht wird.
 * Jede Unstimmigkeit (Länge, Entschlüsselung, Pfad im Stück) gilt als beschädigt (TreeCorrupt).
 */
final class SnapshotTreeReader
{
    private const MAX_CHUNK = 256 * 1048576;

    /** @var list<array{first: string, offset: int, length: int, records: int}> */
    private array $blocks = [];
    /** @var array<int, string> entschlüsselte Indexblöcke */
    private array $blockCache = [];
    private int $entries = 0;

    /** @param resource $fh */
    private function __construct(private $fh, private readonly SnapshotTreeKey $key, private readonly int $size)
    {
    }

    /** Zahl der Knoten im Snapshot (wie beim Aufbau gezählt). */
    public function entries(): int
    {
        return $this->entries;
    }

    public function __destruct()
    {
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    /** Datei öffnen; null = fehlt, falsches Format oder andere Bindung. */
    public static function open(string $file, SnapshotTreeKey $key): ?self
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return null;
        }
        $st = fstat($fh);
        $size = is_array($st) ? (int) $st['size'] : 0;
        if ($size < 8 + 12 || fread($fh, 8) !== $key->header()) {
            fclose($fh);
            return null;
        }
        $reader = new self($fh, $key, $size);
        try {
            $reader->loadMeta();
        } catch (TreeCorrupt) {
            return null;
        }
        return $reader;
    }

    /**
     * Einträge eines Ordners (sortiert wie ls). null = kein Ordner im Snapshot; ['count' => n, 'entries' => null] =
     * Ordner mit mehr als SnapshotTreeBuilder::MAX_DIR_ENTRIES Einträgen (nicht gespeichert).
     *
     * @return array{count: int, entries: ?list<array{name: string, type: string, size: ?int, mtime: ?string}>}|null
     * @throws TreeCorrupt
     */
    public function dir(string $path, bool $withEntries = true): ?array
    {
        $rec = $this->find($this->key->dirHash($path));
        if ($rec === null) {
            return null;
        }
        if ($rec['length'] === 0 || !$withEntries) {
            return ['count' => $rec['count'], 'entries' => null];
        }
        $sealed = $this->read($rec['offset'], $rec['length']);
        $plain = $this->key->open($sealed, 'd', $this->key->dirHash($path));
        $plain = $plain === null ? false : @gzinflate($plain);
        if (!is_string($plain) || strlen($plain) < 6) {
            throw new TreeCorrupt();
        }
        $l = (int) unpack('n', $plain)[1];
        // Pfad im Stück muss genau der gesuchte sein (schließt auch Hash-Kollisionen aus)
        if (substr($plain, 2, $l) !== $path) {
            throw new TreeCorrupt();
        }
        $count = (int) unpack('N', $plain, 2 + $l)[1];
        $pos = 6 + $l;
        $end = strlen($plain);
        $types = array_flip(SnapshotTreeBuilder::TYPE_CODES);
        $entries = [];
        while ($pos < $end) {
            if ($pos + 19 > $end) {
                throw new TreeCorrupt();
            }
            $h = unpack('Ctype/Jsize/Jmtime/nlen', $plain, $pos);
            if (!is_array($h) || !isset($types[$h['type']]) || $pos + 19 + $h['len'] > $end) {
                throw new TreeCorrupt();
            }
            $type = $types[$h['type']];
            $entries[] = [
                'name' => substr($plain, $pos + 19, $h['len']),
                'type' => $type,
                'size' => $type === 'file' ? (int) $h['size'] : null,
                'mtime' => $h['mtime'] === SnapshotTreeBuilder::NO_MTIME ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $h['mtime']),
            ];
            $pos += 19 + $h['len'];
        }
        if (count($entries) !== $count || $count !== $rec['count']) {
            throw new TreeCorrupt();
        }
        return ['count' => $count, 'entries' => $entries];
    }

    /** @throws TreeCorrupt */
    private function loadMeta(): void
    {
        $tail = $this->read($this->size - 12, 12);
        $t = unpack('Joffset/Nlength', $tail);
        if (!is_array($t) || $t['offset'] < 8 || $t['offset'] + $t['length'] !== $this->size - 12) {
            throw new TreeCorrupt();
        }
        $meta = $this->key->open($this->read((int) $t['offset'], (int) $t['length']), 'm');
        if ($meta === null || strlen($meta) < 12) {
            throw new TreeCorrupt();
        }
        $h = (array) unpack('Ndirs/Nentries/Nblocks', $meta);
        if (strlen($meta) !== 12 + (int) $h['blocks'] * 32) {
            throw new TreeCorrupt();
        }
        for ($i = 0; $i < (int) $h['blocks']; $i++) {
            $p = 12 + $i * 32;
            $b = (array) unpack('Joffset/Nlength/Nrecords', $meta, $p + 16);
            $this->blocks[] = ['first' => substr($meta, $p, 16), 'offset' => (int) $b['offset'], 'length' => (int) $b['length'], 'records' => (int) $b['records']];
        }
        $this->entries = (int) $h['entries'];
    }

    /**
     * Indexsatz zu einem Hash (Binärsuche über Blöcke, dann im Block).
     *
     * @return array{offset: int, length: int, count: int}|null
     * @throws TreeCorrupt
     */
    private function find(string $hash): ?array
    {
        $lo = 0;
        $hi = count($this->blocks) - 1;
        $blk = -1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if (strcmp($this->blocks[$mid]['first'], $hash) <= 0) {
                $blk = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($blk < 0) {
            return null;
        }
        $data = $this->blockCache[$blk] ??= $this->loadBlock($blk);
        $lo = 0;
        $hi = $this->blocks[$blk]['records'] - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $cmp = strcmp(substr($data, $mid * 32, 16), $hash);
            if ($cmp === 0) {
                $r = (array) unpack('Joffset/Nlength/Ncount', $data, $mid * 32 + 16);
                return ['offset' => (int) $r['offset'], 'length' => (int) $r['length'], 'count' => (int) $r['count']];
            }
            if ($cmp < 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        return null;
    }

    /** @throws TreeCorrupt */
    private function loadBlock(int $i): string
    {
        $b = $this->blocks[$i];
        $data = $this->key->open($this->read($b['offset'], $b['length']), 'i', pack('N', $i));
        if ($data === null || strlen($data) !== $b['records'] * 32) {
            throw new TreeCorrupt();
        }
        return $data;
    }

    /** @throws TreeCorrupt */
    private function read(int $offset, int $length): string
    {
        if ($offset < 0 || $length <= 0 || $length > self::MAX_CHUNK || $offset + $length > $this->size || fseek($this->fh, $offset) !== 0) {
            throw new TreeCorrupt();
        }
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($this->fh, $length - strlen($data));
            if ($part === false || $part === '') {
                throw new TreeCorrupt();
            }
            $data .= $part;
        }
        return $data;
    }
}
