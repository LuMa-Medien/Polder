<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Media\ExternalTool;
use Polder\Media\SandboxUnavailableException;
use Polder\Media\ToolWorkdir;

/**
 * Aufnahmedatum aus EXIF/QuickTime per exiftool (nur für Takeout-Dateien ohne JSON).
 * Kommt mit Nicht-Bildern und defekten Dateien klar (liefert dann null).
 *
 * exiftool läuft über ExternalTool (Sandbox wie alle Medienwerkzeuge) in einem eigenen
 * Arbeitsverzeichnis neben der Eingabe; die Eingabe ist dort nur lesbar eingebunden.
 * EXIF-Ortszeit ohne Offset wird in $assumeTimezone (DEFAULT_TIMEZONE) gedeutet; der Offset
 * bleibt „unbekannt“ (null).
 */
class ExifDateProbe
{
    public function __construct(
        private readonly string $exiftool = 'exiftool',
        private readonly int $timeoutSeconds = 60,
        private readonly ?string $assumeTimezone = null,
    ) {
    }

    /**
     * @return array{taken_at: string, offset_min: int|null}|null taken_at als UTC-ISO-8601
     * @throws SandboxUnavailableException Sandbox startet nicht (Infrastruktur, nicht die Datei)
     */
    public function probe(string $path): ?array
    {
        try {
            $out = ToolWorkdir::with(dirname($path), $path, '', function (string $dir, string $src): string {
                $r = ExternalTool::run([
                    $this->exiftool, '-j', '-d', '%Y-%m-%dT%H:%M:%S',
                    '-DateTimeOriginal', '-OffsetTimeOriginal', '-CreateDate', '-OffsetTimeDigitized', '-MediaCreateDate', '-TrackCreateDate',
                    '--', $src,
                ], $this->timeoutSeconds, null, [$src]);
                return $r['stdout'];
            });
        } catch (SandboxUnavailableException $e) {
            throw $e;
        } catch (\RuntimeException) {
            return null; // Werkzeug fehlt/Zeitlimit: wie „kein Datum“
        }
        return self::parse($out, $this->assumeTimezone);
    }

    /** @return array{taken_at: string, offset_min: int|null}|null */
    public static function parse(string $exiftoolJson, ?string $assumeTimezone = null): ?array
    {
        $data = json_decode($exiftoolJson, true);
        if (!is_array($data) || !isset($data[0]) || !is_array($data[0])) {
            return null;
        }
        $r = $data[0];
        foreach ([['DateTimeOriginal', 'OffsetTimeOriginal'], ['CreateDate', 'OffsetTimeDigitized'], ['MediaCreateDate', null], ['TrackCreateDate', null]] as [$dateTag, $offTag]) {
            $v = $r[$dateTag] ?? null;
            if (!is_string($v) || preg_match('/^(\d{4})-\d\d-\d\dT\d\d:\d\d:\d\d$/', $v, $m) !== 1 || (int) $m[1] < 1971) {
                continue;
            }
            $offset = null;
            if ($offTag !== null && isset($r[$offTag]) && is_string($r[$offTag])
                && preg_match('/^([+-])(\d{2}):(\d{2})$/', trim($r[$offTag]), $o) === 1) {
                $offset = ($o[1] === '-' ? -1 : 1) * ((int) $o[2] * 60 + (int) $o[3]);
            }
            // QuickTime-Daten (MediaCreateDate/TrackCreateDate) sind laut Spezifikation UTC
            $isUtc = $offTag === null;
            try {
                $tz = !$isUtc && $offset === null && $assumeTimezone !== null ? new \DateTimeZone($assumeTimezone) : new \DateTimeZone('UTC');
                $dt = new \DateTimeImmutable($v, $tz);
            } catch (\Exception) {
                continue;
            }
            if ($offset !== null) {
                $dt = $dt->modify(($offset >= 0 ? '-' : '+') . abs($offset) . ' minutes');
            }
            return ['taken_at' => $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), 'offset_min' => $offset];
        }
        return null;
    }
}
