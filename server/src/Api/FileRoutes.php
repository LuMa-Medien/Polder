<?php

declare(strict_types=1);

namespace Polder\Api;

use Psr\Container\ContainerInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;

/** Routen für Dateien und Freigaben (docs/API.md „Dateien“, „Freigaben“); eingebunden in AppFactory. */
final class FileRoutes
{
    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null> $g
     * @param string $u Platzhalter {id:<uuid>} aus AppFactory
     */
    public static function register(RouteCollectorProxyInterface $g, string $u): void
    {
        $v = '{versionId:[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}}';
        $folder = '{id:root|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}}';

        $g->get("/files/folders/$folder/children", [FileController::class, 'children']);
        $g->post('/files/folders', [FileController::class, 'createFolder']);
        $g->post('/files/folders/ensure', [FileController::class, 'ensureFolder']);
        $g->get('/files/resolve', [FileController::class, 'resolve']);
        $g->get("/files/nodes/$u", [FileController::class, 'get']);
        $g->patch("/files/nodes/$u", [FileController::class, 'patch']);
        $g->delete("/files/nodes/$u", [FileController::class, 'trash']);
        $g->post("/files/nodes/$u/restore", [FileController::class, 'restore']);
        $g->get("/files/nodes/$u/content", [FileContentController::class, 'content']);
        $g->get("/files/nodes/$u/preview/{variant:thumb|large}", [FilePreviewController::class, 'get']);
        // 360°-Abspielversionen (LRV der Kamera bzw. vom PC erzeugt)
        $g->get("/files/nodes/$u/playback/" . str_replace('versionId', 'playbackId', $v), [PlaybackController::class, 'file']);
        $g->get("/files/nodes/$u/zip", [FileContentController::class, 'zip']);
        $g->post('/files/zip', [FileContentController::class, 'zipMany']);
        $g->get("/files/nodes/$u/versions", [FileController::class, 'versions']);
        $g->post("/files/nodes/$u/versions/$v/restore", [FileController::class, 'restoreVersion']);
        $g->get('/files/trash', [FileController::class, 'trashList']);
        $g->delete("/files/trash/$u", [FileController::class, 'purge']);
        $g->post('/files/trash/empty', [FileController::class, 'emptyTrash']);
        $g->get('/files/search', [FileController::class, 'search']);
        $g->get('/files/usage', [FileController::class, 'usage']);
        $g->post('/files/uploads', [FileController::class, 'upload']);
        $g->get('/files/changes', [FileController::class, 'changes']);

        $g->get("/files/nodes/$u/shares", [ShareController::class, 'members']);
        $g->post("/files/nodes/$u/shares", [ShareController::class, 'invite']);
        $g->patch("/files/shares/$u", [ShareController::class, 'patch']);
        $g->delete("/files/shares/$u", [ShareController::class, 'delete']);
        $g->get('/files/shared', [ShareController::class, 'shared']);
        $g->get('/invitations', [ShareController::class, 'invitations']);
        $g->post('/invitations/accept-token', [ShareController::class, 'acceptToken']);
        $g->post("/invitations/$u/accept", [ShareController::class, 'accept']);
        $g->post("/invitations/$u/decline", [ShareController::class, 'decline']);
    }
}
