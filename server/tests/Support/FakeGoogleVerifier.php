<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

use Polder\Auth\GoogleIdentity;
use Polder\Auth\GoogleTokenVerifier;
use Polder\Auth\InvalidGoogleTokenException;

/** Test-Ersatz: bekannte „ID-Tokens“ → Identität, alles andere ungültig. */
final class FakeGoogleVerifier implements GoogleTokenVerifier
{
    /** @var array<string, GoogleIdentity> */
    private array $tokens = [];

    public function add(string $idToken, GoogleIdentity $identity): void
    {
        $this->tokens[$idToken] = $identity;
    }

    public function verify(string $idToken): GoogleIdentity
    {
        return $this->tokens[$idToken] ?? throw new InvalidGoogleTokenException('unbekannt');
    }
}
