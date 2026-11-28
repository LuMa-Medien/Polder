<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

use Polder\Config\Config;
use Psr\Log\LoggerInterface;

/**
 * Prüft Anmeldename und Passwort am Verzeichnisdienst: mit dem Dienstkonto den Nutzer suchen (Filter mit
 * maskiertem Anmeldenamen, genau ein Treffer), dann mit dessen DN und dem Passwort anmelden (eigene
 * Verbindung), danach seine Gruppen lesen. Passwörter werden weder protokolliert noch in Fehlern genannt.
 */
final class LdapAuthenticator
{
    public const MAX_USERNAME = 256;

    public function __construct(
        private readonly LdapConnector $connector,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {
    }

    public function settings(): LdapSettings
    {
        return LdapSettings::fromConfig($this->config);
    }

    public function enabled(): bool
    {
        return $this->settings()->enabled;
    }

    /** Taugt die Eingabe überhaupt als Anmeldename? (Länge, keine Steuerzeichen) */
    public static function plausibleUsername(string $u): bool
    {
        return $u !== '' && strlen($u) <= self::MAX_USERNAME && preg_match('/[\x00-\x1f\x7f]/', $u) !== 1 && mb_check_encoding($u, 'UTF-8');
    }

    /**
     * Nutzer anmelden. null: unbekannter Nutzer oder falsches Passwort (nicht zu unterscheiden).
     *
     * @throws LdapException Server nicht erreichbar oder Einstellungen unbrauchbar
     */
    public function authenticate(string $username, string $password): ?LdapIdentity
    {
        $s = $this->settings();
        $this->assertUsable($s);
        if (!self::plausibleUsername($username) || $password === '' || str_contains($password, "\0")) {
            return null;
        }
        $service = $this->connector->open($s);
        try {
            $this->bindService($service, $s);
            $entry = $this->findUser($service, $s, $username);
            if ($entry === null) {
                return null;
            }
            $user = $this->connector->open($s);
            try {
                $ok = $user->bind($entry['dn'], $password);
            } finally {
                $user->close();
            }
            if (!$ok) {
                return null;
            }
            return $this->identity($service, $s, $entry, $username);
        } finally {
            $service->close();
        }
    }

    /**
     * Nur nachschlagen (Verbindungstest): kein Passwort der Person nötig. Meldet jeden Schritt.
     *
     * @return array{ok: bool, steps: list<array{step: string, ok: bool, message: string}>, identity: ?LdapIdentity}
     */
    public function diagnose(string $username, ?string $password): array
    {
        $steps = [];
        $step = static function (string $name, bool $ok, string $msg) use (&$steps): void {
            $steps[] = ['step' => $name, 'ok' => $ok, 'message' => $msg];
        };
        $s = $this->settings();
        if (($p = $s->problems()) !== []) {
            $step('config', false, implode(' ', $p));
            return ['ok' => false, 'steps' => $steps, 'identity' => null];
        }
        if (!self::plausibleUsername($username)) {
            $step('config', false, 'Testnutzer ungültig');
            return ['ok' => false, 'steps' => $steps, 'identity' => null];
        }
        try {
            $service = $this->connector->open($s);
        } catch (LdapException $e) {
            $step('connect', false, $e->getMessage());
            return ['ok' => false, 'steps' => $steps, 'identity' => null];
        }
        $step('connect', true, 'Verbindung steht' . ($s->usesPlainText() ? ' (unverschlüsselt!)' : ' (verschlüsselt)'));
        try {
            try {
                $this->bindService($service, $s);
                $step('bind', true, $s->bindDn === null ? 'Anonym angemeldet' : 'Dienstkonto angemeldet');
            } catch (LdapException $e) {
                $step('bind', false, $e->getMessage());
                return ['ok' => false, 'steps' => $steps, 'identity' => null];
            }
            try {
                $entry = $this->findUser($service, $s, $username);
            } catch (LdapException $e) {
                $step('search', false, $e->getMessage());
                return ['ok' => false, 'steps' => $steps, 'identity' => null];
            }
            if ($entry === null) {
                $step('search', false, 'Kein (oder mehr als ein) Eintrag für diesen Nutzer – Basis-DN und Filter prüfen');
                return ['ok' => false, 'steps' => $steps, 'identity' => null];
            }
            $step('search', true, 'Eintrag gefunden: ' . $entry['dn']);
            try {
                $identity = $this->identity($service, $s, $entry, $username);
            } catch (LdapException $e) {
                $step('attributes', false, $e->getMessage());
                return ['ok' => false, 'steps' => $steps, 'identity' => null];
            }
            $step('attributes', true, 'Kennung, Name und E-Mail gelesen' . ($identity->email === null ? ' (keine E-Mail-Adresse im Eintrag)' : ''));
            $step('groups', true, count($identity->groups) . ' Gruppe(n)');
            if ($password !== null && $password !== '') {
                $user = $this->connector->open($s);
                try {
                    $ok = $user->bind($entry['dn'], $password);
                } catch (LdapException $e) {
                    $step('user_bind', false, $e->getMessage());
                    return ['ok' => false, 'steps' => $steps, 'identity' => $identity];
                } finally {
                    $user->close();
                }
                $step('user_bind', $ok, $ok ? 'Passwort des Testnutzers stimmt' : 'Passwort des Testnutzers abgelehnt');
                if (!$ok) {
                    return ['ok' => false, 'steps' => $steps, 'identity' => $identity];
                }
            }
            return ['ok' => true, 'steps' => $steps, 'identity' => $identity];
        } finally {
            $service->close();
        }
    }

    /** @throws LdapException */
    private function assertUsable(LdapSettings $s): void
    {
        if (!$s->enabled) {
            throw new LdapException('LDAP-Anmeldung ist ausgeschaltet');
        }
        if (($p = $s->problems()) !== []) {
            throw new LdapException('LDAP-Einstellungen unvollständig: ' . $p[0]);
        }
    }

    /** @throws LdapException */
    private function bindService(LdapConnection $c, LdapSettings $s): void
    {
        if ($s->bindDn === null) {
            $c->bind(null, null);
            return;
        }
        if (!$c->bind($s->bindDn, (string) $s->bindPassword())) {
            // Die Meldung nennt weder DN noch Passwort
            throw new LdapException('Das Dienstkonto (Bind-DN) wurde abgelehnt – DN und Passwort prüfen');
        }
    }

    /**
     * Genau ein Eintrag oder null (kein Treffer; mehrdeutige Treffer gelten als Fehlschlag und werden gemeldet).
     *
     * @return array{dn: string, attrs: array<string, list<string>>}|null
     */
    private function findUser(LdapConnection $c, LdapSettings $s, string $username): ?array
    {
        $filter = LdapFilter::build($s->userFilter, ['username' => $username]);
        $attrs = array_values(array_unique(array_filter([$s->attrLogin, $s->attrEmail, $s->attrName, $s->attrId, 'memberof', ...LdapSettings::ID_CANDIDATES])));
        $found = $c->search($s->userBase, $filter, $attrs);
        if (count($found) === 0) {
            return null;
        }
        if (count($found) > 1) {
            $this->log->warning('LDAP: mehrere Einträge für einen Anmeldenamen – abgelehnt (Nutzerfilter eindeutiger fassen)', ['entries' => count($found)]);
            return null;
        }
        return $found[0];
    }

    /**
     * @param array{dn: string, attrs: array<string, list<string>>} $entry
     * @throws LdapException
     */
    private function identity(LdapConnection $service, LdapSettings $s, array $entry, string $username): LdapIdentity
    {
        $first = static fn (string $attr): ?string => isset($entry['attrs'][$attr][0]) && $entry['attrs'][$attr][0] !== '' ? $entry['attrs'][$attr][0] : null;
        $id = null;
        foreach ($s->attrId !== null ? [$s->attrId] : LdapSettings::ID_CANDIDATES as $attr) {
            $v = $first($attr);
            if ($v !== null) {
                // Binäre Kennungen (objectGUID) als Hex, damit sie in Text und Datenbank passen
                $id = ($attr === 'objectguid' || !mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x1f]/', $v) === 1) ? bin2hex($v) : $v;
                break;
            }
        }
        if ($id === null) {
            throw new LdapException('Der Eintrag hat keine stabile Kennung (entryUUID/objectGUID) – Attribut „Kennung“ in den Einstellungen setzen');
        }
        $login = $first($s->attrLogin) ?? $username;
        return new LdapIdentity($id, $entry['dn'], $login, $first($s->attrEmail), $first($s->attrName), $this->groups($service, $s, $entry));
    }

    /**
     * Gruppen des Nutzers: Suche unter der Gruppen-Basis (Filter mit {dn}), sonst das Attribut memberOf.
     *
     * @param array{dn: string, attrs: array<string, list<string>>} $entry
     * @return list<array{dn: string, name: string}>
     */
    private function groups(LdapConnection $c, LdapSettings $s, array $entry): array
    {
        $out = [];
        if ($s->groupBase !== null) {
            $filter = LdapFilter::build($s->groupFilter, ['dn' => $entry['dn'], 'username' => $entry['attrs'][$s->attrLogin][0] ?? '']);
            foreach (array_slice($c->search($s->groupBase, $filter, ['cn']), 0, 1000) as $g) {
                $out[LdapFilter::normalizeDn($g['dn'])] = ['dn' => $g['dn'], 'name' => $g['attrs']['cn'][0] ?? LdapFilter::firstRdnValue($g['dn'])];
            }
        } else {
            foreach (array_slice($entry['attrs']['memberof'] ?? [], 0, 1000) as $dn) {
                $out[LdapFilter::normalizeDn($dn)] = ['dn' => $dn, 'name' => LdapFilter::firstRdnValue($dn)];
            }
        }
        return array_values($out);
    }
}
