<?php

declare(strict_types=1);

namespace Polder\Upload;

use Polder\Http\Input;
use Polder\Http\Time;
use Polder\Media\MediaTypes;

/**
 * Geprüfter Inhalt von POST /uploads (camelCase wie in der API) und die Abbildung auf
 * die Felder von IngestService (snake_case).
 *
 * Streng sind nur die Pflichtfelder (sha256, size > 0, source.originalFilename). Unplausible
 * optionale meta-Felder (z. B. Koordinaten außerhalb, Offset außerhalb ±900 min, negative Dauer)
 * werden verworfen (in $dropped vermerkt) statt den Upload mit 422 abzulehnen – die Datei ist wichtiger
 * als ihre Metadaten. Ein Dateiname mit Pfadanteil („/“ oder „\“) wird auf den Basisnamen gekürzt.
 */
final class UploadRequest
{
    /** 1 TiB: sehr große Dateien gehen im Direktmodus ohne Spool-Kopie auf die Box (Grenze ist deren Platz). */
    public const MAX_SIZE = 1_099_511_627_776;

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $meta
     * @param list<string> $dropped verworfene optionale Felder (nur Feldnamen, fürs Log)
     */
    public function __construct(
        public readonly string $sha256Hex,
        public readonly int $size,
        public readonly array $source,
        public readonly array $meta,
        public readonly array $dropped = [],
    ) {
    }

    /** „DCIM/Camera/IMG_1.jpg“ bzw. „C:\x\IMG_1.jpg“ → „IMG_1.jpg“ */
    public static function baseName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $p = strrpos($name, '/');
        return trim($p === false ? $name : substr($name, $p + 1));
    }

    public static function fromInput(Input $in): self
    {
        $sha = $in->string('sha256', true, 64, '/^[0-9a-fA-F]{64}$/');
        $size = $in->int('size', true, 1, self::MAX_SIZE);

        $s = $in->object('source', true);
        $rawName = $s->raw('originalFilename');
        if (is_string($rawName)) {
            $s = new Input(['originalFilename' => self::baseName($rawName)] + (array) $in->raw('source'));
        }
        $source = [
            'originalFilename' => $s->string('originalFilename', true, 255, '#^[^/\\\\]+$#'),
            'relativePath' => $s->string('relativePath', false, 1024),
            'bucketDisplayName' => $s->string('bucketDisplayName', false, 255),
            'ownerPackageName' => $s->string('ownerPackageName', false, 255),
            'mediastoreId' => $s->int('mediastoreId', false, 0),
            'dateAdded' => $s->int('dateAdded', false, 0, 32503680000),
            'dateModified' => $s->int('dateModified', false, 0, 32503680000),
            'deviceName' => $s->string('deviceName', false, 200),
        ];
        $in->merge('source', $s);

        $m = $in->object('meta');
        $dropped = [];
        // optionale Felder nachsichtig: unplausibel → verwerfen statt 422
        $lenient = static function (string $key, mixed $value) use ($m, &$dropped): mixed {
            if ($m->takeError($key) !== null) {
                $dropped[] = $key;
                return null;
            }
            return $value;
        };
        $takenAt = $lenient('takenAt', $m->timestamp('takenAt'));
        $meta = [
            'mediaType' => $lenient('mediaType', $m->enum('mediaType', ['image', 'video'])),
            'mimeType' => $lenient('mimeType', $m->string('mimeType', false, 100, '#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i')),
            'width' => $lenient('width', $m->int('width', false, 1, 1_000_000)),
            'height' => $lenient('height', $m->int('height', false, 1, 1_000_000)),
            'durationMs' => $lenient('durationMs', $m->int('durationMs', false, 0, 864_000_000)),
            'takenAt' => $takenAt instanceof \DateTimeImmutable ? $takenAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP') : null,
            'takenAtOffsetMin' => $lenient('takenAtOffsetMin', $m->int('takenAtOffsetMin', false, -900, 900)),
            'takenAtSource' => $lenient('takenAtSource', $m->enum('takenAtSource', ['exif', 'json', 'mediastore', 'file', 'upload'])),
            'latitude' => $lenient('latitude', $m->float('latitude', -90, 90)),
            'longitude' => $lenient('longitude', $m->float('longitude', -180, 180)),
            'altitude' => $lenient('altitude', $m->float('altitude', -20000, 100000)),
            'isFavorite' => $lenient('isFavorite', $m->bool('isFavorite')),
        ];
        // Breite/Höhe nur als Paar, Koordinaten nur als Paar
        foreach ([['width', 'height'], ['latitude', 'longitude']] as [$a, $b]) {
            if (($meta[$a] === null) !== ($meta[$b] === null)) {
                $dropped[] = $meta[$a] === null ? $b : $a;
                $meta[$a] = $meta[$b] = null;
            }
        }
        if ($meta['latitude'] === null) {
            $meta['altitude'] = null;
        }
        $in->merge('meta', $m);

        $filename = (string) $source['originalFilename'];
        if ($filename !== '' && $meta['mediaType'] === null && MediaTypes::typeForExt(MediaTypes::ext($filename)) === null) {
            $in->addError('source.originalFilename', 'err.file_type_not_supported');
        }
        $in->validate();

        return new self(
            strtolower((string) $sha),
            (int) $size,
            array_filter($source, fn ($v) => $v !== null),
            array_filter($meta, fn ($v) => $v !== null),
            array_values(array_unique($dropped)),
        );
    }

    /** @return array{source: array<string, mixed>, meta: array<string, mixed>} */
    public function toMetadata(): array
    {
        return ['source' => $this->source, 'meta' => $this->meta];
    }

    /**
     * Metadaten (camelCase aus uploads.metadata) → IngestService-Felder.
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function ingestMeta(array $meta, array $source): array
    {
        $filename = (string) ($source['originalFilename'] ?? '');
        $ext = MediaTypes::ext($filename);
        $out = [
            // Insta360-Formate kennt das Gerät meist nicht (MIME application/octet-stream): Art und Typ aus der Endung
            'media_type' => MediaTypes::isCamera360($ext) ? MediaTypes::typeForExt($ext) : ($meta['mediaType'] ?? MediaTypes::typeForExt($ext)),
            'mime' => MediaTypes::isCamera360($ext) ? MediaTypes::mimeForExt($ext) : ($meta['mimeType'] ?? MediaTypes::mimeForExt($ext)),
            'is_raw' => MediaTypes::isRaw($ext),
            'file_ext' => $ext !== '' ? $ext : null,
            'width' => $meta['width'] ?? null,
            'height' => $meta['height'] ?? null,
            'duration_ms' => $meta['durationMs'] ?? null,
            'taken_at_offset_min' => $meta['takenAtOffsetMin'] ?? null,
            'latitude' => $meta['latitude'] ?? null,
            'longitude' => $meta['longitude'] ?? null,
            'altitude' => $meta['altitude'] ?? null,
            'is_favorite' => (bool) ($meta['isFavorite'] ?? false),
        ];
        // Aufnahmedatum ist Pflicht: App-Angabe → Änderungsdatum der Datei → jetzt
        if (isset($meta['takenAt']) && Time::parse((string) $meta['takenAt']) !== null) {
            $out['taken_at'] = (string) $meta['takenAt'];
            $out['taken_at_source'] = $meta['takenAtSource'] ?? 'upload';
        } elseif (isset($source['dateModified']) && (int) $source['dateModified'] > 0) {
            $out['taken_at'] = Time::fromUnix((int) $source['dateModified']);
            $out['taken_at_source'] = 'mediastore';
        } else {
            $out['taken_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $out['taken_at_source'] = 'upload';
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function ingestSource(array $source, ?string $sessionDeviceName): array
    {
        return [
            'origin' => 'device',
            'original_filename' => (string) ($source['originalFilename'] ?? ''),
            'relative_path' => $source['relativePath'] ?? null,
            'bucket_display_name' => $source['bucketDisplayName'] ?? null,
            'owner_package_name' => $source['ownerPackageName'] ?? null,
            'mediastore_id' => $source['mediastoreId'] ?? null,
            'mediastore_date_added' => $source['dateAdded'] ?? null,
            'mediastore_date_modified' => $source['dateModified'] ?? null,
            'device_name' => $source['deviceName'] ?? $sessionDeviceName,
        ];
    }
}
