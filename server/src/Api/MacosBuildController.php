<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Clients\MacosBuild;
use Polder\Config\Config;
use Polder\Http\ApiException;
use Polder\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\StreamFactory;

/**
 * macOS-App auf einem Mac bauen und hier veröffentlichen (siehe Polder\Clients\MacosBuild):
 *   POST /admin/clients/macos-token   Einmal-Token und fertige Befehlszeile (admin.clients)
 *   GET  /clients/macos/build.sh      Skript für den Mac (öffentlich, enthält nur die Server-Adresse)
 *   GET  /clients/macos/source        Quellstand (X-Polder-Build-Token)
 *   PUT  /clients/macos/upload        Teil des Pakets (?part=&parts=; X-Polder-Build-Token, X-Polder-Sha256, X-Polder-Version)
 *   GET  /clients/macos/Polder.pkg    veröffentlichtes Paket (öffentlich wie /downloads/)
 */
final class MacosBuildController
{
    public function __construct(
        private readonly MacosBuild $build,
        private readonly Config $config,
    ) {
    }

    public function token(Request $request, Response $response): Response
    {
        AuthMiddleware::access($request)->require(Permissions::ADMIN_CLIENTS);
        $t = $this->build->createToken(AuthMiddleware::context($request)->userId);
        $base = rtrim($this->config->publicUrl(), '/');
        return Json::write($response, $t + [
            'command' => sprintf("curl -fsSL '%s/api/v1/clients/macos/build.sh' | bash -s -- '%s'", $base, $t['token']),
            'sourceReady' => $this->build->sourceFile() !== null,
            'published' => $this->build->published(),
        ])->withHeader('Cache-Control', 'no-store');
    }

    public function script(Request $request, Response $response): Response
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/build-macos.sh');
        $url = rtrim($this->config->publicUrl(), '/');
        // nur eine https-Adresse ohne Zeichen, die im Skript (einfache Anführungszeichen) stören
        if (!preg_match('#^https://[A-Za-z0-9.\-:\[\]]+(/[A-Za-z0-9._~/-]*)?$#', $url)) {
            throw new ApiException(503, 'public_url_missing', 'err.public_url_missing');
        }
        $response->getBody()->write(str_replace('@POLDER_SERVER_URL@', $url, $raw));
        return $response->withHeader('Content-Type', 'text/x-shellscript; charset=utf-8')->withHeader('Cache-Control', 'no-store');
    }

    public function source(Request $request, Response $response): Response
    {
        $this->build->requireToken($request->getHeaderLine('X-Polder-Build-Token'));
        $file = $this->build->sourceFile();
        if ($file === null) {
            throw new ApiException(404, 'build_source_missing', 'err.build_source_missing');
        }
        return $response->withHeader('Content-Type', 'application/gzip')
            ->withHeader('Content-Length', (string) filesize($file))
            ->withHeader('Cache-Control', 'no-store')
            ->withBody((new StreamFactory())->createStreamFromFile($file, 'rb'));
    }

    public function upload(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $part = filter_var($q['part'] ?? null, FILTER_VALIDATE_INT);
        $parts = filter_var($q['parts'] ?? null, FILTER_VALIDATE_INT);
        if ($part === false || $parts === false) {
            throw ApiException::validation(['part' => 'err.invalid_format']);
        }
        $entry = $this->build->receivePart(
            $request->getHeaderLine('X-Polder-Build-Token'),
            $part,
            $parts,
            $request->getBody(),
            strtolower(trim($request->getHeaderLine('X-Polder-Sha256'))),
            trim($request->getHeaderLine('X-Polder-Version')),
        );
        return $entry === null
            ? Json::write($response, ['received' => $part + 1, 'parts' => $parts], 202)
            : Json::write($response, ['published' => $entry]);
    }

    public function download(Request $request, Response $response): Response
    {
        $file = $this->build->publishedFile();
        if ($file === null) {
            throw ApiException::notFound();
        }
        return $response->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="' . MacosBuild::FILE . '"')
            ->withHeader('Content-Length', (string) filesize($file))
            ->withHeader('Cache-Control', 'public, max-age=300')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody((new StreamFactory())->createStreamFromFile($file, 'rb'));
    }
}
