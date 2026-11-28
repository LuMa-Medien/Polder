<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Polder\Auth\Ldap\LdapAuthenticator;
use Polder\Auth\Ldap\LdapException;
use Polder\Auth\Ldap\LdapExtConnector;
use Polder\Config\Config;
use Psr\Log\NullLogger;

/**
 * Gegen einen echten OpenLDAP-Server (slapd, von diesem Test selbst gestartet: eigenes Verzeichnis, eigene CA,
 * ldap:// mit StartTLS und ldaps://). Überspringt sich ohne PHP-Erweiterung ldap, slapd/slapadd oder openssl
 * (Debian/Ubuntu: apt-get install php-ldap slapd ldap-utils; in der Testumgebung nicht-interaktiv mit
 * debconf „slapd/no_configuration“).
 */
#[\PHPUnit\Framework\Attributes\Group("ldap")]
final class RealLdapTest extends TestCase
{
    private const BASE = 'dc=example,dc=org';
    private const SVC_DN = 'cn=polder,dc=example,dc=org';
    private const SVC_PW = 'dienst-pw-1234';

    private static ?string $dir = null;
    /** @var resource|null */
    private static $proc = null;
    private static int $ldapPort = 0;
    private static int $ldapsPort = 0;
    private static string $ca = '';

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('ldap')) {
            self::markTestSkipped('PHP-Erweiterung ldap fehlt');
        }
        $slapd = self::which('slapd', ['/usr/sbin/slapd']);
        $slapadd = self::which('slapadd', ['/usr/sbin/slapadd']);
        $openssl = self::which('openssl', ['/usr/bin/openssl']);
        if ($slapd === null || $slapadd === null || $openssl === null || !is_dir('/etc/ldap/schema')) {
            self::markTestSkipped('slapd/slapadd/openssl nicht installiert');
        }
        $dir = sys_get_temp_dir() . '/polder-slapd-' . getmypid();
        @mkdir($dir . '/db', 0700, true);
        self::$dir = $dir;
        self::$ldapPort = self::freePort();
        self::$ldapsPort = self::freePort();

        // Eigene CA und Serverzertifikat für 127.0.0.1
        $sh = static function (string $cmd): void {
            exec($cmd . ' 2>&1', $out, $rc);
            if ($rc !== 0) {
                throw new \RuntimeException("Befehl fehlgeschlagen: $cmd\n" . implode("\n", $out));
            }
        };
        file_put_contents("$dir/san.cnf", "subjectAltName=IP:127.0.0.1,DNS:localhost\n");
        $sh("$openssl req -x509 -newkey rsa:2048 -nodes -keyout $dir/ca.key -out $dir/ca.crt -days 2 -subj '/CN=Polder Test CA'");
        $sh("$openssl req -newkey rsa:2048 -nodes -keyout $dir/server.key -out $dir/server.csr -subj '/CN=localhost'");
        $sh("$openssl x509 -req -in $dir/server.csr -CA $dir/ca.crt -CAkey $dir/ca.key -CAcreateserial -out $dir/server.crt -days 2 -extfile $dir/san.cnf");
        self::$ca = (string) file_get_contents("$dir/ca.crt");

        $conf = "include /etc/ldap/schema/core.schema\ninclude /etc/ldap/schema/cosine.schema\ninclude /etc/ldap/schema/inetorgperson.schema\n"
            . "include /etc/ldap/schema/nis.schema\n"
            . "pidfile $dir/slapd.pid\nmodulepath /usr/lib/ldap\nmoduleload back_mdb\n"
            . "TLSCACertificateFile $dir/ca.crt\nTLSCertificateFile $dir/server.crt\nTLSCertificateKeyFile $dir/server.key\n"
            . "database mdb\nmaxsize 10485760\nsuffix \"" . self::BASE . "\"\nrootdn \"cn=admin," . self::BASE . "\"\nrootpw adminpw\ndirectory $dir/db\n"
            . "index objectClass eq\naccess to attrs=userPassword by anonymous auth by * none\naccess to * by * read\n";
        file_put_contents("$dir/slapd.conf", $conf);
        $ldif = <<<LDIF
dn: dc=example,dc=org
objectClass: top
objectClass: dcObject
objectClass: organization
o: Example
dc: example

dn: ou=people,dc=example,dc=org
objectClass: organizationalUnit
ou: people

dn: ou=groups,dc=example,dc=org
objectClass: organizationalUnit
ou: groups

dn: cn=polder,dc=example,dc=org
objectClass: organizationalRole
objectClass: simpleSecurityObject
cn: polder
userPassword: dienst-pw-1234

dn: uid=alice,ou=people,dc=example,dc=org
objectClass: inetOrgPerson
uid: alice
cn: Alice Beispiel
sn: Beispiel
mail: alice@example.org
userPassword: Alice-Passwort-99

dn: uid=bob,ou=people,dc=example,dc=org
objectClass: inetOrgPerson
uid: bob
cn: Bob
sn: Bob
mail: bob@example.org
userPassword: Bob-Passwort-99

dn: cn=team-a,ou=groups,dc=example,dc=org
objectClass: groupOfNames
cn: team-a
member: uid=alice,ou=people,dc=example,dc=org

LDIF;
        file_put_contents("$dir/data.ldif", $ldif);
        $sh("$slapadd -f $dir/slapd.conf -l $dir/data.ldif");
        $cmd = [$slapd, '-f', "$dir/slapd.conf", '-h', 'ldap://127.0.0.1:' . self::$ldapPort . ' ldaps://127.0.0.1:' . self::$ldapsPort, '-d', '0'];
        self::$proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/slapd.log", 'w'], 2 => ['file', "$dir/slapd.log", 'w']], $pipes);
        if (!is_resource(self::$proc)) {
            self::markTestSkipped('slapd lässt sich nicht starten');
        }
        for ($i = 0; $i < 50; $i++) {
            $s = @fsockopen('127.0.0.1', self::$ldapsPort, $errno, $errstr, 0.2);
            if ($s !== false) {
                fclose($s);
                return;
            }
            usleep(100_000);
        }
        self::tearDownAfterClass();
        self::markTestSkipped('slapd startet nicht: ' . (is_file("$dir/slapd.log") ? substr((string) file_get_contents("$dir/slapd.log"), 0, 500) : ''));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc !== null) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
            self::$proc = null;
        }
        if (self::$dir !== null) {
            exec('rm -rf ' . escapeshellarg(self::$dir));
            self::$dir = null;
        }
    }

    /** @param array<string, string> $extra */
    private function auth(array $extra = []): LdapAuthenticator
    {
        $cfg = $extra + [
            'LDAP_ENABLED' => '1',
            'LDAP_URI' => 'ldaps://127.0.0.1:' . self::$ldapsPort,
            'LDAP_CA_CERT' => self::$ca,
            'LDAP_BIND_DN' => self::SVC_DN,
            'LDAP_BIND_PASSWORD' => self::SVC_PW,
            'LDAP_USER_BASE' => 'ou=people,' . self::BASE,
            'LDAP_ATTR_ID' => 'entryUUID',
            'LDAP_GROUP_BASE' => 'ou=groups,' . self::BASE,
        ];
        return new LdapAuthenticator(new LdapExtConnector(), Config::fromArray($cfg), new NullLogger());
    }

    public function testLdapsWithCustomCa(): void
    {
        $id = $this->auth()->authenticate('alice', 'Alice-Passwort-99');
        self::assertNotNull($id);
        self::assertSame('uid=alice,ou=people,dc=example,dc=org', $id->dn);
        self::assertSame('alice', $id->login);
        self::assertSame('alice@example.org', $id->email);
        self::assertSame('Alice Beispiel', $id->name);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id->id, 'entryUUID als stabile Kennung');
        self::assertSame([['dn' => 'cn=team-a,ou=groups,dc=example,dc=org', 'name' => 'team-a']], $id->groups);
        // Automatische Kennung (ohne LDAP_ATTR_ID) findet entryUUID selbst
        $auto = $this->auth(['LDAP_ATTR_ID' => ''])->authenticate('alice', 'Alice-Passwort-99');
        self::assertSame($id->id, $auto?->id);
        // bob: keine Gruppe
        self::assertSame([], $this->auth()->authenticate('bob', 'Bob-Passwort-99')?->groups);
    }

    public function testStartTlsOnPlainPort(): void
    {
        $a = $this->auth(['LDAP_URI' => 'ldap://127.0.0.1:' . self::$ldapPort, 'LDAP_START_TLS' => '1']);
        self::assertNotNull($a->authenticate('alice', 'Alice-Passwort-99'));
    }

    public function testWrongPasswordUnknownUserAndEmptyPassword(): void
    {
        $a = $this->auth();
        self::assertNull($a->authenticate('alice', 'falsch'));
        self::assertNull($a->authenticate('niemand', 'egal'));
        self::assertNull($a->authenticate('alice', ''), 'leeres Passwort darf nie als anonymer Bind durchgehen');
    }

    public function testFilterInjectionFindsNothing(): void
    {
        $a = $this->auth();
        foreach (['*', 'a*', '*)(uid=*', 'alice)(|(uid=*', 'bob)(uid=alice'] as $evil) {
            self::assertNull($a->authenticate($evil, 'Alice-Passwort-99'), $evil);
            self::assertNull($a->authenticate($evil, 'Bob-Passwort-99'), $evil);
        }
        // Mit dem Schutz bleibt ein „*“ auch bei der Diagnose ein gewöhnlicher Name ohne Treffer
        self::assertFalse($a->diagnose('*', null)['ok']);
    }

    public function testUntrustedCertificateIsRefused(): void
    {
        // In einem eigenen Prozess: OpenLDAP bildet den TLS-Kontext einmal je Prozess, die CA der anderen Tests gälte hier noch
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/Support/ldap-untrusted.php') . ' '
            . self::$ldapsPort . ' ' . escapeshellarg(self::SVC_DN) . ' ' . escapeshellarg(self::SVC_PW) . ' ' . escapeshellarg('ou=people,' . self::BASE) . ' 2>&1';
        $out = trim((string) shell_exec($cmd));
        self::assertSame('EXC', $out, 'Zertifikat einer unbekannten CA muss abgelehnt werden: ' . $out);
    }

    public function testPlainTextNeedsConfirmation(): void
    {
        $a = $this->auth(['LDAP_URI' => 'ldap://127.0.0.1:' . self::$ldapPort, 'LDAP_START_TLS' => '0']);
        try {
            $a->authenticate('alice', 'Alice-Passwort-99');
            self::fail('LdapException erwartet');
        } catch (LdapException $e) {
            self::assertStringContainsString('unverschlüsselt', $e->getMessage());
        }
        $ok = $this->auth(['LDAP_URI' => 'ldap://127.0.0.1:' . self::$ldapPort, 'LDAP_START_TLS' => '0', 'LDAP_ALLOW_PLAIN' => '1']);
        self::assertNotNull($ok->authenticate('alice', 'Alice-Passwort-99'));
    }

    public function testWrongServiceAccountAndBase(): void
    {
        $r = $this->auth(['LDAP_BIND_PASSWORD' => 'falsch'])->diagnose('alice', null);
        self::assertFalse($r['ok']);
        self::assertSame('bind', end($r['steps'])['step']);
        self::assertStringNotContainsString('falsch', json_encode($r['steps'], JSON_THROW_ON_ERROR));
        $r = $this->auth(['LDAP_USER_BASE' => 'ou=gibtsnicht,' . self::BASE])->diagnose('alice', null);
        self::assertFalse($r['ok']);
        self::assertSame('search', end($r['steps'])['step']);
    }

    public function testDiagnoseWithUserPassword(): void
    {
        $r = $this->auth()->diagnose('alice', 'Alice-Passwort-99');
        self::assertTrue($r['ok'], json_encode($r['steps']) ?: '');
        self::assertSame(['connect', 'bind', 'search', 'attributes', 'groups', 'user_bind'], array_column($r['steps'], 'step'));
        $r = $this->auth()->diagnose('alice', 'falsch');
        self::assertFalse($r['ok']);
    }

    public function testAnonymousSearchWithoutBindDn(): void
    {
        $a = $this->auth(['LDAP_BIND_DN' => '', 'LDAP_BIND_PASSWORD' => '']);
        self::assertNotNull($a->authenticate('alice', 'Alice-Passwort-99'));
    }

    public function testServerDown(): void
    {
        $a = $this->auth(['LDAP_URI' => 'ldaps://127.0.0.1:' . self::freePort()]);
        $this->expectException(LdapException::class);
        $a->authenticate('alice', 'Alice-Passwort-99');
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = (string) stream_socket_get_name($s, false);
        fclose($s);
        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /** @param list<string> $fallbacks */
    private static function which(string $bin, array $fallbacks): ?string
    {
        $p = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
        if ($p !== '') {
            return $p;
        }
        foreach ($fallbacks as $f) {
            if (is_executable($f)) {
                return $f;
            }
        }
        return null;
    }
}
