<?php

declare(strict_types=1);

namespace Polder\Auth;

use Polder\Api\AuthController;
use Polder\Api\DeviceController;
use Polder\Api\FileContentController;
use Polder\Api\FileController;
use Polder\Api\OriginalController;
use Polder\Api\ProxyJobController;
use Polder\Api\UploadController;
use Polder\Http\ApiException;
use Polder\Playback\ProxyJobs;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteContext;

/**
 * Ein Agent-Token ist eine Sitzung des Nutzers, betrifft aber nur sein Gerät (Bedrohung: gestohlenes Token eines
 * Servers). Außerhalb von /agent/* darf es nur, was polder-agent braucht: Geräteliste (Wiederherstellen vom alten PC),
 * eigene Sync-Ordner und die Datei-Synchronisation. Alles andere – Fotos, Sitzungen, Freigaben, endgültiges Löschen,
 * Backups im Web, Admin – nur mit App-/Browser-Sitzung (sonst 403 forbidden). Läuft nach AuthMiddleware.
 * Ausnahme: Proxy-Jobs (360°-Abspielversionen) – dafür das Original genau des vergebenen Mediums.
 */
final class AgentScopeMiddleware implements MiddlewareInterface
{
    /** Erlaubte Controller-Methoden für Agent-Tokens (alles andere ist verboten, auch neue Endpunkte). */
    private const AGENT_ALLOWED = [
        AuthController::class => ['me', 'logout'],
        // patch: mit Agent-Token nur das eigene Gerät und nur settings.syncFolders (DeviceController)
        DeviceController::class => ['list', 'get', 'patch'],
        // Datei-Synchronisation (Papierkorb ja, endgültig löschen nein)
        FileController::class => ['children', 'createFolder', 'ensureFolder', 'resolve', 'get', 'patch', 'trash', 'restore', 'versions', 'changes', 'upload'],
        FileContentController::class => ['content'],
        // nur Datei-Uploads (POST /files/uploads) und Abspielversionen (Proxy-Jobs); ein Foto-Upload (POST /uploads) ist
        // nicht dabei
        UploadController::class => ['status', 'patch', 'delete', 'complete'],
        // 360°-Abspielversionen: Proxy-Jobs des eigenen Geräts (nur kind desktop mit Einstellung proxyJobs)
        ProxyJobController::class => ['list', 'heartbeat', 'release', 'fail', 'upload'],
    ];

    public function __construct(private readonly ProxyJobs $proxyJobs)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $ctx = AuthMiddleware::context($request);
        if ($ctx->agent && !self::allowed($request) && !$this->proxyOriginal($request, $ctx)) {
            throw new ApiException(403, 'forbidden', 'err.not_allowed_with_an_agent_token_web_or_app_only');
        }
        return $handler->handle($request);
    }

    private static function allowed(ServerRequestInterface $request): bool
    {
        $callable = self::callable($request);
        return $callable !== null && in_array($callable[1], self::AGENT_ALLOWED[$callable[0]] ?? [], true);
    }

    /**
     * Original eines Mediums (GET /media/{id}/original) nur im Rahmen eines vergebenen Proxy-Jobs genau dieses Mediums
     * (gültige Sperre, Gerät mit eingeschalteter Einstellung) – sonst bleiben Fotos für Agent-Tokens gesperrt.
     */
    private function proxyOriginal(ServerRequestInterface $request, AuthContext $ctx): bool
    {
        if (self::callable($request) !== [OriginalController::class, 'get']) {
            return false;
        }
        $id = RouteContext::fromRequest($request)->getRoute()?->getArgument('id');
        return is_string($id) && $this->proxyJobs->agentMayReadMedia($ctx->userId, $ctx->sessionId, $id);
    }

    /** @return array{0: string, 1: string}|null Routen sind [Controller::class, 'methode']; Closures u. Ä. nie erlaubt */
    private static function callable(ServerRequestInterface $request): ?array
    {
        $callable = RouteContext::fromRequest($request)->getRoute()?->getCallable();
        if (!is_array($callable) || !is_string($callable[0])) {
            return null;
        }
        return [$callable[0], $callable[1]];
    }
}
