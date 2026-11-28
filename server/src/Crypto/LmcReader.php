<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Liest LMC1-Dateien: Kopf/Metadaten, vollständige Prüfung, Byte-Bereiche (HTTP-Range).
 *
 * Version 2 (geteilte Ablage): $path ist die Kopfdatei, die Chunks stehen in <path>.s<k>. Segmentdateien werden
 * erst beim ersten Zugriff geöffnet (immer nur eine gleichzeitig) und ihre Länge dabei gegen den Kopf geprüft –
 * ein abgeschnittenes oder fremdes Segment fällt so schon beim Öffnen auf, nicht erst am Tag.
 */
final class LmcReader
{
    /** @var resource */
    private $fh;
    private ?string $dek = null;
    private string $fid;
    private string $prefix;
    private int $version;
    private ?int $segmentExp;
    private int $chunkSize;
    private int $plainSize;
    private int $kekVersion;
    private int $bodyOffset;
    /** @var array<string, mixed> */
    private array $meta;
    /** @var resource|null geöffnete Segmentdatei (Version 2) */
    private $segFh = null;
    private int $segIndex = -1;

    public function __construct(private readonly string $path, KeyRing $keys)
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new ReadFailedException("Datei nicht lesbar: $path");
        }
        $this->fh = $fh;
        $fixed = LmcFormat::readExact($fh, LmcFormat::FIXED_HEADER);
        $head = LmcFormat::openHead($fixed, $keys);
        $this->version = $head['version'];
        $this->segmentExp = $head['segment_exp'];
        $this->kekVersion = $head['kek_version'];
        $this->fid = $head['fid'];
        $this->chunkSize = $head['chunk_size'];
        $this->plainSize = $head['plain_size'];
        $this->dek = $head['dek'];
        $this->prefix = $head['prefix'];
        $metaLen = unpack('N', substr($fixed, 124, 4))[1];
        if ($metaLen < LmcFormat::TAG || $metaLen > 16 * 1048576) {
            throw new CryptoException('Ungültige Metadatenlänge');
        }
        $metaCt = LmcFormat::readExact($fh, $metaLen);
        $json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $metaCt,
            LmcFormat::metaAd($fixed),
            $this->prefix . "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF",
            $this->dek,
        );
        if ($json === false) {
            throw new CryptoException('Metadaten beschädigt');
        }
        $this->meta = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $this->bodyOffset = LmcFormat::FIXED_HEADER + $metaLen;
    }

    public function __destruct()
    {
        if ($this->dek !== null) {
            sodium_memzero($this->dek);
        }
        if (is_resource($this->segFh)) {
            fclose($this->segFh);
        }
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    public function fileId(): string
    {
        return Uuid::fromBytes($this->fid);
    }

    public function plainSize(): int
    {
        return $this->plainSize;
    }

    public function kekVersion(): int
    {
        return $this->kekVersion;
    }

    /** Formatversion: 1 = eine Datei, 2 = geteilte Ablage (Kopf + Segmente). */
    public function version(): int
    {
        return $this->version;
    }

    /** Version 2: Segment-Exponent (Chunks je Segment = 2^e); Version 1: null. */
    public function segmentExp(): ?int
    {
        return $this->segmentExp;
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return $this->meta;
    }

    public function chunkCount(): int
    {
        return LmcFormat::chunkCount($this->plainSize, $this->chunkSize);
    }

    public function chunkSize(): int
    {
        return $this->chunkSize;
    }

    /** Version 2: Pfad der Segmentdatei $k (unter demselben Mount wie die Kopfdatei). */
    public function segmentPath(int $k): string
    {
        return $this->path . LmcFormat::segmentSuffix($k);
    }

    public function chunk(int $i): string
    {
        $n = $this->chunkCount();
        if ($i < 0 || $i >= $n) {
            throw new CryptoException("Chunk $i außerhalb des Bereichs");
        }
        $plainLen = $this->plainSize === 0 ? 0 : min($this->chunkSize, $this->plainSize - $i * $this->chunkSize);
        if ($this->segmentExp === null) {
            $fh = $this->fh;
            $offset = $this->bodyOffset + $i * ($this->chunkSize + LmcFormat::TAG);
        } else {
            $k = $i >> $this->segmentExp;
            $fh = $this->segment($k);
            $offset = ($i - ($k << $this->segmentExp)) * ($this->chunkSize + LmcFormat::TAG);
        }
        if (fseek($fh, $offset) !== 0) {
            throw new CryptoException('Positionieren fehlgeschlagen');
        }
        $ct = LmcFormat::readExact($fh, $plainLen + LmcFormat::TAG);
        $last = $i === $n - 1;
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ct,
            $this->fid . pack('J', $i) . ($last ? "\x01" : "\x00"),
            $this->prefix . pack('J', $i),
            $this->dek,
        );
        if ($plain === false) {
            throw new CryptoException("Chunk $i beschädigt oder manipuliert");
        }
        return $plain;
    }

    /**
     * Segmentdatei $k öffnen (vorherige schließen) und ihre Länge prüfen.
     *
     * @return resource
     */
    private function segment(int $k)
    {
        if ($this->segIndex === $k && is_resource($this->segFh)) {
            return $this->segFh;
        }
        if (is_resource($this->segFh)) {
            fclose($this->segFh);
        }
        $this->segFh = null;
        $this->segIndex = -1;
        $path = $this->segmentPath($k);
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new ReadFailedException("Segment $k nicht lesbar: $path");
        }
        $expected = LmcFormat::segmentSize($this->plainSize, $this->chunkSize, (int) $this->segmentExp, $k);
        $stat = fstat($fh);
        if ($stat === false || $stat['size'] !== $expected) {
            fclose($fh);
            throw new CryptoException("Segment $k hat die falsche Länge (abgeschnitten oder angehängt)");
        }
        $this->segFh = $fh;
        $this->segIndex = $k;
        return $fh;
    }

    /**
     * Gibt den Klartext-Bereich [start, end] (inklusive) an $out weiter.
     *
     * @param callable(string): void $out
     */
    public function streamRange(int $start, int $end, callable $out): void
    {
        foreach ($this->iterateRange($start, $end) as $piece) {
            $out($piece);
        }
    }

    /**
     * Wie streamRange(), aber als Generator (Pull-Betrieb, z. B. für HTTP-Antwort-Streams).
     * Es wird immer nur ein Chunk gleichzeitig im Speicher gehalten.
     *
     * @return \Generator<int, string>
     */
    public function iterateRange(int $start, int $end): \Generator
    {
        if ($this->plainSize === 0) {
            return;
        }
        $end = min($end, $this->plainSize - 1);
        if ($start > $end) {
            return;
        }
        $first = intdiv($start, $this->chunkSize);
        $lastChunk = intdiv($end, $this->chunkSize);
        for ($i = $first; $i <= $lastChunk; $i++) {
            $plain = $this->chunk($i);
            $chunkStart = $i * $this->chunkSize;
            $from = max(0, $start - $chunkStart);
            $to = min(strlen($plain) - 1, $end - $chunkStart);
            yield $from === 0 && $to === strlen($plain) - 1 ? $plain : substr($plain, $from, $to - $from + 1);
        }
    }

    /** Entschlüsselt die ganze Datei nach $targetPath (Klartext, z. B. für exiftool/ffmpeg). */
    public function decryptTo(string $targetPath): void
    {
        $out = fopen($targetPath, 'xb');
        if ($out === false) {
            throw new CryptoException("Zieldatei nicht anlegbar: $targetPath");
        }
        try {
            $n = $this->chunkCount();
            for ($i = 0; $i < $n; $i++) {
                LmcFormat::write($out, $this->chunk($i));
            }
            fflush($out);
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($targetPath);
            throw $e;
        }
        fclose($out);
    }

    /**
     * Teilweise entschlüsseln für Werkzeuge bei sehr großen Dateien: $targetPath bekommt die volle Klartextgröße
     * als Datei mit Lücken (sparse, belegt nur die geschriebenen Teile), geschrieben werden nur die ersten $headBytes
     * und die letzten $tailBytes. Lücken lesen sich als Nullbytes – Werkzeuge, die dort lesen, scheitern oder
     * liefern Unsinn; für Standbild am Anfang und MP4/MOV-Index am Ende genügt das.
     *
     * @return int tatsächlich geschriebene Bytes
     */
    public function decryptPartialTo(string $targetPath, int $headBytes, int $tailBytes): int
    {
        $out = fopen($targetPath, 'xb');
        if ($out === false) {
            throw new CryptoException("Zieldatei nicht anlegbar: $targetPath");
        }
        $written = 0;
        try {
            if (!ftruncate($out, $this->plainSize)) {
                throw new CryptoException('Zieldatei nicht vergrößerbar');
            }
            $ranges = [];
            if ($headBytes > 0) {
                $ranges[] = [0, min($this->plainSize, $headBytes) - 1];
            }
            if ($tailBytes > 0) {
                $tailStart = max($ranges === [] ? 0 : $ranges[0][1] + 1, $this->plainSize - $tailBytes);
                if ($tailStart < $this->plainSize) {
                    $ranges[] = [$tailStart, $this->plainSize - 1];
                }
            }
            foreach ($ranges as [$start, $end]) {
                if (fseek($out, $start) !== 0) {
                    throw new CryptoException('Positionieren in der Zieldatei fehlgeschlagen');
                }
                foreach ($this->iterateRange($start, $end) as $piece) {
                    LmcFormat::write($out, $piece);
                    $written += strlen($piece);
                }
            }
            fflush($out);
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($targetPath);
            throw $e;
        }
        fclose($out);
        return $written;
    }

    /**
     * Vollständige Prüfung: jeder Chunk wird entschlüsselt (prüft alle Tags), Dateilänge(n) müssen exakt stimmen.
     *
     * @param (callable(int): void)|null $progress erhält nach jedem Chunk die Zahl der geprüften Chunks (z. B. Heartbeat)
     * @return string SHA-256 (binär) des Klartexts
     */
    public function verifyAll(?callable $progress = null): string
    {
        $hash = hash_init('sha256');
        $n = $this->chunkCount();
        $this->verifyChunks(0, $n, $hash, $progress);
        $this->verifyLayout();
        return hash_final($hash, true);
    }

    /**
     * Chunks [$from, $to) entschlüsseln und in $hash aufnehmen (stückweise Prüfung großer Dateien). Segmentlängen
     * werden beim Öffnen geprüft. Der Aufrufer muss am Ende verifyLayout() aufrufen.
     *
     * @param (callable(int): void)|null $progress
     */
    public function verifyChunks(int $from, int $to, \HashContext $hash, ?callable $progress = null): void
    {
        $to = min($to, $this->chunkCount());
        for ($i = $from; $i < $to; $i++) {
            hash_update($hash, $this->chunk($i));
            if ($progress !== null) {
                $progress($i + 1);
            }
        }
    }

    /**
     * Längen prüfen: Version 1 – Datei exakt Kopf + alle Chunks; Version 2 – Kopfdatei endet nach den Metadaten,
     * jede Segmentdatei hat genau ihre Länge und es gibt kein Segment hinter dem letzten (angehängt).
     */
    public function verifyLayout(): void
    {
        $n = $this->chunkCount();
        $stat = fstat($this->fh);
        if ($this->segmentExp === null) {
            $expectedEnd = $this->bodyOffset + $this->plainSize + $n * LmcFormat::TAG;
            if ($stat === false || $stat['size'] !== $expectedEnd) {
                throw new CryptoException('Dateilänge stimmt nicht (abgeschnitten oder angehängt)');
            }
            return;
        }
        if ($stat === false || $stat['size'] !== $this->bodyOffset) {
            throw new CryptoException('Länge der Kopfdatei stimmt nicht');
        }
        $count = LmcFormat::segmentCount($this->plainSize, $this->chunkSize, $this->segmentExp);
        for ($k = 0; $k < $count; $k++) {
            $p = $this->segmentPath($k);
            clearstatcache(true, $p);
            $size = @filesize($p);
            if ($size === false) {
                throw new ReadFailedException("Segment $k fehlt");
            }
            if ($size !== LmcFormat::segmentSize($this->plainSize, $this->chunkSize, $this->segmentExp, $k)) {
                throw new CryptoException("Segment $k hat die falsche Länge (abgeschnitten oder angehängt)");
            }
        }
        clearstatcache(true, $this->segmentPath($count));
        if (file_exists($this->segmentPath($count))) {
            throw new CryptoException('Segment hinter dem letzten gefunden (angehängt)');
        }
    }
}
