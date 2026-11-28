<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Polder\Notify\Notifier;
use Polder\Storage\SpoolRelease;
use Psr\Log\LoggerInterface;

/**
 * Job „media.extract“ (Queue media): technische Metadaten aus der Datei lesen und fehlende
 * Felder ergänzen, 360°-Projektion erkennen (Projection); danach RAW+JPEG-Paare und Insta360-Dateien
 * (LRV → Original, Export → Original) verknüpfen. Payload „redetect“: nur die Projektion neu bestimmen
 * (auch bei schon gelesenen Metadaten; CLI media:projection-scan), dazu noch unbekannte Maße/Dauer ergänzen und
 * eine fehlende Vorschau einplanen (z. B. sehr große Videos, deren Index früher nicht lesbar war).
 *
 * Aufnahmedatum: EXIF mit Zeitzone hat Vorrang vor upload/mediastore/file. EXIF ohne Zeitzone ersetzt
 * nur unsichere Angaben (upload/file) und wird dabei in DEFAULT_TIMEZONE gedeutet; sonst wird daraus
 * höchstens der Offset abgeleitet. Takeout-Medien (json): EXIF mit Offset gewinnt nur, wenn es höchstens
 * JSON_TOLERANCE Sekunden vom JSON-Zeitpunkt abweicht – größere Abweichung heißt, das Datum wurde in
 * Google Fotos korrigiert; dann bleibt der JSON-Zeitpunkt und nur der Offset wird übernommen.
 *
 * Ändern sich Datum/Offset, folgen die Vorschauen in den neuen Monat (PreviewPeriods).
 * Sandbox startet nicht → Infrastrukturfehler: nichts markieren, später erneut, Alarm.
 * Quelle fehlt bei erreichbarer Box → Wiederholung mit gezähltem Versuch (endet nach max_attempts).
 */
final class MediaExtractHandler implements JobHandler
{
    public const JSON_TOLERANCE = 300;

    public function __construct(
        private readonly Database $db,
        private readonly PlainFileProvider $files,
        private readonly MetadataExtractor $extractor,
        private readonly RawPairLinker $linker,
        private readonly LoggerInterface $log,
        private readonly PreviewPeriods $periods,
        private readonly SpoolRelease $spoolRelease,
        private readonly Notifier $notifier,
        private readonly Config $config,
        private readonly Insta360Linker $insta360,
        private readonly ProjectionPreviews $projectionPreviews,
    ) {
    }

    public function handle(array $payload): void
    {
        $mediaId = (string) ($payload['media_id'] ?? '');
        $media = $this->db->one('SELECT * FROM media WHERE id = ?', [$mediaId]);
        if ($media === null) {
            return;
        }
        $redetect = (bool) ($payload['redetect'] ?? false);
        if (!$media['metadata_extracted'] || $redetect) {
            // Nur ein inhaltlicher Fehler (Werkzeug liefert nichts/scheitert an der Datei) gilt als
            // „erledigt“. Fehlt die Quelle oder ist die Box weg → später erneut, nichts markieren.
            $contentError = null;
            try {
                $found = $this->files->with($media, function (string $path) use ($media, &$contentError): array {
                    try {
                        $result = $this->extractor->extract($path, (string) $media['media_type']);
                    } catch (SandboxUnavailableException $e) {
                        throw $e;
                    } catch (\Throwable $e) {
                        $contentError = $e;
                        $result = [];
                    }
                    clearstatcache(true, $path);
                    if (!is_file($path)) {
                        // Spool-Datei wurde währenddessen gespeichert und entfernt → später von der Box
                        throw new RetryLater('Quelldatei während des Lesens entfernt', 60);
                    }
                    return $result;
                });
            } catch (RetryLater $e) {
                throw $e;
            } catch (SandboxUnavailableException $e) {
                self::sandboxAlarm($this->notifier, $this->log, $e);
                throw new RetryLater('Sandbox für Medienwerkzeuge nicht startbar', 600);
            } catch (\Throwable $e) {
                $this->log->warning('Quelle für Metadaten nicht verfügbar – später erneut', ['media' => $mediaId, 'error' => $e->getMessage()]);
                // Bessert sich meist nicht von selbst: gezählter Versuch, nach max_attempts endgültig fehlgeschlagen
                throw new RetryLater('Quelldatei nicht verfügbar', 1800, true);
            }
            if ($contentError !== null) {
                // Defekte/unbekannte Datei: nicht endlos wiederholen
                $this->log->warning('Metadaten nicht lesbar', ['media' => $mediaId, 'error' => $contentError->getMessage()]);
            }
            if ($redetect && $media['metadata_extracted']) {
                // Nur mit lesbarer Datei: eine unlesbare darf die bisher erkannte Projektion nicht löschen
                if ($contentError === null) {
                    $this->applyProjection($media, $found);
                    $this->projectionPreviews->ensureMissing($mediaId);
                }
            } elseif ($this->apply($media, $found)) {
                $this->periods->follow($mediaId);
            }
            if ($redetect) {
                // Neuerkennung (media:projection-scan): Clients holen das Medium in jedem Fall neu – auch wenn sich
                // nichts geändert hat (z. B. App-Spiegel aus der Zeit vor den 360°-Feldern)
                $this->db->exec(
                    "INSERT INTO changes (user_id, entity, entity_id, op) SELECT user_id, 'media', id, 'upsert' FROM media WHERE id = ?",
                    [$mediaId],
                );
            }
        }
        $links = $this->linker->link($mediaId);
        if ($links > 0) {
            $this->log->info('RAW+JPEG verknüpft', ['media' => $mediaId, 'links' => $links]);
        }
        $links = $this->insta360->link($mediaId);
        if ($links > 0) {
            $this->log->info('Insta360-Dateien verknüpft', ['media' => $mediaId, 'links' => $links]);
        }
        $this->spoolRelease->releaseForMedia($mediaId);
    }

    /** Entprellter kritischer Alarm: Sandbox startet nicht (gemeinsam für extract/ensure/Import). */
    public static function sandboxAlarm(Notifier $notifier, LoggerInterface $log, \Throwable $e): void
    {
        $log->critical('Sandbox für Medienwerkzeuge startet nicht', ['error' => $e->getMessage()]);
        $notifier->send(
            Notifier::CRITICAL,
            'Sandbox für Medienwerkzeuge startet nicht',
            'bubblewrap kann Medienwerkzeuge nicht starten; Metadaten und Vorschauen pausieren (nichts wird als defekt markiert). '
            . 'Details im Log (MEDIA_TOOL_SANDBOX, User-Namespaces, AppArmor).',
            'sandbox-unavailable',
            3600,
        );
    }

    /**
     * @param array<string, mixed> $media
     * @param array<string, mixed> $found
     * @return bool true, wenn sich Aufnahmezeitpunkt oder Offset geändert haben
     */
    public function apply(array $media, array $found): bool
    {
        $set = ['metadata_extracted' => true];
        foreach (['width', 'height', 'duration_ms'] as $k) {
            if ($media[$k] === null && isset($found[$k]) && (int) $found[$k] > 0) {
                $set[$k] = (int) $found[$k];
            }
        }
        if ($media['latitude'] === null && $media['longitude'] === null && isset($found['latitude'], $found['longitude'])) {
            $set['latitude'] = (float) $found['latitude'];
            $set['longitude'] = (float) $found['longitude'];
            if ($media['altitude'] === null && isset($found['altitude'])) {
                $set['altitude'] = (float) $found['altitude'];
            }
        }
        $time = $this->takenAt($media, $found);
        $set += $time;
        $set += $this->codecChange($media, $found);

        $cols = [];
        $params = [];
        foreach ($set as $k => $v) {
            $cols[] = "$k = :$k";
            $params[$k] = $v;
        }
        $params['id'] = $media['id'];
        $this->db->exec('UPDATE media SET ' . implode(', ', $cols) . ' WHERE id = :id', $params);
        $this->updateProjection($media, $found);

        $changed = false;
        if (isset($time['taken_at'])) {
            $changed = (new \DateTimeImmutable((string) $time['taken_at']))->getTimestamp() !== (new \DateTimeImmutable((string) $media['taken_at']))->getTimestamp();
        }
        if (array_key_exists('taken_at_offset_min', $time)) {
            $old = $media['taken_at_offset_min'] === null ? null : (int) $media['taken_at_offset_min'];
            $changed = $changed || $old !== $time['taken_at_offset_min'];
        }
        return $changed;
    }

    /**
     * Nur die 360°-Felder aktualisieren (erneute Erkennung), dazu Codec, Maße und Dauer, solange unbekannt.
     *
     * @param array<string, mixed> $media
     * @param array<string, mixed> $found
     */
    public function applyProjection(array $media, array $found): void
    {
        $set = $this->codecChange($media, $found);
        foreach (['width', 'height', 'duration_ms'] as $k) {
            if (($media[$k] ?? null) === null && isset($found[$k]) && (int) $found[$k] > 0) {
                $set[$k] = (int) $found[$k];
            }
        }
        if ($set !== []) {
            $cols = [];
            foreach (array_keys($set) as $k) {
                $cols[] = "$k = :$k";
            }
            $this->db->exec('UPDATE media SET ' . implode(', ', $cols) . ' WHERE id = :id', $set + ['id' => $media['id']]);
        }
        $this->updateProjection($media, $found);
    }

    /**
     * Erkannte Projektion speichern. Nur unter der Bedingung „nicht manuell“ in derselben Anweisung: ein PATCH
     * zwischen Lesen und Schreiben dieses Jobs bleibt so erhalten. Danach folgen die Vorschauen (ProjectionPreviews).
     *
     * @param array<string, mixed> $media
     * @param array<string, mixed> $found
     */
    private function updateProjection(array $media, array $found): void
    {
        $set = $this->projectionChanges($media, $found);
        if ($set === []) {
            return;
        }
        $cols = [];
        foreach (array_keys($set) as $k) {
            $cols[] = "$k = :$k";
        }
        $n = $this->db->exec(
            'UPDATE media SET ' . implode(', ', $cols) . " WHERE id = :id AND projection_source IS DISTINCT FROM 'manual'",
            $set + ['id' => $media['id']],
        );
        if ($n > 0) {
            $this->projectionPreviews->afterChange($media);
        }
    }

    /**
     * Videocodec der ersten Videospur (nur, solange unbekannt).
     *
     * @param array<string, mixed> $media
     * @param array<string, mixed> $found
     * @return array<string, mixed>
     */
    private function codecChange(array $media, array $found): array
    {
        if (isset($found['video_codec']) && is_string($found['video_codec']) && ($media['video_codec'] ?? null) === null) {
            return ['video_codec' => $found['video_codec']];
        }
        return [];
    }

    /**
     * Projektion; eine manuell gesetzte Projektion (PATCH) bleibt unverändert. Ohne Bildmaße und Spurdaten (Datei
     * nicht lesbar, Werkzeug lieferte nichts) bleibt die bisherige Erkennung stehen.
     *
     * @param array<string, mixed> $media
     * @param array<string, mixed> $found
     * @return array<string, mixed>
     */
    private function projectionChanges(array $media, array $found): array
    {
        if (($media['projection_source'] ?? null) === 'manual' || !self::hasFrameData($found)) {
            return [];
        }
        $set = [];
        $p = Projection::detect((string) ($media['file_ext'] ?? ''), (string) $media['media_type'], $found, Projection::defaults($this->config));
        if ($p === null) {
            if (($media['projection'] ?? null) !== null) {
                $set += ['projection' => null, 'projection_source' => null, 'projection_params' => null];
            }
            return $set;
        }
        $set['projection'] = $p['projection'];
        $set['projection_source'] = $p['source'];
        $set['projection_params'] = json_encode($p['params'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (($p['params']['layout'] ?? null) === 'two_tracks' && isset($found['width'], $found['height'])) {
            // Gesamtbild beider Linsenspuren (ffprobe meldet sonst nur die erste Spur)
            $set['width'] = (int) $found['width'];
            $set['height'] = (int) $found['height'];
        }
        return $set;
    }

    /**
     * Liefert das Werkzeug Bildmaße bzw. Spurdaten? Ohne sie ist keine Projektion bestimmbar (auch für Dateien).
     *
     * @param array<string, mixed> $found
     */
    public static function hasFrameData(array $found): bool
    {
        $streams = $found['video_streams'] ?? null;
        if (is_array($streams) && $streams !== []) {
            return true;
        }
        return (int) ($found['width'] ?? 0) > 0 && (int) ($found['height'] ?? 0) > 0;
    }

    /**
     * @param array<string, mixed> $media
     * @param array<string, mixed> $found
     * @return array<string, mixed>
     */
    private function takenAt(array $media, array $found): array
    {
        $source = (string) $media['taken_at_source'];
        $offset = $media['taken_at_offset_min'] === null ? null : (int) $media['taken_at_offset_min'];
        $current = new \DateTimeImmutable((string) $media['taken_at']);
        $weak = in_array($source, ['upload', 'file'], true);

        $local = $found['exif_local'] ?? null;
        $exifOffset = $found['exif_offset_min'] ?? null;
        if (is_string($local) && is_int($exifOffset)) {
            $utc = MetadataExtractor::toUtc($local, $exifOffset);
            if ($source === 'json' && abs((new \DateTimeImmutable($utc))->getTimestamp() - $current->getTimestamp()) > self::JSON_TOLERANCE) {
                // In Google Fotos korrigiertes Datum: Zeitpunkt aus dem JSON behalten, nur die Zeitzone übernehmen
                return $offset === null ? ['taken_at_offset_min' => $exifOffset] : [];
            }
            return ['taken_at' => $utc, 'taken_at_offset_min' => $exifOffset, 'taken_at_source' => 'exif'];
        }
        if ($media['media_type'] === 'video' && isset($found['utc']) && $weak) {
            return ['taken_at' => (string) $found['utc'], 'taken_at_source' => 'exif'];
        }
        if (is_string($local)) {
            if ($weak) {
                $utc = $offset !== null
                    ? MetadataExtractor::toUtc($local, $offset)
                    // Ortszeit ohne Zeitzone: in der Standardzeitzone deuten (nicht als UTC)
                    : MetadataExtractor::localToUtcIn($local, (string) $this->config->get('DEFAULT_TIMEZONE', 'Europe/Berlin'));
                return ['taken_at' => $utc, 'taken_at_source' => 'exif'];
            }
            if ($offset === null) {
                // Offset ableiten: Ortszeit (EXIF) − bekannter UTC-Zeitpunkt, falls plausibel
                $diff = (int) round(((new \DateTimeImmutable($local, new \DateTimeZone('UTC')))->getTimestamp() - $current->getTimestamp()) / 60);
                if (abs($diff) <= 14 * 60 && $diff % 15 === 0) {
                    return ['taken_at_offset_min' => $diff];
                }
            }
        }
        return [];
    }
}
