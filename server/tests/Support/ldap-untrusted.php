<?php

// Hilfsprogramm für RealLdapTest: Anmeldung gegen einen LDAP-Server mit Zertifikat einer unbekannten CA.
// Aufruf: php ldap-untrusted.php <ldaps-port> <bind-dn> <bind-pw> <user-base>; Ausgabe EXC (abgelehnt), NULL oder LOGIN.
declare(strict_types=1);

use Polder\Auth\Ldap\LdapAuthenticator;
use Polder\Auth\Ldap\LdapException;
use Polder\Auth\Ldap\LdapExtConnector;
use Polder\Config\Config;
use Psr\Log\NullLogger;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $port, $dn, $pw, $base] = $argv;
$a = new LdapAuthenticator(new LdapExtConnector(), Config::fromArray([
    'LDAP_ENABLED' => '1', 'LDAP_URI' => "ldaps://127.0.0.1:$port", 'LDAP_USER_BASE' => $base,
    'LDAP_BIND_DN' => $dn, 'LDAP_BIND_PASSWORD' => $pw,
]), new NullLogger());
try {
    echo $a->authenticate('alice', 'Alice-Passwort-99') === null ? 'NULL' : 'LOGIN';
} catch (LdapException) {
    echo 'EXC';
}
