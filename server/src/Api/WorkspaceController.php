<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Http\GeneratorStream;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Workspace\WorkspaceActivity;
use Polder\Workspace\WorkspaceService;
use Polder\Workspace\WorkspaceUploadRecords;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Verwaltung der Workspaces und ihrer Links (docs/API.md „Workspaces“, Verwaltung): nur der Eigentümer, fremde IDs
 * → 404. Agent-Tokens → 403 (AgentScopeMiddleware: dieser Controller steht nicht in der Positivliste).
 */
final class WorkspaceController
{
    public function __construct(
        private readonly WorkspaceService $workspaces,
        private readonly WorkspaceActivity $activity,
        private readonly WorkspaceUploadRecords $records,
    ) {
    }

    public function list(Request $request, Response $response): Response
    {
        return Json::write($response, ['workspaces' => $this->workspaces->list(AuthMiddleware::context($request)->userId)]);
    }

    public function create(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, $this->workspaces->create($ctx->userId, Input::json($request)), 201);
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, $this->workspaces->get($ctx->userId, Input::uuidArg($args['id'] ?? null)));
    }

    /** @param array<string, string> $args */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, $this->workspaces->update($ctx->userId, Input::uuidArg($args['id'] ?? null), Input::json($request)));
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->workspaces->delete($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function activity(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $ws = $this->workspaces->row($ctx->userId, Input::uuidArg($args['id'] ?? null));
        $limit = Input::queryInt($request, 'limit', 100, 1, 500);
        return Json::write($response, ['items' => $this->activity->list((string) $ws['id'], $limit)]);
    }

    /** @param array<string, string> $args */
    public function createLink(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, $this->workspaces->createLink($ctx->userId, Input::uuidArg($args['id'] ?? null), Input::json($request)), 201);
    }

    /** @param array<string, string> $args */
    public function patchLink(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, $this->workspaces->updateLink($ctx->userId, Input::uuidArg($args['id'] ?? null), Input::json($request)));
    }

    /** @param array<string, string> $args */
    public function revokeLink(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->workspaces->revokeLink($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::noContent($response);
    }

    /**
     * GET /workspaces/{id}/uploads.csv: Nachweise aller noch vorhandenen Link-Uploads (UTF-8 mit BOM, „;“).
     *
     * @param array<string, string> $args
     */
    public function uploadsCsv(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $ws = $this->workspaces->row($ctx->userId, Input::uuidArg($args['id'] ?? null));
        $records = $this->records;
        $owner = $ctx->userId;
        $id = (string) $ws['id'];
        $file = 'Uploads ' . trim((string) preg_replace('#[/\\\\\p{Cc}"]+#u', '-', (string) $ws['name'])) . '.csv';
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode($file))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody(new GeneratorStream(static fn (): \Generator => $records->workspaceCsv($owner, $id)));
    }

    /**
     * GET /files/nodes/{id}/workspace-upload: Nachweis einer über einen Link hochgeladenen Datei inkl. Volltext.
     *
     * @param array<string, string> $args
     */
    public function fileUpload(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, $this->records->detail($ctx->userId, Input::uuidArg($args['id'] ?? null)));
    }
}
