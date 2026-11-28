<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Crypto\LmcFormat;

/**
 * Schreibt Klartext stückweise als verschlüsselte Segmentdateien (LMC1 Version 2) auf eine Storage Box.
 *
 * Push-Betrieb: push() nimmt beliebig große Stücke, verschlüsselt je Chunk (1 MiB) und schreibt in die offene
 * Arbeitsdatei <schlüssel>.s<k>.<zufall>.part; ist ein Segment voll (2^e Chunks) bzw. die Datei zu Ende, wird es
 * abgeschlossen (fsync, close, umbenennen) und seine Länge auf der Box geprüft. Im Speicher liegt höchstens ein
 * Chunk. Der Beginn ($offset) muss auf einer Segmentgrenze liegen.
 *
 * Ein Segment wird nur dann ein zweites Mal geschrieben, wenn ein früherer Versuch nicht bestätigt wurde
 * (Abbruch vor dem Datenbank-Vermerk). Gleicher Klartext ergibt dann byte-gleiches Chiffrat (gleicher DEK, gleiche
 * Nonce): kein Schlüsselstrom wird mit anderem Inhalt wiederverwendet, solange der Client dieselben Bytes sendet –
 * andernfalls scheitert der Upload ohnehin an der SHA-256-Prüfung (docs/KONZEPT.md Abschnitt 15).
 */
final class DirectSegmentWriter
{
    private readonly int $chunkSize;
    private readonly int $perSegment;
    private readonly int $chunks;
    private string $buf = '';
    /** @var resource|null */
    private $fh = null;
    private string $tmp = '';
    private int $segment;
    private int $chunkIndex;
    private int $segmentChunks = 0;
    private int $offset;
    /** @var list<int> in diesem Schreiber abgeschlossene Segmente */
    private array $committed = [];

    /**
     * @param array{fid: string, prefix: string, dek: string, plain_size: int, chunk_size: int, segment_exp: int|null} $head
     */
    public function __construct(
        private readonly StorageBox $box,
        private readonly string $storageKey,
        private readonly array $head,
        int $offset,
    ) {
        if ($head['segment_exp'] === null) {
            throw new \InvalidArgumentException('Kein Kopf der geteilten Ablage');
        }
        $this->chunkSize = $head['chunk_size'];
        $this->perSegment = 1 << $head['segment_exp'];
        $this->chunks = LmcFormat::chunkCount($head['plain_size'], $this->chunkSize);
        $segBytes = $this->chunkSize * $this->perSegment;
        if ($offset < 0 || $offset % $segBytes !== 0 || $offset > $head['plain_size']) {
            throw new \InvalidArgumentException('Beginn liegt nicht auf einer Segmentgrenze');
        }
        $this->offset = $offset;
        $this->segment = intdiv($offset, $segBytes);
        $this->chunkIndex = $this->segment * $this->perSegment;
    }

    /** Klartext-Position (Bytes ab Dateianfang), bis zu der angenommen wurde. */
    public function offset(): int
    {
        return $this->offset;
    }

    /** @return list<int> abgeschlossene Segmente */
    public function committed(): array
    {
        return $this->committed;
    }

    /** Ist gerade ein Segment angefangen (nicht abgeschlossen)? */
    public function hasOpenSegment(): bool
    {
        return $this->fh !== null || $this->buf !== '';
    }

    public function push(string $data): void
    {
        if ($this->offset + strlen($data) > $this->head['plain_size']) {
            throw new StorageException('Mehr Daten als angekündigt');
        }
        $this->offset += strlen($data);
        $this->buf .= $data;
        while (strlen($this->buf) >= $this->chunkSize) {
            $this->writeChunk(substr($this->buf, 0, $this->chunkSize));
            $this->buf = (string) substr($this->buf, $this->chunkSize);
        }
        if ($this->offset === $this->head['plain_size'] && $this->chunkIndex < $this->chunks) {
            // letzter (kürzerer) Chunk; bei Größe 0 ein leerer Chunk
            $this->writeChunk($this->buf);
            $this->buf = '';
        }
    }

    /** Offenes, unvollständiges Segment verwerfen (Fehler, Abbruch). */
    public function abort(): void
    {
        if ($this->fh !== null) {
            $this->box->abortWrite($this->fh, $this->tmp);
        }
        $this->fh = null;
        $this->buf = '';
    }

    private function writeChunk(string $plain): void
    {
        if ($this->fh === null) {
            [$this->fh, $this->tmp] = $this->box->beginWrite(StorageBox::segmentKey($this->storageKey, $this->segment));
            $this->segmentChunks = 0;
        }
        $i = $this->chunkIndex;
        $ct = LmcFormat::encryptChunk($this->head['dek'], $this->head['fid'], $this->head['prefix'], $i, $i === $this->chunks - 1, $plain);
        try {
            LmcFormat::write($this->fh, $ct);
        } catch (\Throwable $e) {
            $this->abort();
            throw new StorageException('Schreiben auf die Storage Box fehlgeschlagen: ' . $e->getMessage(), 0, $e);
        }
        $this->chunkIndex++;
        $this->segmentChunks++;
        if ($this->segmentChunks === $this->perSegment || $this->chunkIndex === $this->chunks) {
            $this->commitSegment();
        }
    }

    private function commitSegment(): void
    {
        $fh = $this->fh;
        $this->fh = null;
        if ($fh === null) {
            return;
        }
        $key = StorageBox::segmentKey($this->storageKey, $this->segment);
        try {
            $path = $this->box->commitWrite($fh, $this->tmp, $key, true);
        } catch (\Throwable $e) {
            $this->box->abortWrite($fh, $this->tmp);
            throw $e instanceof StorageException ? $e : new StorageException('Segment nicht gespeichert: ' . $e->getMessage(), 0, $e);
        }
        // Grobe Kontrolle gleich nach dem Schreiben (die eigentliche Prüfung liest später über den Prüf-Mount zurück)
        clearstatcache(true, $path);
        $expected = LmcFormat::segmentSize($this->head['plain_size'], $this->chunkSize, (int) $this->head['segment_exp'], $this->segment);
        $actual = @filesize($path);
        if ($actual !== $expected) {
            @unlink($path);
            throw new StorageException("Segment {$this->segment} auf der Storage Box hat die falsche Länge ($actual statt $expected)");
        }
        $this->committed[] = $this->segment;
        $this->segment++;
    }
}
