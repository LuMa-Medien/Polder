<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Polder\Auth\Ldap\GroupMap;
use Polder\Auth\Ldap\LdapAuthenticator;
use Polder\Auth\Ldap\LdapFilter;
use Polder\Auth\Ldap\LdapSettings;
use Polder\Config\Config;

/** Filter-Escaping (RFC 4515), DN-Vergleich, Gruppen-Zuordnung und Einstellungsprüfung ohne Verzeichnis. */
final class LdapFilterTest extends TestCase
{
    public function testEscapeFollowsRfc4515(): void
    {
        self::assertSame('alice', LdapFilter::escape('alice'));
        self::assertSame('\\2a', LdapFilter::escape('*'));
        self::assertSame('\\28a\\29', LdapFilter::escape('(a)'));
        self::assertSame('a\\5cb', LdapFilter::escape('a\\b'));
        self::assertSame('a\\00b', LdapFilter::escape("a\0b"));
        self::assertSame('\\2a\\29\\28uid=\\2a', LdapFilter::escape('*)(uid=*'));
        // Umlaute und andere Mehrbyte-Zeichen bleiben (UTF-8 ist erlaubt)
        self::assertSame('jürgen', LdapFilter::escape('jürgen'));
    }

    public function testBuildSubstitutesOnceAndEscapes(): void
    {
        self::assertSame('(&(objectClass=person)(uid=a\\29\\28b))', LdapFilter::build('(&(objectClass=person)(uid={username}))', ['username' => 'a)(b']));
        // Ein Wert, der selbst wie ein Platzhalter aussieht, wird nicht noch einmal ersetzt
        self::assertSame('(uid={dn})(member=cn=x)', LdapFilter::build('(uid={username})(member={dn})', ['username' => '{dn}', 'dn' => 'cn=x']));
        // Unbekannte Platzhalter bleiben stehen (die Prüfung der Einstellung lehnt sie vorher ab)
        self::assertSame('(x={foo})', LdapFilter::build('(x={foo})', ['username' => 'u']));
    }

    public function testTemplateValidation(): void
    {
        $ok = static fn (string $t): ?string => LdapFilter::problem($t, ['username'], ['username']);
        self::assertNull($ok('(uid={username})'));
        self::assertNull($ok('(&(objectClass=person)(|(uid={username})(mail={username})))'));
        self::assertNotNull($ok('uid={username}'), 'Klammern fehlen');
        self::assertNotNull($ok('(uid={username}'), 'unausgewogen');
        self::assertNotNull($ok('(uid={username}))'), 'zu viele schließende');
        self::assertNotNull($ok('(uid=a)(uid={username})'), 'zwei Ausdrücke');
        self::assertNotNull($ok('(uid=alice)'), 'Platzhalter fehlt');
        self::assertNotNull($ok('(uid={user})'), 'unbekannter Platzhalter');
        self::assertNotNull($ok(''));
    }

    public function testDnHelpers(): void
    {
        self::assertSame('cn=admins,ou=groups,dc=example,dc=org', LdapFilter::normalizeDn(' CN=Admins , OU=Groups,DC=Example, DC=org '));
        self::assertSame('Admins', LdapFilter::firstRdnValue('CN=Admins,OU=Groups,DC=example,DC=org'));
        self::assertSame('Meier, Anna', LdapFilter::firstRdnValue('CN=Meier\\, Anna,OU=x'));
        self::assertSame('plain', LdapFilter::firstRdnValue('plain'));
    }

    public function testUsernamePlausibility(): void
    {
        self::assertTrue(LdapAuthenticator::plausibleUsername('alice'));
        self::assertTrue(LdapAuthenticator::plausibleUsername('alice@example.org'));
        self::assertTrue(LdapAuthenticator::plausibleUsername('DOMAIN\\alice'));
        self::assertFalse(LdapAuthenticator::plausibleUsername(''));
        self::assertFalse(LdapAuthenticator::plausibleUsername("a\0b"));
        self::assertFalse(LdapAuthenticator::plausibleUsername("a\nb"));
        self::assertFalse(LdapAuthenticator::plausibleUsername(str_repeat('a', 257)));
        self::assertFalse(LdapAuthenticator::plausibleUsername("\xff\xfe"));
    }

    public function testGroupMapNormalizeRejectsNonsense(): void
    {
        foreach ([
            'text', [['group' => '']], [['group' => 'x']], [['group' => 'x', 'role' => 'Böse Rolle']],
            [['group' => 'x', 'org' => 'abc']], [['group' => 'x', 'org' => 3, 'orgRole' => 'chef']], ['group' => 'x'], [1],
        ] as $bad) {
            self::assertNotNull(GroupMap::normalize($bad)['error'], json_encode($bad) ?: '');
        }
        $ok = GroupMap::normalize([['group' => ' Admins ', 'role' => 'betrachter'], ['group' => 'g2', 'org' => '4'], ['group' => 'g3', 'instanceAdmin' => true]]);
        self::assertNull($ok['error']);
        self::assertSame('Admins', $ok['rules'][0]['group']);
        self::assertSame(4, $ok['rules'][1]['org']);
        self::assertSame('member', $ok['rules'][1]['orgRole'], 'Standard-Organisationsrolle');
        self::assertTrue($ok['rules'][2]['instanceAdmin']);
    }

    public function testGroupMatchingByNameOrDn(): void
    {
        $groups = [['dn' => 'CN=Polder-Admins,OU=Gruppen,DC=example,DC=org', 'name' => 'Polder-Admins']];
        $byName = ['group' => 'polder-admins', 'role' => 'x', 'instanceAdmin' => false, 'org' => null, 'orgRole' => null];
        $byDn = ['group' => 'cn=polder-admins, ou=gruppen,dc=example,dc=org'] + $byName;
        $other = ['group' => 'ou=gruppen,dc=example,dc=org'] + $byName;
        self::assertTrue(GroupMap::matches($byName, $groups));
        self::assertTrue(GroupMap::matches($byDn, $groups));
        self::assertFalse(GroupMap::matches($other, $groups), 'ein DN passt nur ganz');
        self::assertFalse(GroupMap::matches(['group' => 'admins'] + $byName, $groups), 'Name nur ganz, keine Teilzeichenfolge');
    }

    public function testEvaluate(): void
    {
        $rules = GroupMap::parse(json_encode([
            ['group' => 'a', 'role' => 'rolle-a'],
            ['group' => 'b', 'role' => 'rolle-b'],
            ['group' => 'c', 'org' => 1, 'orgRole' => 'viewer'],
            ['group' => 'd', 'org' => 1, 'orgRole' => 'admin'],
            ['group' => 'e', 'org' => 2, 'orgRole' => 'member'],
            ['group' => 'f', 'instanceAdmin' => true],
        ]));
        $g = static fn (string ...$n): array => array_map(static fn (string $x): array => ['dn' => "cn=$x,dc=x", 'name' => $x], $n);
        $r = GroupMap::evaluate($rules, $g('b', 'a', 'c', 'd'));
        self::assertSame('rolle-a', $r['role'], 'erste passende Zuordnung in der Reihenfolge der Liste');
        self::assertSame([1 => 'admin'], $r['orgs'], 'stärkste Organisationsrolle');
        self::assertFalse($r['instanceAdmin']);
        self::assertTrue($r['managesRole'] && $r['managesAdmin']);
        self::assertSame([1, 2], $r['managedOrgs']);
        $none = GroupMap::evaluate($rules, $g('zzz'));
        self::assertNull($none['role']);
        self::assertSame([], $none['orgs']);
        self::assertTrue(GroupMap::evaluate($rules, $g('f'))['instanceAdmin']);
        self::assertSame([], GroupMap::parse(null));
        self::assertSame([], GroupMap::parse('kaputt'));
    }

    public function testSettingsProblemsAndHiddenPassword(): void
    {
        $s = static fn (array $v): LdapSettings => LdapSettings::fromConfig(Config::fromArray($v));
        $base = ['LDAP_ENABLED' => '1', 'LDAP_URI' => 'ldaps://ldap.example.org', 'LDAP_USER_BASE' => 'ou=p,dc=x'];
        self::assertSame([], $s($base)->problems());
        self::assertNotSame([], $s(['LDAP_URI' => ''] + $base)->problems());
        self::assertNotSame([], $s(['LDAP_USER_BASE' => ''] + $base)->problems());
        self::assertNotSame([], $s(['LDAP_URI' => 'ldap://h', 'LDAP_START_TLS' => '0'] + $base)->problems(), 'unverschlüsselt');
        self::assertSame([], $s(['LDAP_URI' => 'ldap://h', 'LDAP_START_TLS' => '0', 'LDAP_ALLOW_PLAIN' => '1'] + $base)->problems());
        self::assertSame([], $s(['LDAP_URI' => 'ldap://h'] + $base)->problems(), 'StartTLS ist Standard');
        self::assertNotSame([], $s(['LDAP_BIND_DN' => 'cn=x,dc=y'] + $base)->problems(), 'Bind-DN ohne Passwort');
        self::assertNotSame([], $s(['LDAP_URI' => 'ldaps://h, http://x'] + $base)->problems());
        self::assertNotSame([], $s(['LDAP_GROUP_BASE' => 'ou=g,dc=x', 'LDAP_GROUP_FILTER' => '(member=x)'] + $base)->problems());
        self::assertTrue($s(['LDAP_URI' => 'ldaps://a,ldaps://b:6360'] + $base)->uris === ['ldaps://a', 'ldaps://b:6360']);
        // Das Bind-Passwort steht in keiner Ausgabe des Objekts
        $dump = print_r($s(['LDAP_BIND_DN' => 'cn=x,dc=y', 'LDAP_BIND_PASSWORD' => 'top-secret-pw'] + $base), true) . var_export($s(['LDAP_BIND_PASSWORD' => 'top-secret-pw'] + $base)->__debugInfo(), true);
        self::assertStringNotContainsString('top-secret-pw', $dump);
    }
}
