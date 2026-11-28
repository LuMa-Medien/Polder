<?php

declare(strict_types=1);

namespace Polder\I18n;

/**
 * Mehrsprachigkeit (Deutsch, Englisch; Standard und Rückfall: Englisch).
 *
 * Texte stehen schlüsselbasiert in server/lang/{en,de}.php. Platzhalter: {name}; Plural:
 * {n, plural, one {# Datei} other {# Dateien}} („#“ = die Zahl). Fehlt ein Schlüssel in der Sprache, gilt Englisch,
 * fehlt er auch dort, wird der Schlüssel selbst ausgegeben.
 *
 * Ein „Marker“ ist ein Text, der erst bei der Ausgabe übersetzt wird: der Schlüssel, optional mit „?{json}“ für Parameter.
 * So können Fehlermeldungen (ApiException), Validierungsfelder und CLI-Ausgaben schon beim Auslösen Schlüssel tragen und
 * werden zuletzt in der Sprache des Empfängers dargestellt (render()).
 *
 * Sprache einer Anfrage: Konto (users.locale) vor Accept-Language vor Instanz-Standard (DEFAULT_LOCALE).
 */
final class Translator
{
    public const LOCALES = ['en', 'de'];
    public const FALLBACK = 'en';

    /** @var array<string, array<string, string>> */
    private static array $catalogs = [];
    private static string $default = self::FALLBACK;
    private static ?string $user = null;
    private static ?string $accept = null;
    private static ?string $forced = null;

    /** Passende unterstützte Sprache zu „de“, „de-AT“, „de_DE.UTF-8“ …; sonst null. */
    public static function normalize(?string $tag): ?string
    {
        if ($tag === null) {
            return null;
        }
        $tag = strtolower(trim($tag));
        if ($tag === '' || $tag === 'c' || $tag === 'posix') {
            return null;
        }
        $base = preg_split('/[-_.@]/', $tag)[0] ?? '';
        return in_array($base, self::LOCALES, true) ? $base : null;
    }

    /** Beste Sprache aus einem Accept-Language-Header (nach q-Wert), null wenn keine unterstützte. */
    public static function fromAcceptLanguage(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $best = null;
        $bestQ = -1.0;
        foreach (explode(',', $header) as $part) {
            $bits = explode(';', trim($part));
            $q = 1.0;
            foreach (array_slice($bits, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/i', $param, $m)) {
                    $q = (float) $m[1];
                }
            }
            $loc = self::normalize($bits[0]);
            if ($loc !== null && $q > 0 && $q > $bestQ) {
                $best = $loc;
                $bestQ = $q;
            }
        }
        return $best;
    }

    public static function setDefault(?string $locale): void
    {
        self::$default = self::normalize($locale) ?? self::FALLBACK;
    }

    public static function defaultLocale(): string
    {
        return self::$default;
    }

    public static function setUser(?string $locale): void
    {
        self::$user = self::normalize($locale);
    }

    public static function setAccept(?string $header): void
    {
        self::$accept = self::fromAcceptLanguage($header);
    }

    /** Sprache fest vorgeben (z. B. CLI --lang, Tests); null hebt auf. */
    public static function force(?string $locale): void
    {
        self::$forced = self::normalize($locale);
    }

    /** Kontext einer Anfrage zurücksetzen (Instanz-Standard und erzwungene Sprache bleiben). */
    public static function forced(): ?string
    {
        return self::$forced;
    }

    public static function resetRequest(): void
    {
        self::$user = null;
        self::$accept = null;
    }

    public static function resetAll(): void
    {
        self::$user = null;
        self::$accept = null;
        self::$forced = null;
        self::$default = self::FALLBACK;
    }

    /** Wirksame Sprache: erzwungen, Konto, Accept-Language, Instanz-Standard. */
    public static function locale(): string
    {
        return self::$forced ?? self::$user ?? self::$accept ?? self::$default;
    }

    /** @param array<string, scalar|null> $params */
    public static function t(string $key, array $params = [], ?string $locale = null): string
    {
        $locale = self::normalize($locale) ?? self::locale();
        $msg = self::catalog($locale)[$key] ?? self::catalog(self::FALLBACK)[$key] ?? null;
        if ($msg === null) {
            return $key;
        }
        return self::format($msg, $params, $locale);
    }

    public static function has(string $key): bool
    {
        return isset(self::catalog(self::FALLBACK)[$key]);
    }

    /**
     * Marker für einen erst später (in der Sprache des Empfängers) übersetzten Text.
     *
     * @param array<string, scalar|null> $params
     */
    public static function m(string $key, array $params = []): string
    {
        return $params === [] ? $key : $key . '?' . json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Marker (oder Klartext) in $locale darstellen; Klartext bleibt unverändert. */
    public static function render(string $text, ?string $locale = null): string
    {
        if (!preg_match('/^([a-z][a-z0-9_]*(?:\.[A-Za-z0-9_]+)+)(?:\?(\{.*\}))?$/s', $text, $m)) {
            return $text;
        }
        if (!self::has($m[1])) {
            return $text;
        }
        $params = isset($m[2]) ? json_decode($m[2], true) : [];
        return self::t($m[1], is_array($params) ? $params : [], $locale);
    }

    /** @return array<string, string> */
    public static function catalog(string $locale): array
    {
        if (!isset(self::$catalogs[$locale])) {
            $file = dirname(__DIR__, 2) . '/lang/' . $locale . '.php';
            $data = is_readable($file) ? require $file : [];
            self::$catalogs[$locale] = is_array($data) ? $data : [];
        }
        return self::$catalogs[$locale];
    }

    /** @param array<string, scalar|null> $params */
    public static function format(string $msg, array $params, string $locale): string
    {
        $out = '';
        $len = strlen($msg);
        $i = 0;
        while ($i < $len) {
            $c = $msg[$i];
            if ($c !== '{') {
                $out .= $c;
                $i++;
                continue;
            }
            $end = self::matchBrace($msg, $i);
            if ($end === null) {
                $out .= substr($msg, $i);
                break;
            }
            $inner = substr($msg, $i + 1, $end - $i - 1);
            $out .= self::replacement($inner, $params, $locale);
            $i = $end + 1;
        }
        return $out;
    }

    /** @param array<string, scalar|null> $params */
    private static function replacement(string $inner, array $params, string $locale): string
    {
        if (preg_match('/^\s*(\w+)\s*,\s*plural\s*,(.*)$/s', $inner, $m)) {
            $n = $params[$m[1]] ?? 0;
            $num = is_numeric($n) ? $n + 0 : 0;
            $forms = self::pluralForms($m[2]);
            $cat = $num == 1 ? 'one' : 'other';
            $form = $forms['=' . $num] ?? $forms[$cat] ?? $forms['other'] ?? '';
            $form = self::format($form, $params, $locale);
            return str_replace('#', self::number($num, $locale), $form);
        }
        if (preg_match('/^\s*(\w+)\s*,\s*number\s*(?:,\s*(\d)\s*)?$/', $inner, $m)) {
            $n = $params[$m[1]] ?? 0;
            return self::number(is_numeric($n) ? $n + 0 : 0, $locale, isset($m[2]) ? (int) $m[2] : null);
        }
        $name = trim($inner);
        return array_key_exists($name, $params) ? (string) $params[$name] : '{' . $inner . '}';
    }

    /** @return array<string, string> */
    private static function pluralForms(string $spec): array
    {
        $forms = [];
        $i = 0;
        $len = strlen($spec);
        while ($i < $len) {
            if (!preg_match('/\G\s*(=?\w+)\s*\{/', $spec, $m, 0, $i)) {
                break;
            }
            $open = $i + strlen($m[0]) - 1;
            $end = self::matchBrace($spec, $open);
            if ($end === null) {
                break;
            }
            $forms[$m[1]] = substr($spec, $open + 1, $end - $open - 1);
            $i = $end + 1;
        }
        return $forms;
    }

    private static function matchBrace(string $s, int $open): ?int
    {
        $depth = 0;
        for ($i = $open, $n = strlen($s); $i < $n; $i++) {
            if ($s[$i] === '{') {
                $depth++;
            } elseif ($s[$i] === '}' && --$depth === 0) {
                return $i;
            }
        }
        return null;
    }

    /** Zahl mit Tausendertrennung der Sprache (de: 1.234,5; en: 1,234.5). */
    public static function number(int|float $n, ?string $locale = null, ?int $decimals = null): string
    {
        $locale ??= self::locale();
        $decimals ??= is_float($n) && floor($n) != $n ? 1 : 0;
        return $locale === 'de'
            ? number_format($n, $decimals, ',', '.')
            : number_format($n, $decimals, '.', ',');
    }

    /** Datum und Uhrzeit in der Schreibweise der Sprache (de: 18.11.2026, 14:30; en: 2026-11-18 14:30). */
    public static function dateTime(\DateTimeInterface $d, ?string $locale = null): string
    {
        return $d->format(($locale ?? self::locale()) === 'de' ? 'd.m.Y, H:i' : 'Y-m-d H:i');
    }
}
