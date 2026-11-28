<?php

declare(strict_types=1);

namespace Polder\Playback;

use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Http\ApiException;
use Polder\Media\MediaPresenter;

/**
 * Vom PC erzeugte Abspielversionen (playback_versions, Migration 0022): eine je Original-Version (Datei) bzw. Medium,
 * gespeichert als eigener Blob-Typ „playback“ (LMC1 wie Originale). Angelegt werden sie beim Abschluss eines
 * Proxy-Job-Uploads (ProxyJobs::completeUpload); gelöscht per Trigger, sobald die Original-Version nicht mehr aktuell
 * ist oder Datei/Version/Medium endgültig gelöscht werden (Blob → storage.delete).
 *
 * Dateien: FileNode.preview.playback (Polder\Files\FilePlaybacks), Medien: Media.playback mit source „generated“.
 */
final class PlaybackVersions
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Einträge „generated“ für Media.playback je Medium (Medien des Nutzers).
     *
     * @param list<string> $mediaIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function forMedia(int $userId, array $mediaIds): array
    {
        if ($mediaIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT id, media_id, mime, size, width, height, video_codec, projection, projection_params
             FROM playback_versions WHERE user_id = ? AND media_id = ANY(?::uuid[])',
            [$userId, Sql::uuidArray($mediaIds)],
        ) as $p) {
            $out[(string) $p['media_id']][] = [
                'source' => 'generated',
                'id' => (string) $p['id'],
                'mediaId' => (string) $p['media_id'],
                'mimeType' => (string) $p['mime'],
                'size' => (int) $p['size'],
                'width' => (int) $p['width'],
                'height' => (int) $p['height'],
                'videoCodec' => (string) $p['video_codec'],
                'projection' => (string) $p['projection'],
                'projectionParams' => MediaPresenter::projectionParams($p['projection_params']),
            ];
        }
        return $out;
    }

    /**
     * Erzeugte Abspielversion eines Mediums (Medium bereits auf den Nutzer geprüft) zum Ausliefern.
     *
     * @return array<string, mixed> id, blob_id, size, sha_hex, mime
     */
    public function forMediaPlayback(int $userId, string $mediaId, string $playbackId): array
    {
        return $this->db->one(
            "SELECT id, blob_id, size, encode(sha256, 'hex') AS sha_hex, mime FROM playback_versions
             WHERE id = ? AND media_id = ? AND user_id = ?",
            [$playbackId, $mediaId, $userId],
        ) ?? throw ApiException::notFound();
    }

    /**
     * Metadaten für den verschlüsselten Kopf eines Abspielversions-Blobs (Wiederherstellung ohne DB übergeht ihn: die
     * Abspielversion lässt sich jederzeit neu erzeugen).
     *
     * @return array<string, mixed>
     */
    public static function headerMeta(Database $db, string $blobId): array
    {
        $p = $db->one(
            "SELECT p.target, p.file_version_id, p.media_id, encode(p.sha256, 'hex') AS sha_hex, p.size, u.google_sub
             FROM playback_versions p JOIN users u ON u.id = p.user_id WHERE p.blob_id = ?",
            [$blobId],
        );
        return ['v' => 1, 'kind' => 'playback', 'blob_id' => $blobId] + ($p === null ? [] : [
            'user' => ['google_sub' => $p['google_sub']],
            'target' => $p['target'],
            'file_version_id' => $p['file_version_id'],
            'media_id' => $p['media_id'],
            'sha256' => $p['sha_hex'],
            'size' => $p['size'],
        ]);
    }
}
