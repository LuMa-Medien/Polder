<?php

declare(strict_types=1);

namespace Polder\Backup;

/**
 * Baut die Datei des Ordnerbaum-Zwischenspeichers aus der Ausgabe von „restic ls --recursive --json“ – gestreamt und
 * mit begrenztem Speicher, auch bei Millionen Einträgen.
 *
 * Ablauf:
 *   1. Zeilen lesen; jeder Knoten wird als Satz in einen von BUCKETS Eimern geschrieben (Eimer = erste Bits des
 *      Pfad-Hashes seines Elternordners; Ordner zusätzlich mit ihrem eigenen Pfad unter ihrem eigenen Hash). Die
 *      Eimer liegen als temporäre Dateien im Cache-Ordner, mit einem nur im Speicher gehaltenen Einmalschlüssel
 *      verschlüsselt (bricht der Prozess ab, bleibt nur unlesbarer Abfall, den sweep() entfernt).
 *   2. Eimer der Reihe nach: Einträge je Ordner zählen, Ordner nach Hash sortieren und in Runden zu höchstens
 *      ROUND_ENTRIES Einträgen einsammeln, je Ordner sortiert (Ordner zuerst, dann Name wie SnapshotBrowser::ls)
 *      als eigenes Stück verschlüsseln. Da die Eimer nach den ersten Hash-Bits geordnet sind, entsteht der Index
 *      von selbst sortiert.
 *
 * Dateiformat (alle Zahlen Big Endian):
 *   Kopf (8, Klartext)   „LBT1“ ‖ Format (1) ‖ KEK-Version (2) ‖ 0
 *   Ordner-Stück „d“     versiegelt(deflate(u16 Pfadlänge ‖ Pfad ‖ u32 Anzahl ‖ Einträge)), AD mit dem Pfad-Hash;
 *                        Eintrag = u8 Typ (0 dir, 1 file, 2 symlink) ‖ u64 Größe ‖ i64 mtime (Unix, MIN = keine)
 *                        ‖ u16 Namenslänge ‖ Name
 *   Indexblock „i“       versiegelt(bis INDEX_BLOCK Sätze: Hash (16) ‖ u64 Offset ‖ u32 Länge ‖ u32 Anzahl)), AD mit
 *                        der Blocknummer; Länge 0 = Ordner mit mehr als MAX_DIR_ENTRIES Einträgen (nicht gespeichert)
 *   Meta-Stück „m“       versiegelt(u32 Ordner ‖ u32 Einträge ‖ u32 Blöcke ‖ je Block: erster Hash ‖ u64 Offset
 *                        ‖ u32 Länge ‖ u32 Sätze)
 *   Schluss (12)         u64 Offset ‖ u32 Länge des Meta-Stücks
 *
 * Zwei Ordner mit gleichem Pfad-Hash (praktisch ausgeschlossen, 128 Bit mit geheimem Schlüssel) brechen den Aufbau
 * ab; der Leser vergleicht zusätzlich den gespeicherten Pfad.
 */
final class SnapshotTreeBuilder
{
    public const MAX_DIR_ENTRIES = 100_000;
    public const INDEX_BLOCK = 2048;
    private const BUCKETS = 64;
    private const BUCKET_FLUSH = 65536;
    private const ROUND_ENTRIES = 100_000;
    private const MAX_LINE = 1_048_576;
    private const MAX_PATH = 4096;
    public const TYPE_CODES = ['dir' => 0, 'file' => 1, 'symlink' => 2];
    public const NO_MTIME = PHP_INT_MIN;

    /** @var array<int, string> */
    private array $buffers = [];
    /** @var array<int, resource> */
    private array $handles = [];
    /** @var array<int, int> */
    private array $seq = [];
    private string $tmpKey = '';
    private string $workDir = '';
    /** @var resource|null */
    private $out = null;
    private int $offset = 0;
    private string $indexBuf = '';
    private int $indexRecords = 0;
    /** @var list<string> */
    private array $blocks = [];

    public function __construct(private readonly SnapshotTreeKey $key, private readonly int $maxEntries)
    {
    }

    /**
     * Datei schreiben. $chunks = Standardausgabe von restic in beliebigen Stücken.
     *
     * @param iterable<string> $chunks
     * @return array{state: 'ready'|'too_large', entries: int, dirs: int, bytes: int}
     */
    public function build(iterable $chunks, string $target, string $workDir): array
    {
        $this->workDir = $workDir;
        $this->tmpKey = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        if (!@mkdir($workDir, 0770) && !is_dir($workDir)) {
            throw new \RuntimeException('Arbeitsordner des Ordnerbaums nicht anlegbar');
        }
        try {
            $count = $this->collect($chunks);
            if ($count === null) {
                return ['state' => 'too_large', 'entries' => $this->maxEntries + 1, 'dirs' => 0, 'bytes' => 0];
            }
            $out = @fopen($target, 'xb');
            if ($out === false) {
                throw new \RuntimeException('Ordnerbaum nicht schreibbar');
            }
            $this->out = $out;
            $this->write($this->key->header());
            $dirs = 0;
            for ($b = 0; $b < self::BUCKETS; $b++) {
                $dirs += $this->emitBucket($b);
            }
            $this->flushIndex();
            $meta = pack('NNN', $dirs, $count, count($this->blocks)) . implode('', $this->blocks);
            $sealed = $this->key->seal($meta, 'm');
            $metaOffset = $this->offset;
            $this->write($sealed);
            $this->write(pack('JN', $metaOffset, strlen($sealed)));
            if (!fflush($out) || !fclose($out)) {
                throw new \RuntimeException('Ordnerbaum nicht schreibbar');
            }
            $this->out = null;
            return ['state' => 'ready', 'entries' => $count, 'dirs' => $dirs, 'bytes' => $this->offset];
        } finally {
            if ($this->out !== null) {
                fclose($this->out);
                $this->out = null;
            }
            $this->cleanup();
        }
    }

    /**
     * Phase 1: Zeilen in Eimer verteilen. null = mehr als maxEntries Knoten.
     *
     * @param iterable<string> $chunks
     */
    private function collect(iterable $chunks): ?int
    {
        $count = 0;
        $rest = '';
        $this->add($this->key->dirHash('/'), 'D' . pack('n', 1) . '/');
        foreach ($chunks as $chunk) {
            $rest .= $chunk;
            $start = 0;
            while (($nl = strpos($rest, "\n", $start)) !== false) {
                $line = substr($rest, $start, $nl - $start);
                $start = $nl + 1;
                if ($this->node($line) && ++$count > $this->maxEntries) {
                    return null;
                }
            }
            $rest = substr($rest, $start);
            if (strlen($rest) > self::MAX_LINE) {
                throw new \RuntimeException('restic ls: Zeile zu lang');
            }
        }
        if ($this->node($rest) && ++$count > $this->maxEntries) {
            return null;
        }
        for ($b = 0; $b < self::BUCKETS; $b++) {
            $this->flushBucket($b);
        }
        return $count;
    }

    /** Eine Zeile verarbeiten; true = Knoten (zählt für die Grenze). */
    private function node(string $line): bool
    {
        $line = trim($line);
        if ($line === '' || $line[0] !== '{') {
            return false;
        }
        $r = json_decode($line, true);
        if (!is_array($r) || ($r['struct_type'] ?? $r['message_type'] ?? null) !== 'node' || !is_string($r['path'] ?? null)
            || !is_string($r['name'] ?? null)) {
            return false;
        }
        $path = $r['path'];
        $name = $r['name'];
        $type = is_string($r['type'] ?? null) ? $r['type'] : '';
        if (!isset(self::TYPE_CODES[$type]) || $name === '' || strlen($name) > 65535 || $path === '' || $path[0] !== '/') {
            // Geräte, FIFOs, Sockets: zählen für die Grenze, erscheinen aber nicht in der Liste (wie ls)
            return true;
        }
        $mtime = self::NO_MTIME;
        if (is_string($r['mtime'] ?? null) && $r['mtime'] !== '') {
            try {
                $mtime = (new \DateTimeImmutable($r['mtime']))->getTimestamp();
            } catch (\Exception) {
                $mtime = self::NO_MTIME;
            }
        }
        $size = $type === 'file' ? max(0, (int) ($r['size'] ?? 0)) : 0;
        $this->add($this->key->dirHash(self::parent($path)), 'E' . pack('CJJn', self::TYPE_CODES[$type], $size, $mtime, strlen($name)) . $name);
        if ($type === 'dir' && strlen($path) <= self::MAX_PATH) {
            $this->add($this->key->dirHash($path), 'D' . pack('n', strlen($path)) . $path);
        }
        return true;
    }

    private function add(string $hash, string $record): void
    {
        $b = ord($hash[0]) >> 2;
        $this->buffers[$b] = ($this->buffers[$b] ?? '') . $hash . $record;
        if (strlen($this->buffers[$b]) >= self::BUCKET_FLUSH) {
            $this->flushBucket($b);
        }
    }

    private function flushBucket(int $b): void
    {
        $data = $this->buffers[$b] ?? '';
        if ($data === '') {
            return;
        }
        if (!isset($this->handles[$b])) {
            $h = @fopen($this->workDir . '/' . $b, 'xb');
            if ($h === false) {
                throw new \RuntimeException('Arbeitsdatei des Ordnerbaums nicht anlegbar');
            }
            $this->handles[$b] = $h;
            $this->seq[$b] = 0;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $box = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($data, pack('nN', $b, $this->seq[$b]++), $nonce, $this->tmpKey);
        if (@fwrite($this->handles[$b], pack('N', strlen($box)) . $box) !== 4 + strlen($box)) {
            throw new \RuntimeException('Arbeitsdatei des Ordnerbaums nicht schreibbar (Platte voll?)');
        }
        $this->buffers[$b] = '';
    }

    /**
     * Sätze eines Eimers nacheinander liefern: [Hash, Art, Rest].
     *
     * @return \Generator<int, array{0: string, 1: string, 2: string}>
     */
    private function records(int $b): \Generator
    {
        if (!isset($this->handles[$b])) {
            return;
        }
        fflush($this->handles[$b]);
        $seq = 0;
        $file = $this->workDir . '/' . $b;
        $in = @fopen($file, 'rb');
        if ($in === false) {
            throw new \RuntimeException('Arbeitsdatei des Ordnerbaums nicht lesbar');
        }
        try {
            while (($len = fread($in, 4)) !== false && strlen($len) === 4) {
                $n = (int) unpack('N', $len)[1];
                $box = $n > 0 ? fread($in, $n) : '';
                if (!is_string($box) || strlen($box) !== $n) {
                    throw new \RuntimeException('Arbeitsdatei des Ordnerbaums beschädigt');
                }
                $nb = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
                $data = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($box, $nb), pack('nN', $b, $seq++), substr($box, 0, $nb), $this->tmpKey);
                if ($data === false) {
                    throw new \RuntimeException('Arbeitsdatei des Ordnerbaums beschädigt');
                }
                $pos = 0;
                $end = strlen($data);
                while ($pos < $end) {
                    $hash = substr($data, $pos, 16);
                    $kind = $data[$pos + 16];
                    $pos += 17;
                    if ($kind === 'D') {
                        $l = (int) unpack('n', $data, $pos)[1];
                        yield [$hash, 'D', substr($data, $pos + 2, $l)];
                        $pos += 2 + $l;
                    } else {
                        $l = (int) unpack('n', $data, $pos + 17)[1];
                        yield [$hash, 'E', substr($data, $pos, 19 + $l)];
                        $pos += 19 + $l;
                    }
                }
            }
        } finally {
            fclose($in);
        }
    }

    /** Phase 2 für einen Eimer: Ordner-Stücke und Indexsätze schreiben. Liefert die Zahl der Ordner. */
    private function emitBucket(int $b): int
    {
        // Schlüssel mit Präfix „h“: rein numerische Binär-Hashes würden sonst zu int-Schlüsseln
        $paths = [];
        $counts = [];
        foreach ($this->records($b) as [$hash, $kind, $rest]) {
            $k = 'h' . $hash;
            if ($kind === 'D') {
                if (isset($paths[$k]) && $paths[$k] !== $rest) {
                    throw new \RuntimeException('Hash-Kollision im Ordnerbaum');
                }
                $paths[$k] = $rest;
            } else {
                $counts[$k] = ($counts[$k] ?? 0) + 1;
            }
        }
        if ($paths === []) {
            return 0;
        }
        ksort($paths, SORT_STRING);
        // Runden: aufeinanderfolgende Ordner, zusammen höchstens ROUND_ENTRIES Einträge (zu große werden nicht gesammelt)
        $round = [];
        $inRound = 0;
        foreach ($paths as $k => $path) {
            $n = $counts[$k] ?? 0;
            $take = $n <= self::MAX_DIR_ENTRIES ? $n : 0;
            if ($round !== [] && $inRound + $take > self::ROUND_ENTRIES) {
                $this->emitRound($b, $round, $paths, $counts);
                $round = [];
                $inRound = 0;
            }
            $round[$k] = true;
            $inRound += $take;
        }
        // $paths ist nicht leer, also auch die letzte Runde
        $this->emitRound($b, $round, $paths, $counts);
        return count($paths);
    }

    /**
     * @param array<string, true> $round
     * @param array<string, string> $paths
     * @param array<string, int> $counts
     */
    private function emitRound(int $b, array $round, array $paths, array $counts): void
    {
        $groups = [];
        $collect = false;
        foreach ($round as $k => $_) {
            if (($counts[$k] ?? 0) > 0 && $counts[$k] <= self::MAX_DIR_ENTRIES) {
                $collect = true;
                $groups[$k] = [];
            }
        }
        if ($collect) {
            foreach ($this->records($b) as [$hash, $kind, $rest]) {
                if ($kind === 'E' && isset($groups['h' . $hash])) {
                    $groups['h' . $hash][] = $rest;
                }
            }
        }
        foreach ($round as $k => $_) {
            $hash = substr($k, 1);
            $n = $counts[$k] ?? 0;
            if ($n > self::MAX_DIR_ENTRIES) {
                $this->indexRecord($hash, 0, 0, $n);
                continue;
            }
            $body = self::sortedEntries($groups[$k] ?? []);
            unset($groups[$k]);
            $plain = pack('n', strlen($paths[$k])) . $paths[$k] . pack('N', $n) . $body;
            $sealed = $this->key->seal((string) gzdeflate($plain, 6), 'd', $hash);
            $offset = $this->offset;
            $this->write($sealed);
            $this->indexRecord($hash, $offset, strlen($sealed), $n);
        }
    }

    /**
     * Einträge sortieren wie SnapshotBrowser::ls: Ordner zuerst, dann Name ohne Groß-/Kleinschreibung (stabil).
     *
     * @param list<string> $records
     */
    private static function sortedEntries(array $records): string
    {
        if (count($records) < 2) {
            return implode('', $records);
        }
        $keys = [];
        foreach ($records as $i => $r) {
            $keys[$i] = [ord($r[0]) !== self::TYPE_CODES['dir'], mb_strtolower(substr($r, 19))];
        }
        $order = array_keys($records);
        usort($order, fn (int $a, int $b): int => ($keys[$a] <=> $keys[$b]) ?: $a <=> $b);
        $out = '';
        foreach ($order as $i) {
            $out .= $records[$i];
        }
        return $out;
    }

    private function indexRecord(string $hash, int $offset, int $length, int $count): void
    {
        if ($this->indexRecords === 0) {
            $this->blocks[] = $hash; // erster Hash des Blocks, Rest folgt in flushIndex()
        }
        $this->indexBuf .= $hash . pack('JNN', $offset, $length, $count);
        if (++$this->indexRecords >= self::INDEX_BLOCK) {
            $this->flushIndex();
        }
    }

    private function flushIndex(): void
    {
        if ($this->indexRecords === 0) {
            return;
        }
        $n = count($this->blocks) - 1;
        $sealed = $this->key->seal($this->indexBuf, 'i', pack('N', $n));
        $offset = $this->offset;
        $this->write($sealed);
        $this->blocks[$n] .= pack('JNN', $offset, strlen($sealed), $this->indexRecords);
        $this->indexBuf = '';
        $this->indexRecords = 0;
    }

    private function write(string $data): void
    {
        if ($this->out === null || @fwrite($this->out, $data) !== strlen($data)) {
            throw new \RuntimeException('Ordnerbaum nicht schreibbar (Platte voll?)');
        }
        $this->offset += strlen($data);
    }

    private function cleanup(): void
    {
        foreach ($this->handles as $b => $h) {
            fclose($h);
            @unlink($this->workDir . '/' . $b);
        }
        $this->handles = [];
        $this->buffers = [];
        @rmdir($this->workDir);
        $this->tmpKey = '';
    }

    public static function parent(string $path): string
    {
        $p = strrpos($path, '/');
        return $p === false || $p === 0 ? '/' : substr($path, 0, $p);
    }
}
