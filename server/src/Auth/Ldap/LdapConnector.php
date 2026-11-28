<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/** Öffnet Verbindungen gemäß den Einstellungen (URI, StartTLS, CA). Noch nicht angemeldet. */
interface LdapConnector
{
    /** @throws LdapException */
    public function open(LdapSettings $settings): LdapConnection;
}
