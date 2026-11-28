<?php

declare(strict_types=1);

namespace Polder\Auth;

use Polder\Access\Access;
use Polder\Access\Policy;
use Polder\Http\ApiException;
use Polder\I18n\Translator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Prüft „Authorization: Bearer lmc_…“ (nie aus der URL) und hängt AuthContext an die Anfrage.
 * Pro Anfrage eine Abfrage (Sitzung + Nutzer); Sperren wirken sofort.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly SessionService $sessions, private readonly Policy $policy)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');
        if (!preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m)) {
            throw ApiException::unauthorized('err.sign_in_required');
        }
        $row = $this->sessions->lookup($m[1]);
        if ($row === null) {
            throw ApiException::unauthorized('err.session_invalid_or_expired');
        }
        Translator::setUser(is_string($row['locale'] ?? null) ? $row['locale'] : null);
        if ($row['status'] === 'pending') {
            throw new ApiException(403, 'account_pending', 'err.account_is_waiting_for_approval');
        }
        if ($row['status'] !== 'active') {
            throw new ApiException(403, 'account_blocked', 'err.account_blocked');
        }
        if ($row['needs_touch'] === true) {
            $this->sessions->touch((string) $row['session_id']);
        }
        $ctx = new AuthContext((int) $row['user_id'], (string) $row['session_id'], $row, $row['is_agent'] === true, $this->policy->forRow($row));
        return $handler->handle($request->withAttribute(AuthContext::ATTRIBUTE, $ctx));
    }

    /** Rechte und Limits des angemeldeten Kontos. */
    public static function access(ServerRequestInterface $request): Access
    {
        return self::context($request)->access ?? throw ApiException::unauthorized();
    }

    public static function context(ServerRequestInterface $request): AuthContext
    {
        $ctx = $request->getAttribute(AuthContext::ATTRIBUTE);
        if (!$ctx instanceof AuthContext) {
            throw ApiException::unauthorized();
        }
        return $ctx;
    }
}
