<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Limits;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Files\FilePresenter;
use Polder\Files\FileRepository;
use Polder\Files\FileService;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\Media\IngestService;
use Polder\Media\MediaPresenter;
use Polder\Media\MediaRepository;
use Polder\Playback\ProxyJobs;
use Polder\Upload\UploadRequest;
use Polder\Upload\UploadService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

final class UploadController
{
    public function __construct(
        private readonly UploadService $uploads,
        private readonly IngestService $ingest,
        private readonly MediaRepository $media,
        private readonly MediaPresenter $presenter,
        private readonly LoggerInterface $log,
        private readonly FileService $files,
        private readonly FileRepository $fileRepo,
        private readonly FilePresenter $filePresenter,
        private readonly ProxyJobs $proxyJobs,
        private readonly Usage $usage,
    ) {
    }

    public function create(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $req = UploadRequest::fromInput(Input::json($request));
        if ($req->dropped !== []) {
            // nur Feldnamen, keine Werte/Dateinamen
            $this->log->info('Upload: unplausible Metadaten verworfen', ['user' => $ctx->userId, 'fields' => $req->dropped]);
        }

        // Gibt es die Datei schon (Hash je Nutzer)? → nur Herkunft ergänzen
        // (unter derselben Sperre wie Ingest und endgültiges Löschen; ein Medium im Papierkorb
        // kommt mit trashedAt zurück – die App wertet das aus)
        $existing = $this->ingest->addSourceIfExists(
            $ctx->userId,
            (string) hex2bin($req->sha256Hex),
            UploadRequest::ingestSource($req->source, self::deviceName($ctx->user)),
            $ctx->sessionId,
        );
        // (im seltenen Fall, dass das Medium gleich danach endgültig gelöscht wurde: neu hochladen)
        $row = $existing === null ? null : $this->media->find($ctx->userId, $existing);
        if ($row !== null) {
            return Json::write($response, [
                'status' => 'exists',
                'media' => $this->presenter->presentOne($ctx->userId, $row),
            ]);
        }

        // Speicher-Limit: nur Neues wird blockiert (bestehende Fotos bleiben, auch über dem Limit)
        $this->usage->check(AuthMiddleware::access($request), Limits::STORAGE_PHOTOS, $req->size);
        $upload = $this->uploads->open($ctx->userId, $ctx->sessionId, $req);
        return Json::write($response, [
            'status' => 'upload',
            'uploadId' => (string) $upload['id'],
            'offset' => (int) $upload['received'],
            'chunkSize' => UploadService::CHUNK_SIZE,
            'expiresAt' => Time::iso($upload['expires_at']),
        ], 201);
    }

    /**
     * HEAD und GET.
     *
     * @param array<string, string> $args
     */
    public function status(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $u = $this->uploads->get($ctx->userId, Input::uuidArg($args['id'] ?? null));
        $response = $response
            ->withHeader('Upload-Offset', (string) (int) $u['received'])
            ->withHeader('Upload-Length', (string) (int) $u['size']);
        if ($request->getMethod() === 'HEAD') {
            return $response->withStatus(200)->withHeader('Cache-Control', 'no-store');
        }
        return Json::write($response, [
            'uploadId' => (string) $u['id'],
            'offset' => (int) $u['received'],
            'size' => (int) $u['size'],
            'expiresAt' => Time::iso($u['expires_at']),
        ]);
    }

    /** @param array<string, string> $args */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $offsetHeader = trim($request->getHeaderLine('Upload-Offset'));
        if (!preg_match('/^\d{1,15}$/', $offsetHeader)) {
            throw ApiException::badRequest('err.upload_offset_header_is_missing_or_invalid');
        }
        $cl = trim($request->getHeaderLine('Content-Length'));
        $contentLength = preg_match('/^\d{1,15}$/', $cl) ? (int) $cl : null;
        $new = $this->uploads->append($ctx->userId, $id, (int) $offsetHeader, $request->getBody(), $contentLength);
        return Json::noContent($response)->withHeader('Upload-Offset', (string) $new);
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->uploads->abort($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function complete(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $kind = $this->uploads->get($ctx->userId, $id)['kind'];
        if ($kind === 'playback') {
            // Abspielversion eines Proxy-Jobs (nur das Gerät, das den Job hält)
            return Json::write($response, ['playback' => $this->proxyJobs->completeUpload($ctx->userId, $ctx->sessionId, $id)], 201);
        }
        if ($kind === 'file') {
            // Datei-Upload (POST /files/uploads): Knoten bzw. Version anlegen
            $placed = $this->files->completeUpload($ctx->userId, $ctx->sessionId, self::deviceName($ctx->user), $id);
            $file = $this->filePresenter->present($this->fileRepo->get($ctx->userId, $placed['node_id']));
            return Json::write($response, ['file' => $file], $placed['outcome'] === 'unchanged' ? 200 : 201);
        }
        $result = $this->uploads->complete($ctx->userId, $ctx->sessionId, self::deviceName($ctx->user), $id);
        $media = $this->presenter->presentOne($ctx->userId, $this->media->get($ctx->userId, $result['media_id']));
        return Json::write($response, ['media' => $media], $result['created'] ? 201 : 200);
    }

    /** @param array<string, mixed> $user */
    private static function deviceName(array $user): ?string
    {
        $name = $user['session_device_name'] ?? null;
        return is_string($name) && $name !== '' ? $name : null;
    }
}
