<?php

declare(strict_types=1);

namespace Polder\Auth;

use Polder\Access\Access;

/** Angemeldeter Nutzer + Sitzung der aktuellen Anfrage (Request-Attribut „auth“). */
final class AuthContext
{
    public const ATTRIBUTE = 'auth';

    /**
     * @param array<string, mixed> $user Zeile aus users
     * @param bool $agent Sitzung eines polder-agent (Agent-Token) statt App/Browser
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $sessionId,
        public readonly array $user,
        public readonly bool $agent = false,
        /** Wirksame Rechte und Limits des Kontos (Policy); die Weg, Rechte zu prüfen: $ctx->access->can('…') */
        public readonly ?Access $access = null,
    ) {
    }
}
