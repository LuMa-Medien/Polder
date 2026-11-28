<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/** Verbindung der PHP-Erweiterung ldap (siehe LdapExtConnector). */
final class LdapExtConnection implements LdapConnection
{
    /** Antworten, die „Zugangsdaten falsch“ bedeuten (kein Verbindungsfehler): ungültige Anmeldedaten, ungültiger DN, kein solches Objekt. */
    private const BAD_CREDENTIALS = [49, 34, 32, 48, 50];

    public function __construct(private ?\LDAP\Connection $link)
    {
    }

    public function bind(?string $dn, ?string $password): bool
    {
        $link = $this->link();
        if ($dn === null) {
            $ok = @ldap_bind($link);
        } else {
            if ($password === null || $password === '' || str_contains($password, "\0") || str_contains($dn, "\0")) {
                return false;
            }
            try {
                $ok = @ldap_bind($link, $dn, $password);
            } catch (\ValueError) {
                return false;
            }
        }
        if ($ok) {
            return true;
        }
        $errno = ldap_errno($link);
        if (in_array($errno, self::BAD_CREDENTIALS, true)) {
            return false;
        }
        throw new LdapException('Anmeldung am LDAP-Server nicht möglich: ' . ldap_error($link));
    }

    public function search(string $baseDn, string $filter, array $attributes): array
    {
        $link = $this->link();
        try {
            $res = @ldap_search($link, $baseDn, $filter, $attributes, 0, 0, LdapExtConnector::TIMEOUT_SECONDS);
        } catch (\ValueError $e) {
            throw new LdapException('Suchanfrage ungültig');
        }
        if ($res === false) {
            $errno = ldap_errno($link);
            if ($errno === 32) {
                throw new LdapException('Basis-DN nicht gefunden: ' . $baseDn);
            }
            throw new LdapException('LDAP-Suche fehlgeschlagen: ' . ldap_error($link));
        }
        $entries = ldap_get_entries($link, $res);
        if (!is_array($entries)) {
            return [];
        }
        $out = [];
        for ($i = 0; $i < (int) $entries['count']; $i++) {
            $e = $entries[$i];
            $attrs = [];
            for ($j = 0; $j < (int) $e['count']; $j++) {
                $name = strtolower((string) $e[$j]);
                $vals = $e[$name] ?? [];
                $list = [];
                for ($k = 0; $k < (int) ($vals['count'] ?? 0); $k++) {
                    $list[] = (string) $vals[$k];
                }
                $attrs[$name] = $list;
            }
            $out[] = ['dn' => (string) $e['dn'], 'attrs' => $attrs];
        }
        return $out;
    }

    public function close(): void
    {
        if ($this->link !== null) {
            @ldap_unbind($this->link);
            $this->link = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function link(): \LDAP\Connection
    {
        return $this->link ?? throw new LdapException('Verbindung ist geschlossen');
    }
}
