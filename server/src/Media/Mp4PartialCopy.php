<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Crypto\CryptoException;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\LmcReader;

/**
 * Gezielte Teil-Entschlüsselung sehr großer MP4/MOV-Videos (auch Insta360 .insv) für Metadaten und Standbild.
 *
 * Die Arbeitsdatei hat die volle Klartextgröße und bleibt lückenhaft (sparse); entschlüsselt werden nur ganze
 * Chunks (LMC1, 1 MiB) mit, in dieser Reihenfolge:
 *   1. den Köpfen der Top-Level-Boxen (ftyp, mdat – auch 64-Bit-Größe –, moov, free, uuid …; je Box ein Chunk),
 *      kleine Boxen außer Mediendaten und Füllboxen ganz,
 *   2. dem Insta360-Anhang hinter dem moov, soweit Insta360Trailer ihn liest (Fußzeile, Eintragsköpfe vom Ende her,
 *      Metadateneintrag – nicht die oft > 100 MB großen Bewegungsdaten),
 *   3. dem vollständigen moov (Dauer, Maße, Codec, Spuren, Spherical-Boxen; bei langen Videos mehrere MB),
 *   4. den Proben (Bild, Ton) der ersten WINDOW_SECONDS Sekunden jeder Spur ab dem vorangehenden Schlüsselbild –
 *      genug für das Standbild von PreviewGenerator (Sprung auf VIDEO_SEEK_SECONDS, beide Linsenspuren) und ffprobe,
 *   5. so weit das Budget reicht: Anfang und Ende wie beim bisherigen Verfahren.
 * Alles zusammen höchstens $maxBytes. Was davon nicht ins Budget passt, fehlt (Lücke); passt schon das moov nicht
 * hinein oder ist der Aufbau unlesbar, gibt es eine Mp4Exception (der Aufrufer nimmt dann Anfang/Ende).
 *
 * Bereits geschriebene Chunks liest die Klasse aus der Arbeitsdatei zurück (jeder Chunk wird höchstens einmal
 * entschlüsselt).
 */
final class Mp4PartialCopy
{
    public const WINDOW_SECONDS = PreviewGenerator::VIDEO_SEEK_SECONDS + 2.0;
    /** größte moov-Box, die zum Bestimmen der Proben in den Speicher gelesen wird */
    private const MAX_MOOV_PARSE = 64 * 1048576;
    /** kleine Top-Level-Boxen (ftyp, uuid, meta …) ganz übernehmen – außer Mediendaten und Füllboxen */
    private const SMALL_BOX = 4 * 1048576;
    private const SKIP_BOXES = ['mdat', 'moof', 'free', 'skip', 'wide'];

    /** @var resource */
    private $fh;
    private int $size;
    private int $chunkSize;
    /** @var array<int, true> geschriebene Chunks */
    private array $written = [];
    private int $bytes = 0;

    private function __construct(private readonly LmcReader $reader, private readonly int $maxBytes, string $target)
    {
        $fh = fopen($target, 'x+b');
        if ($fh === false) {
            throw new CryptoException("Zieldatei nicht anlegbar: $target");
        }
        $this->fh = $fh;
        $this->size = $reader->plainSize();
        $this->chunkSize = $reader->chunkSize();
        if (!ftruncate($fh, $this->size)) {
            fclose($fh);
            throw new CryptoException('Zieldatei nicht vergrößerbar');
        }
    }

    /**
     * @return array{bytes: int, moov: int, frames: bool, insta360: bool}|null geschriebene Bytes, Größe des moov,
     *         Proben des Fensters vollständig, Insta360-Anhang gefunden; null = kein MP4/MOV (Zieldatei entfernt)
     * @throws Mp4Exception MP4-Aufbau unlesbar oder Budget reicht nicht (Zieldatei ist dann entfernt)
     */
    public static function write(LmcReader $reader, string $target, int $headBytes, int $tailBytes, int $maxBytes): ?array
    {
        $copy = new self($reader, $maxBytes, $target);
        try {
            $result = $copy->run($headBytes, $tailBytes);
            if ($result !== null && !fflush($copy->fh)) {
                throw new CryptoException('Zieldatei nicht schreibbar');
            }
        } catch (\Throwable $e) {
            fclose($copy->fh);
            @unlink($target);
            throw $e;
        }
        fclose($copy->fh);
        if ($result === null) {
            @unlink($target);
        }
        return $result;
    }

    /** @return array{bytes: int, moov: int, frames: bool, insta360: bool}|null */
    private function run(int $headBytes, int $tailBytes): ?array
    {
        $read = fn (int $offset, int $length): string => $this->read($offset, $length);
        if (!Mp4Boxes::looksLikeMp4($this->read(0, 16))) {
            return null;
        }
        $exact = fn (int $offset, int $length): ?string => strlen($s = $this->read($offset, $length)) === $length ? $s : null;
        $end = $this->size;
        $trailer = Insta360Trailer::length($exact, $this->size);
        if ($trailer !== null) {
            $end -= $trailer;
            Insta360Trailer::readWith($exact, $this->size);
        }
        $moov = null;
        foreach (Mp4Boxes::topLevel($read, $end) as $box) {
            if ($box['type'] === 'moov' && $moov === null) {
                $moov = $box;
            } elseif (!in_array($box['type'], self::SKIP_BOXES, true) && $box['size'] <= self::SMALL_BOX) {
                $this->ensure($box['offset'], $box['offset'] + $box['size']);
            }
        }
        if ($moov === null) {
            throw new Mp4Exception('Keine moov-Box');
        }
        if (!$this->ensure($moov['offset'], $moov['offset'] + $moov['size'])) {
            throw new Mp4Exception(sprintf('moov (%d Bytes) passt nicht ins Budget', $moov['size']));
        }
        $frames = false;
        if ($moov['size'] <= self::MAX_MOOV_PARSE) {
            try {
                $ranges = Mp4Boxes::sampleRanges($this->read($moov['offset'], $moov['size']), self::WINDOW_SECONDS, $this->maxBytes);
            } catch (Mp4Exception) {
                // Probentabellen unlesbar: Metadaten aus dem moov gehen trotzdem, das Standbild nur, wenn es vorn steht
                $ranges = [];
            }
            $frames = $ranges !== [];
            foreach ($ranges as [$from, $to]) {
                if (!$this->ensure(max(0, $from), min($this->size, $to))) {
                    // Budget reicht nicht für alles: wenigstens ab dem Schlüsselbild (Standbild bei 0 s)
                    $this->fill(max(0, $from), min($this->size, $to));
                    $frames = false;
                }
            }
        }
        $this->fill(0, min($this->size, $headBytes));
        $this->fill(max(0, $this->size - $tailBytes), $this->size);
        return ['bytes' => $this->bytes, 'moov' => $moov['size'], 'frames' => $frames, 'insta360' => $trailer !== null];
    }

    /** $length Bytes ab $offset (am Dateiende kürzer); fehlende Chunks werden entschlüsselt und geschrieben. */
    private function read(int $offset, int $length): string
    {
        $end = min($this->size, $offset + $length);
        if ($offset < 0 || $offset >= $end) {
            return '';
        }
        $out = '';
        for ($i = intdiv($offset, $this->chunkSize); $i * $this->chunkSize < $end; $i++) {
            $chunk = $this->chunk($i, true);
            $base = $i * $this->chunkSize;
            $from = max(0, $offset - $base);
            $out .= substr($chunk, $from, min(strlen($chunk), $end - $base) - $from);
        }
        return $out;
    }

    /** Bereich [$start, $end) vollständig in der Arbeitsdatei – nur, wenn alles ins Budget passt. */
    private function ensure(int $start, int $end): bool
    {
        if ($start >= $end) {
            return true;
        }
        $missing = 0;
        $last = intdiv($end - 1, $this->chunkSize);
        for ($i = intdiv($start, $this->chunkSize); $i <= $last; $i++) {
            if (!isset($this->written[$i])) {
                $missing += $this->chunkLength($i);
            }
        }
        if ($this->bytes + $missing > $this->maxBytes) {
            return false;
        }
        for ($i = intdiv($start, $this->chunkSize); $i <= $last; $i++) {
            $this->chunk($i, false);
        }
        return true;
    }

    /** Bereich [$start, $end) von vorn, so weit das Budget reicht. */
    private function fill(int $start, int $end): void
    {
        if ($start >= $end) {
            return;
        }
        $last = intdiv($end - 1, $this->chunkSize);
        for ($i = intdiv($start, $this->chunkSize); $i <= $last; $i++) {
            if (!isset($this->written[$i]) && $this->bytes + $this->chunkLength($i) > $this->maxBytes) {
                return;
            }
            $this->chunk($i, false);
        }
    }

    /** Chunk $i sicherstellen; mit $want dessen Klartext (aus der Arbeitsdatei, falls schon geschrieben). */
    private function chunk(int $i, bool $want): string
    {
        $base = $i * $this->chunkSize;
        if (isset($this->written[$i])) {
            if (!$want) {
                return '';
            }
            if (fseek($this->fh, $base) !== 0) {
                throw new CryptoException('Positionieren in der Zieldatei fehlgeschlagen');
            }
            return LmcFormat::readExact($this->fh, $this->chunkLength($i));
        }
        $len = $this->chunkLength($i);
        if ($this->bytes + $len > $this->maxBytes) {
            throw new Mp4Exception('Budget für die Teil-Entschlüsselung erschöpft');
        }
        $plain = $this->reader->chunk($i);
        if (fseek($this->fh, $base) !== 0) {
            throw new CryptoException('Positionieren in der Zieldatei fehlgeschlagen');
        }
        LmcFormat::write($this->fh, $plain);
        $this->written[$i] = true;
        $this->bytes += strlen($plain);
        return $plain;
    }

    private function chunkLength(int $i): int
    {
        return max(0, min($this->chunkSize, $this->size - $i * $this->chunkSize));
    }
}
