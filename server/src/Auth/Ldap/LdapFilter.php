<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/** Suchfilter (RFC 4515) und Namen (DN): Escaping und Vergleich. */
final class LdapFilter
{
    /** Wert für einen Filter maskieren: \ * ( ) und NUL als \xx (RFC 4515 §3). */
    public static function escape(string $value): string
    {
        return strtr($value, ['\\' => '\\5c', '*' => '\\2a', '(' => '\\28', ')' => '\\29', "\0" => '\\00']);
    }

    /**
     * Platzhalter {name} der Vorlage durch maskierte Werte ersetzen (in einem Durchgang: Werte werden nie selbst
     * wieder als Platzhalter gelesen). Unbekannte Platzhalter bleiben stehen und fallen in problem() auf.
     *
     * @param array<string, string> $values
     */
    public static function build(string $template, array $values): string
    {
        return (string) preg_replace_callback('/\{([a-z]+)\}/', static fn (array $m): string => array_key_exists($m[1], $values) ? self::escape($values[$m[1]]) : $m[0], $template);
    }

    /**
     * Fehlermeldung zur Filtervorlage oder null: muss ein vollständiger, geklammerter Filter sein, ausgewogene
     * Klammern haben und darf nur die erlaubten Platzhalter enthalten.
     *
     * @param list<string> $required Platzhalter, die vorkommen müssen
     * @param list<string> $allowed
     */
    public static function problem(string $template, array $required, array $allowed): ?string
    {
        $t = trim($template);
        if ($t === '' || $t[0] !== '(' || !str_ends_with($t, ')')) {
            return 'Filter in Klammern erwartet, z. B. (uid={username})';
        }
        $depth = 0;
        $escaped = false;
        $len = strlen($t);
        for ($i = 0; $i < $len; $i++) {
            $c = $t[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($c === '\\') {
                $escaped = true;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth < 0 || ($depth === 0 && $i !== $len - 1)) {
                    return 'Klammern des Filters stimmen nicht';
                }
            }
        }
        if ($depth !== 0) {
            return 'Klammern des Filters stimmen nicht';
        }
        preg_match_all('/\{([^}]*)\}/', $t, $m);
        foreach ($m[1] as $name) {
            if (!in_array($name, $allowed, true)) {
                return 'Unbekannter Platzhalter {' . $name . '} (erlaubt: {' . implode('}, {', $allowed) . '})';
            }
        }
        foreach ($required as $name) {
            if (!in_array($name, $m[1], true)) {
                return 'Der Platzhalter {' . $name . '} fehlt';
            }
        }
        return null;
    }

    /** DN für den Vergleich vereinheitlichen: Groß-/Kleinschreibung und Leerraum um , = + entfallen. */
    public static function normalizeDn(string $dn): string
    {
        return (string) preg_replace('/\s*([,=+;])\s*/', '$1', mb_strtolower(trim($dn)));
    }

    /** Wert des ersten RDN eines DN (cn=Admins,ou=… → Admins). */
    public static function firstRdnValue(string $dn): string
    {
        $parts = preg_split('/(?<!\\\\),/', $dn) ?: [$dn];
        $rdn = trim($parts[0]);
        $eq = strpos($rdn, '=');
        return $eq === false ? $rdn : trim(str_replace('\\,', ',', substr($rdn, $eq + 1)));
    }
}
