<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Media\MediaPresenter;
use Polder\Media\Projection;

/**
 * Abspielversionen von 360°-Videos in „Dateien“ (docs/API.md „360°-Abspielversionen“): die LRV der Kamera im selben
 * Ordner (Zuordnung file_nodes.lrv_node_id, Trigger der Migration 0022) und die vom PC erzeugte Version
 * (playback_versions, Polder\Playback\PlaybackVersions). Beide stehen in FileNode.preview.playback – nur bei Dateien mit
 * erkannter Projektion, sonst []. Die Spalten liefert FileRepository (COLUMNS/JOINS).
 */
final class FilePlaybacks
{
    public const MIME = 'video/mp4';

    /** Zusätzliche Spalten in FileRepository::SELECT */
    public const COLUMNS = 'lrv.id AS playback_lrv_id, lrv.size AS playback_lrv_size,
            lfp.width AS playback_lrv_width, lfp.height AS playback_lrv_height, lfp.video_codec AS playback_lrv_video_codec,
            lfp.projection AS playback_lrv_projection, lfp.projection_params AS playback_lrv_projection_params,
            pb.id AS playback_gen_id, pb.size AS playback_gen_size, pb.mime AS playback_gen_mime, pb.width AS playback_gen_width,
            pb.height AS playback_gen_height, pb.video_codec AS playback_gen_video_codec, pb.projection AS playback_gen_projection,
            pb.projection_params AS playback_gen_projection_params';

    /**
     * LRV nur, wenn sie (noch) im selben Ordner liegt und im gleichen Papierkorb-Zustand ist wie das Original; erzeugte
     * Version nur zur aktuellen Version.
     */
    public const JOINS = "LEFT JOIN file_nodes lrv ON lrv.id = n.lrv_node_id AND lrv.kind = 'file' AND lrv.owner_id = n.owner_id
            AND lrv.parent_id IS NOT DISTINCT FROM n.parent_id AND (lrv.trashed_at IS NULL) = (n.trashed_at IS NULL)
        LEFT JOIN file_versions lv ON lv.id = lrv.current_version_id
        LEFT JOIN file_previews lfp ON lfp.blob_id = lv.blob_id
        LEFT JOIN playback_versions pb ON pb.file_version_id = n.current_version_id";

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Liste preview.playback aus einer Zeile von FileRepository. $preview = bereits gebautes preview-Feld (ohne
     * Projektion → []).
     *
     * @param array<string, mixed> $r
     * @param array<string, mixed> $preview
     * @return list<array<string, mixed>>
     */
    public static function present(array $r, array $preview, bool $withCodec = true): array
    {
        if (($preview['projection'] ?? null) === null) {
            return [];
        }
        $out = [];
        if (isset($r['playback_lrv_id'])) {
            if (isset($r['playback_lrv_projection'])) {
                $projection = (string) $r['playback_lrv_projection'];
                $params = MediaPresenter::projectionParams($r['playback_lrv_projection_params'] ?? null);
            } else {
                // Vorschau der LRV steht noch aus: wie die Kamera sie schreibt (beide Kreise nebeneinander), Parameter
                // wie beim Original
                $projection = Projection::DUAL_FISHEYE;
                $params = is_array($preview['projectionParams'] ?? null) ? $preview['projectionParams'] : [];
                if ($preview['projection'] !== Projection::DUAL_FISHEYE) {
                    $params = array_intersect_key($params, array_flip(['yawDeg', 'pitchDeg', 'rollDeg']));
                    $params['fovDeg'] = Projection::INSTA360_VIDEO_FOV;
                }
                $params['layout'] = 'side_by_side';
            }
            $out[] = self::entry('lrv', (string) $r['playback_lrv_id'], self::MIME, (int) $r['playback_lrv_size'],
                $r['playback_lrv_width'] ?? null, $r['playback_lrv_height'] ?? null, $r['playback_lrv_video_codec'] ?? null,
                $projection, $params, $withCodec);
        }
        if (isset($r['playback_gen_id'])) {
            $out[] = self::entry('generated', (string) $r['playback_gen_id'], (string) $r['playback_gen_mime'], (int) $r['playback_gen_size'],
                $r['playback_gen_width'] ?? null, $r['playback_gen_height'] ?? null, $r['playback_gen_video_codec'] ?? null,
                (string) $r['playback_gen_projection'], MediaPresenter::projectionParams($r['playback_gen_projection_params'] ?? null), $withCodec);
        }
        return $out;
    }

    /**
     * Abspielquelle eines Knotens auflösen (Zugriff auf den Knoten bereits geprüft, $r aus FileRepository). Nur, was
     * auch in preview.playback steht; sonst 404.
     *
     * @param array<string, mixed> $r
     * @return array{source: string, lrv_id: ?string, name: string, version: array<string, mixed>}
     *         version: id, blob_id, size, sha_hex (wie FileRepository::version)
     */
    public function resolve(array $r, string $playbackId): array
    {
        $preview = FilePreviews::present($r);
        foreach (($preview === null ? [] : $preview['playback']) as $p) {
            if (strtolower($p['id']) !== strtolower($playbackId)) {
                continue;
            }
            $base = pathinfo((string) $r['name'], PATHINFO_FILENAME);
            if ($p['source'] === 'lrv') {
                $v = $this->db->one(
                    "SELECT v.id, v.blob_id, v.size, encode(v.sha256, 'hex') AS sha_hex, n.name
                     FROM file_nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE n.id = ?",
                    [$p['id']],
                ) ?? throw ApiException::notFound();
                return ['source' => 'lrv', 'lrv_id' => $p['id'], 'name' => (string) $v['name'], 'version' => $v];
            }
            $v = $this->db->one(
                "SELECT id, blob_id, size, encode(sha256, 'hex') AS sha_hex FROM playback_versions
                 WHERE id = ? AND file_version_id = ?",
                [$p['id'], $r['current_version_id']],
            ) ?? throw ApiException::notFound();
            return ['source' => 'generated', 'lrv_id' => null, 'name' => $base . ' (Abspielversion).mp4', 'version' => $v];
        }
        throw ApiException::notFound();
    }

    /**
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    private static function entry(
        string $source,
        string $id,
        string $mime,
        int $size,
        mixed $width,
        mixed $height,
        mixed $codec,
        string $projection,
        ?array $params,
        bool $withCodec,
    ): array {
        $e = [
            'source' => $source,
            'id' => $id,
            'mimeType' => $mime,
            'size' => $size,
            'width' => $width === null ? null : (int) $width,
            'height' => $height === null ? null : (int) $height,
        ];
        if ($withCodec) {
            $e['videoCodec'] = $codec === null ? null : (string) $codec;
        }
        return $e + ['projection' => $projection, 'projectionParams' => $params];
    }
}
