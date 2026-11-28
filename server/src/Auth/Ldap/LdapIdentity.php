<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/** Ein am Verzeichnis geprüfter Nutzer. Enthält kein Passwort. */
final class LdapIdentity
{
    /**
     * @param string $id stabile Kennung des Eintrags (entryUUID, objectGUID als Hex …)
     * @param list<array{dn: string, name: string}> $groups
     */
    public function __construct(
        public readonly string $id,
        public readonly string $dn,
        public readonly string $login,
        public readonly ?string $email,
        public readonly ?string $name,
        public readonly array $groups,
    ) {
    }
}
