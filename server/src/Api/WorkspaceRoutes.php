<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Workspace\WorkspaceMiddleware;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Interfaces\RouteCollectorProxyInterface;

/** Routen für Workspaces (docs/API.md „Workspaces“); eingebunden in AppFactory. */
final class WorkspaceRoutes
{
    private const NODE = '{id:root|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}}';

    /**
     * Verwaltung (angemeldet, in der Gruppe mit AuthMiddleware und AgentScopeMiddleware).
     *
     * @param RouteCollectorProxyInterface<ContainerInterface|null> $g
     * @param string $u Platzhalter {id:<uuid>} aus AppFactory
     */
    public static function register(RouteCollectorProxyInterface $g, string $u): void
    {
        $g->get('/workspaces', [WorkspaceController::class, 'list']);
        $g->post('/workspaces', [WorkspaceController::class, 'create']);
        $g->get("/workspaces/$u", [WorkspaceController::class, 'get']);
        $g->patch("/workspaces/$u", [WorkspaceController::class, 'patch']);
        $g->delete("/workspaces/$u", [WorkspaceController::class, 'delete']);
        $g->get("/workspaces/$u/activity", [WorkspaceController::class, 'activity']);
        $g->get("/workspaces/$u/uploads.csv", [WorkspaceController::class, 'uploadsCsv']);
        $g->get("/files/nodes/$u/workspace-upload", [WorkspaceController::class, 'fileUpload']);
        $g->post("/workspaces/$u/links", [WorkspaceController::class, 'createLink']);
        $g->patch("/workspace-links/$u", [WorkspaceController::class, 'patchLink']);
        $g->delete("/workspace-links/$u", [WorkspaceController::class, 'revokeLink']);
    }

    /**
     * Öffentlicher Zugriff ohne Konto: nur X-Workspace-Token (WorkspaceMiddleware), nie die Bearer-Anmeldung.
     * Signierte Download-URLs kommen ohne Header (eigene Route außerhalb der Gruppe).
     *
     * @param App<ContainerInterface> $app
     * @param string $u Platzhalter {id:<uuid>} aus AppFactory
     */
    public static function registerPublic(App $app, string $u): void
    {
        $node = self::NODE;
        $app->group('/public/workspace', function (RouteCollectorProxyInterface $g) use ($u, $node): void {
            $g->get('', [PublicWorkspaceController::class, 'info']);
            $g->post('/unlock', [PublicWorkspaceController::class, 'unlock']);
            $g->get("/folders/$node/children", [PublicWorkspaceController::class, 'children']);
            $g->post("/nodes/$node/download", [PublicWorkspaceController::class, 'download']);
            $g->get("/nodes/$node/thumb", [PublicWorkspaceController::class, 'thumb']);
            $g->get("/nodes/$node/large", [PublicWorkspaceController::class, 'large']);
            $g->post('/uploads', [PublicWorkspaceController::class, 'createUpload']);
            $g->map(['GET', 'HEAD'], "/uploads/$u", [PublicWorkspaceController::class, 'uploadStatus']);
            $g->patch("/uploads/$u", [PublicWorkspaceController::class, 'uploadPatch']);
            $g->post("/uploads/$u/complete", [PublicWorkspaceController::class, 'uploadComplete']);
        })->add(WorkspaceMiddleware::class);
        $app->get('/public/workspace/dl/{signed:[A-Za-z0-9_-]{1,200}}', [PublicWorkspaceController::class, 'fetch']);
    }
}
