<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/** Eine Verbindung zum Verzeichnisdienst (Adapter; Tests nutzen einen Ersatz im Speicher). */
interface LdapConnection
{
    /**
     * Anmelden (Bind). Ohne DN anonym. true bei Erfolg, false bei falschen Zugangsdaten; Verbindungs- und
     * Konfigurationsfehler werfen LdapException. Ein leeres Passwort ist immer ein Fehlschlag (kein anonymer Bind).
     */
    public function bind(?string $dn, ?string $password): bool;

    /**
     * Teilbaum-Suche. Attributnamen im Ergebnis klein geschrieben, Werte als Liste (binäre Werte unverändert).
     *
     * @param list<string> $attributes
     * @return list<array{dn: string, attrs: array<string, list<string>>}>
     */
    public function search(string $baseDn, string $filter, array $attributes): array;

    public function close(): void;
}
