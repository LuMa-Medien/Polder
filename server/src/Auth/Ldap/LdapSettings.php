<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

use Polder\Config\Config;

/**
 * Einstellungen der LDAP-Anmeldung (Schlüssel LDAP_* in Polder\Settings\SettingsRegistry; Verwaltung → LDAP,
 * optional polder.env). Das Bind-Passwort steht nie in Ausgaben: __debugInfo und die Fehlermeldungen lassen es weg.
 */
final class LdapSettings
{
    public const DEFAULT_USER_FILTER = '(&(objectClass=person)(uid={username}))';
    public const DEFAULT_GROUP_FILTER = '(&(objectClass=groupOfNames)(member={dn}))';
    /** Kennungen, die der Reihe nach als stabile ID gesucht werden, wenn LDAP_ATTR_ID leer ist. */
    public const ID_CANDIDATES = ['entryuuid', 'objectguid', 'ipauniqueid', 'nsuniqueid'];
    public const USER_PLACEHOLDERS = ['username'];
    public const GROUP_PLACEHOLDERS = ['dn', 'username'];

    /**
     * @param list<string> $uris
     * @param list<array{group: string, role: ?string, instanceAdmin: bool, org: ?int, orgRole: ?string}> $groupMap
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly array $uris,
        public readonly bool $startTls,
        public readonly bool $allowPlain,
        public readonly ?string $caCert,
        public readonly ?string $bindDn,
        private readonly ?string $bindPassword,
        public readonly string $userBase,
        public readonly string $userFilter,
        public readonly string $attrLogin,
        public readonly string $attrEmail,
        public readonly string $attrName,
        public readonly ?string $attrId,
        public readonly ?string $groupBase,
        public readonly string $groupFilter,
        public readonly array $groupMap,
        public readonly bool $autoCreate,
        public readonly bool $blockLocal,
    ) {
    }

    public static function fromConfig(Config $c): self
    {
        $s = static fn (string $k, string $d = ''): string => trim((string) ($c->get($k) ?? $d));
        $nz = static fn (string $v): ?string => $v === '' ? null : $v;
        return new self(
            enabled: $s('LDAP_ENABLED', '0') === '1',
            uris: $c->list('LDAP_URI'),
            startTls: $s('LDAP_START_TLS', '1') !== '0',
            allowPlain: $s('LDAP_ALLOW_PLAIN', '0') === '1',
            caCert: $nz($s('LDAP_CA_CERT')),
            bindDn: $nz($s('LDAP_BIND_DN')),
            bindPassword: $nz((string) ($c->get('LDAP_BIND_PASSWORD') ?? '')),
            userBase: $s('LDAP_USER_BASE'),
            userFilter: $s('LDAP_USER_FILTER', self::DEFAULT_USER_FILTER),
            attrLogin: strtolower($s('LDAP_ATTR_LOGIN', 'uid')),
            attrEmail: strtolower($s('LDAP_ATTR_EMAIL', 'mail')),
            attrName: strtolower($s('LDAP_ATTR_NAME', 'cn')),
            attrId: $nz(strtolower($s('LDAP_ATTR_ID'))),
            groupBase: $nz($s('LDAP_GROUP_BASE')),
            groupFilter: $s('LDAP_GROUP_FILTER', self::DEFAULT_GROUP_FILTER),
            groupMap: GroupMap::parse($c->get('LDAP_GROUP_MAP')),
            autoCreate: $s('LDAP_AUTO_CREATE', '0') === '1',
            blockLocal: $s('LDAP_BLOCK_LOCAL', '0') === '1',
        );
    }

    public function bindPassword(): ?string
    {
        return $this->bindPassword;
    }

    public function hasGroupMap(): bool
    {
        return $this->groupMap !== [];
    }

    /** Gibt es ldap://-Adressen, die ohne Verschlüsselung laufen würden? */
    public function usesPlainText(): bool
    {
        if ($this->startTls) {
            return false;
        }
        foreach ($this->uris as $u) {
            if (str_starts_with(strtolower($u), 'ldap://')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Fehler der Einstellungen (leer = in Ordnung). Eine unverschlüsselte Verbindung braucht die ausdrückliche
     * Bestätigung (LDAP_ALLOW_PLAIN), denn Passwörter gingen sonst im Klartext über das Netz.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $out = [];
        if ($this->uris === []) {
            $out[] = 'Server-Adresse fehlt';
        }
        foreach ($this->uris as $u) {
            if (!self::validUri($u)) {
                $out[] = "Ungültige Server-Adresse: $u";
            }
        }
        if ($this->usesPlainText() && !$this->allowPlain) {
            $out[] = 'ldap:// ohne StartTLS ist unverschlüsselt: StartTLS einschalten, ldaps:// verwenden oder die unverschlüsselte Verbindung ausdrücklich bestätigen';
        }
        if ($this->userBase === '') {
            $out[] = 'Basis-DN der Nutzer fehlt';
        }
        if (($e = LdapFilter::problem($this->userFilter, ['username'], self::USER_PLACEHOLDERS)) !== null) {
            $out[] = 'Nutzerfilter: ' . $e;
        }
        if ($this->bindDn !== null && $this->bindPassword === null) {
            $out[] = 'Bind-Passwort fehlt (Bind-DN ist gesetzt)';
        }
        if ($this->groupBase !== null && ($e = LdapFilter::problem($this->groupFilter, ['dn'], self::GROUP_PLACEHOLDERS)) !== null) {
            $out[] = 'Gruppenfilter: ' . $e;
        }
        // Ohne Gruppen-Basis gilt das Attribut memberOf des Nutzereintrags (Active Directory, OpenLDAP memberof-Overlay)
        return $out;
    }

    public static function validUri(string $u): bool
    {
        return preg_match('~^ldaps?://(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+)(:[0-9]{1,5})?/?$~', $u) === 1;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['enabled' => $this->enabled, 'uris' => $this->uris, 'bindPassword' => $this->bindPassword === null ? null : '***'];
    }
}
