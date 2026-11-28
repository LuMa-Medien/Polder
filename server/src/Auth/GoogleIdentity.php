<?php

declare(strict_types=1);

namespace Polder\Auth;

/** Geprüfte Angaben aus einem Google-ID-Token. */
final class GoogleIdentity
{
    public function __construct(
        public readonly string $sub,
        public readonly string $email,
        public readonly ?string $name = null,
        public readonly ?string $picture = null,
    ) {
    }
}
