<?php

declare(strict_types=1);

namespace Polder\Import;

/**
 * Metadaten aus einer Takeout-JSON (Konzept 10.2 Punkt 6). Rein, ohne DB/IO.
 */
final class TakeoutMetadata
{
    /**
     * @param list<string> $people
     */
    public function __construct(
        public readonly ?string $title,
        public readonly ?int $takenTimestamp,
        public readonly ?float $latitude,
        public readonly ?float $longitude,
        public readonly ?float $altitude,
        public readonly ?string $description,
        public readonly bool $favorited,
        public readonly bool $archived,
        public readonly bool $trashed,
        public readonly array $people,
        public readonly ?string $deviceFolder,
    ) {
    }

    /** @param array<string, mixed> $json */
    public static function fromArray(array $json): self
    {
        $title = isset($json['title']) && is_string($json['title']) && $json['title'] !== '' ? $json['title'] : null;
        $desc = isset($json['description']) && is_string($json['description']) && trim($json['description']) !== '' ? $json['description'] : null;

        $ts = null;
        $pt = $json['photoTakenTime'] ?? null;
        if (is_array($pt) && isset($pt['timestamp']) && is_numeric($pt['timestamp']) && (int) $pt['timestamp'] > 0) {
            $ts = (int) $pt['timestamp'];
        }

        // geoDataExif bevorzugt, wenn ≠ 0/0; 0/0 heißt „kein Ort“
        [$lat, $lon, $alt] = [null, null, null];
        foreach (['geoDataExif', 'geoData'] as $key) {
            $g = $json[$key] ?? null;
            if (!is_array($g) || !isset($g['latitude'], $g['longitude']) || !is_numeric($g['latitude']) || !is_numeric($g['longitude'])) {
                continue;
            }
            $la = (float) $g['latitude'];
            $lo = (float) $g['longitude'];
            if (abs($la) < 1e-9 && abs($lo) < 1e-9) {
                continue;
            }
            if (abs($la) > 90 || abs($lo) > 180) {
                continue;
            }
            [$lat, $lon] = [$la, $lo];
            $alt = isset($g['altitude']) && is_numeric($g['altitude']) ? (float) $g['altitude'] : null;
            break;
        }

        $people = [];
        $pl = $json['people'] ?? null;
        if (is_array($pl)) {
            foreach ($pl as $p) {
                if (is_array($p) && isset($p['name']) && is_string($p['name']) && trim($p['name']) !== '') {
                    $people[trim($p['name'])] = true;
                }
            }
        }

        $device = null;
        $o = $json['googlePhotosOrigin'] ?? null;
        if (is_array($o) && isset($o['mobileUpload']) && is_array($o['mobileUpload'])) {
            $f = $o['mobileUpload']['deviceFolder'] ?? null;
            if (is_array($f) && isset($f['localFolderName']) && is_string($f['localFolderName']) && $f['localFolderName'] !== '') {
                $device = $f['localFolderName'];
            }
        }

        return new self(
            $title,
            $ts,
            $lat,
            $lon,
            $alt,
            $desc,
            ($json['favorited'] ?? false) === true,
            ($json['archived'] ?? false) === true,
            ($json['trashed'] ?? false) === true,
            array_map('strval', array_keys($people)),
            $device,
        );
    }
}
