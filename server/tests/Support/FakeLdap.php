<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

use Polder\Auth\Ldap\LdapConnection;
use Polder\Auth\Ldap\LdapConnector;
use Polder\Auth\Ldap\LdapException;
use Polder\Auth\Ldap\LdapFilter;
use Polder\Auth\Ldap\LdapSettings;

/**
 * Test-Ersatz für einen Verzeichnisdienst im Speicher: Einträge mit Passwort, echte Auswertung von Suchfiltern
 * (RFC 4515 mit Maskierung), Mitschnitt aller Suchfilter und Binds (ohne Passwörter).
 */
final class FakeLdap implements LdapConnector
{
    /** @var array<string, array<string, list<string>>> DN → Attribute (Namen klein) */
    public array $entries = [];
    /** @var array<string, string> DN → Passwort */
    private array $passwords = [];
    /** @var list<string> */
    public array $filters = [];
    /** @var list<string> DNs, an denen ein Bind versucht wurde (null = anonym) */
    public array $binds = [];
    public bool $down = false;
    public int $opened = 0;

    /**
     * @param array<string, string|list<string>> $attrs
     */
    public function add(string $dn, array $attrs, ?string $password = null): void
    {
        $norm = [];
        foreach ($attrs as $k => $v) {
            $norm[strtolower($k)] = array_values((array) $v);
        }
        $this->entries[$dn] = $norm;
        if ($password !== null) {
            $this->passwords[$dn] = $password;
        }
    }

    public function remove(string $dn): void
    {
        unset($this->entries[$dn], $this->passwords[$dn]);
    }

    public function open(LdapSettings $settings): LdapConnection
    {
        if ($this->down) {
            throw new LdapException('Verbindung zum LDAP-Server nicht möglich (Test)');
        }
        if ($settings->problems() !== []) {
            throw new LdapException('LDAP-Einstellungen unvollständig (Test)');
        }
        $this->opened++;
        return new class($this) implements LdapConnection {
            public function __construct(private readonly FakeLdap $dir)
            {
            }

            public function bind(?string $dn, ?string $password): bool
            {
                return $this->dir->doBind($dn, $password);
            }

            public function search(string $baseDn, string $filter, array $attributes): array
            {
                return $this->dir->doSearch($baseDn, $filter, $attributes);
            }

            public function close(): void
            {
            }
        };
    }

    public function doBind(?string $dn, ?string $password): bool
    {
        $this->binds[] = $dn ?? '(anonym)';
        if ($dn === null) {
            return true;
        }
        // Wie ein echter Server mit „unauthenticated bind“ aus: leeres Passwort nie erfolgreich
        if ($password === null || $password === '') {
            return false;
        }
        return isset($this->passwords[$dn]) && hash_equals($this->passwords[$dn], $password);
    }

    /**
     * @param list<string> $attributes
     * @return list<array{dn: string, attrs: array<string, list<string>>}>
     */
    public function doSearch(string $baseDn, string $filter, array $attributes): array
    {
        $this->filters[] = $filter;
        $ast = self::parse($filter);
        $base = LdapFilter::normalizeDn($baseDn);
        $want = array_map('strtolower', $attributes);
        $out = [];
        foreach ($this->entries as $dn => $attrs) {
            $n = LdapFilter::normalizeDn($dn);
            if ($n !== $base && !str_ends_with($n, ',' . $base)) {
                continue;
            }
            if (!self::eval($ast, $attrs)) {
                continue;
            }
            $out[] = ['dn' => $dn, 'attrs' => array_intersect_key($attrs, array_flip($want))];
        }
        return $out;
    }

    // --- Filter-Auswertung ---------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function parse(string $f): array
    {
        $pos = 0;
        $node = self::parseNode($f, $pos);
        if ($pos !== strlen($f)) {
            throw new LdapException('Filter ungültig: Rest nach dem Ausdruck');
        }
        return $node;
    }

    /** @return array<string, mixed> */
    private static function parseNode(string $f, int &$pos): array
    {
        if (($f[$pos] ?? '') !== '(') {
            throw new LdapException('Filter ungültig: ( erwartet');
        }
        $pos++;
        $c = $f[$pos] ?? '';
        if ($c === '&' || $c === '|' || $c === '!') {
            $pos++;
            $kids = [];
            while (($f[$pos] ?? '') === '(') {
                $kids[] = self::parseNode($f, $pos);
            }
            if (($f[$pos] ?? '') !== ')') {
                throw new LdapException('Filter ungültig: ) erwartet');
            }
            $pos++;
            return ['op' => $c, 'kids' => $kids];
        }
        $end = $pos;
        $escaped = false;
        while ($end < strlen($f)) {
            if ($f[$end] === '\\') {
                // Maskierung: genau zwei Hex-Ziffern folgen
                if (preg_match('/^[0-9a-fA-F]{2}$/', substr($f, $end + 1, 2)) !== 1) {
                    throw new LdapException('Filter ungültig: Maskierung');
                }
                $end += 3;
                continue;
            }
            if ($f[$end] === '(') {
                throw new LdapException('Filter ungültig: unmaskierte ( im Wert');
            }
            if ($f[$end] === ')') {
                break;
            }
            $end++;
        }
        $item = substr($f, $pos, $end - $pos);
        if (($f[$end] ?? '') !== ')' || !str_contains($item, '=')) {
            throw new LdapException('Filter ungültig: Vergleich');
        }
        $pos = $end + 1;
        [$attr, $value] = explode('=', $item, 2);
        return ['op' => '=', 'attr' => strtolower($attr), 'value' => $value];
    }

    /**
     * @param array<string, mixed> $n
     * @param array<string, list<string>> $attrs
     */
    private static function eval(array $n, array $attrs): bool
    {
        switch ($n['op']) {
            case '&':
                foreach ($n['kids'] as $k) {
                    if (!self::eval($k, $attrs)) {
                        return false;
                    }
                }
                return true;
            case '|':
                foreach ($n['kids'] as $k) {
                    if (self::eval($k, $attrs)) {
                        return true;
                    }
                }
                return false;
            case '!':
                return !self::eval($n['kids'][0], $attrs);
        }
        $vals = $attrs[$n['attr']] ?? [];
        $pattern = $n['value'];
        if ($pattern === '*') {
            return $vals !== [];
        }
        // Teile an unmaskierten * trennen (Teilzeichenfolge), dann \xx dekodieren
        $parts = array_map(static fn (string $p): string => (string) preg_replace_callback('/\\\\([0-9a-fA-F]{2})/', static fn (array $m): string => chr((int) hexdec($m[1])), $p), explode('*', $pattern));
        foreach ($vals as $v) {
            $v = mb_strtolower($v);
            if (count($parts) === 1) {
                if ($v === mb_strtolower($parts[0])) {
                    return true;
                }
                continue;
            }
            $re = '/^' . implode('.*', array_map(static fn (string $p): string => preg_quote(mb_strtolower($p), '/'), $parts)) . '$/su';
            if (preg_match($re, $v) === 1) {
                return true;
            }
        }
        return false;
    }
}
