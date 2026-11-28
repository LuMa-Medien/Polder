<?php

declare(strict_types=1);

namespace Polder\Auth;

/** Prüft ein Google-ID-Token (austauschbar, Tests setzen einen Fake ein). */
interface GoogleTokenVerifier
{
    /** @throws InvalidGoogleTokenException */
    public function verify(string $idToken): GoogleIdentity;
}
