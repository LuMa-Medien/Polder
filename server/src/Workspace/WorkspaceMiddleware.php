<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\Http\ApiException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Öffentlicher Zugriff über einen Workspace-Link (/public/workspace/…): ohne Konto und ohne Bearer-Token, nur mit
 * „X-Workspace-Token: lws_…“ (nie aus der URL) und – bei Passwortschutz – „X-Workspace-Session: lwss_…“.
 * Ungültig, widerrufen oder abgelaufen → 404 (kein Unterschied sichtbar). Ob eine Sitzung nötig ist, prüft der
 * Controller (Abruf der Grunddaten und Entsperren gehen ohne). lastUsedAt höchstens minütlich.
 */
final class WorkspaceMiddleware implements MiddlewareInterface
{
    public const TOKEN_HEADER = 'X-Workspace-Token';
    public const SESSION_HEADER = 'X-Workspace-Session';

    public function __construct(private readonly WorkspaceAccess $access)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $ctx = $this->access->lookup(
            trim($request->getHeaderLine(self::TOKEN_HEADER)),
            trim($request->getHeaderLine(self::SESSION_HEADER)),
        ) ?? throw ApiException::notFound();
        if ($ctx->needsTouch) {
            $this->access->touch($ctx->linkId);
        }
        $response = $handler->handle($request->withAttribute(WorkspaceContext::ATTRIBUTE, $ctx));
        // Vorschaubilder dürfen privat zwischengespeichert werden (Cache-Control: private, …), alles andere nie
        if (!str_starts_with($response->getHeaderLine('Cache-Control'), 'private')) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }
        return $response->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Kontext der Anfrage; mit $unlocked zusätzlich gültige Sitzung bei Passwortschutz (sonst 401 mit passwordRequired).
     */
    public static function context(ServerRequestInterface $request, bool $unlocked = true): WorkspaceContext
    {
        $ctx = $request->getAttribute(WorkspaceContext::ATTRIBUTE);
        if (!$ctx instanceof WorkspaceContext) {
            throw ApiException::notFound();
        }
        if ($unlocked && !$ctx->unlocked) {
            throw new ApiException(401, 'unauthorized', 'err.password_required', ['passwordRequired' => true]);
        }
        return $ctx;
    }
}
