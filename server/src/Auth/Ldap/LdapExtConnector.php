<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/**
 * Verbindung über die PHP-Erweiterung ldap (Debian/Ubuntu: Paket php-ldap, bei install.sh dabei). Das
 * Zertifikat des Servers wird immer geprüft (kein „TLS_REQCERT never“); eine eigene CA aus den Einstellungen
 * (PEM) gilt zusätzlich zu den System-CAs nur für diese Verbindungen.
 */
final class LdapExtConnector implements LdapConnector
{
    public const TIMEOUT_SECONDS = 8;

    public static function available(): bool
    {
        return extension_loaded('ldap');
    }

    public function open(LdapSettings $settings): LdapConnection
    {
        if (!self::available()) {
            throw new LdapException('Die PHP-Erweiterung ldap fehlt (Paket php-ldap installieren, dann PHP neu starten)');
        }
        if (($p = $settings->problems()) !== []) {
            throw new LdapException('LDAP-Einstellungen unvollständig: ' . $p[0]);
        }
        $this->applyTlsOptions($settings);
        $link = @ldap_connect(implode(' ', $settings->uris));
        if ($link === false) {
            throw new LdapException('Verbindung zum LDAP-Server nicht möglich (Adresse prüfen)');
        }
        ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($link, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($link, LDAP_OPT_NETWORK_TIMEOUT, self::TIMEOUT_SECONDS);
        ldap_set_option($link, LDAP_OPT_TIMELIMIT, self::TIMEOUT_SECONDS);
        if ($settings->startTls && !self::allLdaps($settings->uris) && !@ldap_start_tls($link)) {
            throw new LdapException('StartTLS fehlgeschlagen: ' . self::reason($link) . ' – Zertifikat, CA und Namen prüfen');
        }
        return new LdapExtConnection($link);
    }

    /** Systemzertifikate (Debian/Ubuntu und Verwandte; sonst RHEL-Pfad), wenn keine eigene CA eingetragen ist. */
    private const SYSTEM_CA_FILES = ['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt'];

    /**
     * Zertifikatsprüfung erzwingen und die CA setzen. Die TLS-Optionen der PHP-Erweiterung wirken nur global (an der
     * Verbindung greifen sie bei ldaps:// nicht); darum bei jedem Öffnen neu: eine eigene CA (PEM aus den Einstellungen,
     * als Datei nach Inhalt benannt) oder die Systemzertifikate. Grenze der Erweiterung: den TLS-Kontext bildet OpenLDAP
     * einmal je Prozess; eine später geänderte CA gilt in laufenden PHP-FPM-Workern erst nach deren Neustart
     * (systemctl reload php*-fpm).
     */
    private function applyTlsOptions(LdapSettings $settings): void
    {
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
        if ($settings->caCert !== null) {
            $pem = $settings->caCert . "\n";
            $file = sys_get_temp_dir() . '/polder-ldap-ca-' . substr(hash('sha256', $pem), 0, 24) . '.pem';
            if (!is_file($file) || (string) file_get_contents($file) !== $pem) {
                $tmp = $file . '.' . bin2hex(random_bytes(4));
                if (file_put_contents($tmp, $pem) === false || !chmod($tmp, 0600) || !rename($tmp, $file)) {
                    @unlink($tmp);
                    throw new LdapException('CA-Zertifikat konnte nicht bereitgestellt werden');
                }
            }
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $file);
        } else {
            foreach (self::SYSTEM_CA_FILES as $f) {
                if (is_file($f)) {
                    ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $f);
                    break;
                }
            }
        }
    }

    /** @param list<string> $uris */
    private static function allLdaps(array $uris): bool
    {
        foreach ($uris as $u) {
            if (!str_starts_with(strtolower($u), 'ldaps://')) {
                return false;
            }
        }
        return true;
    }

    /** @param \LDAP\Connection $link */
    public static function reason(\LDAP\Connection $link): string
    {
        return ldap_error($link) ?: 'unbekannter Fehler';
    }
}
