<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Files\FilePlaybacks;
use Polder\Files\FileRepository;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\Workspace\WorkspaceAccess;
use Polder\Workspace\WorkspaceActivity;
use Polder\Workspace\WorkspaceMiddleware;
use Polder\Workspace\WorkspacePublic;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Öffentlicher Zugriff über einen Workspace-Link (docs/API.md „Workspaces“, Öffentlicher Zugriff): ohne Konto, nur
 * mit X-Workspace-Token (WorkspaceMiddleware) bzw. – für Downloads – über eine signierte URL ohne Header.
 */
final class PublicWorkspaceController
{
    /** Browser-Vorschau (?inline=1) nur für diese Typen; SVG nie (könnte als Dokument Skripte enthalten) */
    private const INLINE_PREFIXES = ['image/', 'video/'];

    public function __construct(
        private readonly WorkspacePublic $public,
        private readonly WorkspaceAccess $access,
        private readonly WorkspaceActivity $activity,
        private readonly FileRepository $repo,
        private readonly FileContentController $content,
        private readonly FilePreviewController $previews,
    ) {
    }

    public function info(Request $request, Response $response): Response
    {
        return Json::write($response, $this->public->info(WorkspaceMiddleware::context($request, false)));
    }

    public function unlock(Request $request, Response $response): Response
    {
        $ctx = WorkspaceMiddleware::context($request, false);
        $in = Input::json($request);
        $password = $in->string('password', true, 200);
        $in->validate();
        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        return Json::write($response, $this->access->unlock($ctx, (string) $password, $ip, $this->activity));
    }

    /** @param array<string, string> $args */
    public function children(Request $request, Response $response, array $args): Response
    {
        $ctx = WorkspaceMiddleware::context($request);
        $sort = Input::queryString($request, 'sort') ?? 'name';
        $order = Input::queryString($request, 'order') ?? 'asc';
        if (!isset(FileRepository::SORTS[$sort]) || !in_array($order, ['asc', 'desc'], true)) {
            throw ApiException::badRequest('err.invalid_sort_order_parameter');
        }
        $limit = Input::queryInt($request, 'limit', 200, 1, 1000);
        return Json::write($response, $this->public->children($ctx, $args['id'] ?? '', Input::queryString($request, 'cursor'), $limit, $sort, $order));
    }

    /** @param array<string, string> $args */
    public function download(Request $request, Response $response, array $args): Response
    {
        $ctx = WorkspaceMiddleware::context($request);
        // optional { "playbackId": "…" }: Abspielversion (360°) statt des Inhalts
        $in = Input::json($request);
        $playbackId = $in->has('playbackId') ? Input::uuidArg($in->raw('playbackId')) : null;
        return Json::write($response, $this->public->download($ctx, $args['id'] ?? '', $playbackId));
    }

    /**
     * Vorschaubild (WebP ≈ 320 px) einer Datei im Teilbaum, nur mit canView; ohne Vorschau 404.
     *
     * @param array<string, string> $args
     */
    public function thumb(Request $request, Response $response, array $args): Response
    {
        return $this->preview($request, $response, $args, 'thumb');
    }

    /**
     * Große Vorschau (WebP ≈ 2048 px; RAW/HEIC, die der Browser nicht darstellt), Regeln wie thumb.
     *
     * @param array<string, string> $args
     */
    public function large(Request $request, Response $response, array $args): Response
    {
        return $this->preview($request, $response, $args, 'large');
    }

    /** @param array<string, string> $args */
    private function preview(Request $request, Response $response, array $args, string $variant): Response
    {
        $ctx = WorkspaceMiddleware::context($request);
        if (!$ctx->canView) {
            throw new ApiException(403, 'forbidden', 'err.this_link_does_not_allow_viewing');
        }
        $node = $this->access->nodeArg($ctx, $args['id'] ?? '');
        if ($node['kind'] !== 'file') {
            throw ApiException::notFound('err.no_preview_available');
        }
        $version = $this->repo->version((string) $node['id'], null) ?? throw ApiException::notFound();
        return $this->previews->respond($request, $response, (string) $version['blob_id'], $variant, 'private, max-age=86400');
    }

    /**
     * GET /public/workspace/dl/{signed}: ohne Header (Link, Knoten, Ablauf und Passwortstand stecken in der Signatur).
     *
     * @param array<string, string> $args
     */
    public function fetch(Request $request, Response $response, array $args): Response
    {
        $resolved = $this->public->resolveDownload($args['signed'] ?? '');
        $node = $resolved['node'];
        if ($resolved['playback'] !== null) {
            // 360°-Abspielversion: immer video/mp4, im Browser abspielbar
            $p = $resolved['playback'];
            $out = $this->content->fileResponse($request, $response, ['name' => $p['name'], 'mime' => FilePlaybacks::MIME], $p['version'], true);
        } elseif ($node['kind'] === 'folder') {
            $out = $this->content->zipResponse($response, [(string) $node['id']], (string) $node['name']);
        } else {
            $version = $this->repo->version((string) $node['id'], null) ?? throw ApiException::notFound();
            $mime = strtolower((string) ($node['mime'] ?? ''));
            $inline = Input::queryString($request, 'inline') === '1' && self::inlineAllowed($mime);
            // PDF-Ansicht des Browsers braucht Plugins/Skripte des Betrachters: kein sandbox, aber nichts nachladen
            $csp = $inline && $mime === 'application/pdf' ? "default-src 'none'; object-src 'self'; frame-ancestors 'none'" : "default-src 'none'; sandbox";
            $out = $this->content->fileResponse($request, $response, $node, $version, $inline, $csp);
        }
        return $out->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function createUpload(Request $request, Response $response): Response
    {
        $ctx = WorkspaceMiddleware::context($request);
        return Json::write($response, $this->public->openUpload($ctx, Input::json($request)), 201);
    }

    /**
     * HEAD und GET.
     *
     * @param array<string, string> $args
     */
    public function uploadStatus(Request $request, Response $response, array $args): Response
    {
        $ctx = WorkspaceMiddleware::context($request);
        $u = $this->public->upload($ctx, Input::uuidArg($args['id'] ?? null));
        $response = $response
            ->withHeader('Upload-Offset', (string) (int) $u['received'])
            ->withHeader('Upload-Length', (string) (int) $u['size']);
        if ($request->getMethod() === 'HEAD') {
            return $response->withStatus(200);
        }
        return Json::write($response, [
            'uploadId' => (string) $u['id'],
            'offset' => (int) $u['received'],
            'size' => (int) $u['size'],
            'expiresAt' => Time::iso($u['expires_at']),
        ]);
    }

    /** @param array<string, string> $args */
    public function uploadPatch(Request $request, Response $response, array $args): Response
    {
        $ctx = WorkspaceMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $offsetHeader = trim($request->getHeaderLine('Upload-Offset'));
        if (!preg_match('/^\d{1,15}$/', $offsetHeader)) {
            throw ApiException::badRequest('err.upload_offset_header_is_missing_or_invalid');
        }
        $cl = trim($request->getHeaderLine('Content-Length'));
        $contentLength = preg_match('/^\d{1,15}$/', $cl) ? (int) $cl : null;
        $new = $this->public->append($ctx, $id, (int) $offsetHeader, $request->getBody(), $contentLength);
        return Json::noContent($response)->withHeader('Upload-Offset', (string) $new);
    }

    /** @param array<string, string> $args */
    public function uploadComplete(Request $request, Response $response, array $args): Response
    {
        $ctx = WorkspaceMiddleware::context($request);
        return Json::write($response, $this->public->complete($ctx, Input::uuidArg($args['id'] ?? null)), 201);
    }

    private static function inlineAllowed(string $mime): bool
    {
        if ($mime === 'application/pdf') {
            return true;
        }
        if ($mime === 'image/svg+xml') {
            return false;
        }
        foreach (self::INLINE_PREFIXES as $p) {
            if (str_starts_with($mime, $p)) {
                return true;
            }
        }
        return false;
    }
}
