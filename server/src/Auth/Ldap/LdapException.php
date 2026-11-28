<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/** LDAP nicht erreichbar oder falsch konfiguriert (nicht: falsches Passwort). Die Meldung enthält nie Zugangsdaten. */
final class LdapException extends \RuntimeException
{
}
