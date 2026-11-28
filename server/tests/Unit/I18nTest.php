<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Polder\I18n\Translator;
use Polder\Settings\SettingsRegistry;

/** Übersetzer: Sprachwahl, Rückfall, Platzhalter, Plural und gleiche Schlüssel in en/de. */
final class I18nTest extends TestCase
{
    protected function tearDown(): void
    {
        Translator::resetAll();
    }

    /** @return list<string> */
    private static function placeholders(string $msg): array
    {
        preg_match_all('/\{\s*(\w+)\s*[,}]/', $msg, $m);
        $names = array_unique($m[1]);
        sort($names);
        return $names;
    }

    public function testCatalogsHaveTheSameKeysAndPlaceholders(): void
    {
        $en = Translator::catalog('en');
        $de = Translator::catalog('de');
        self::assertNotEmpty($en);
        self::assertSame([], array_values(array_diff(array_keys($en), array_keys($de))), 'fehlt in de');
        self::assertSame([], array_values(array_diff(array_keys($de), array_keys($en))), 'fehlt in en');
        foreach ($en as $k => $msg) {
            self::assertSame(self::placeholders($msg), self::placeholders($de[$k]), "Platzhalter von $k");
        }
    }

    public function testNormalizeAndAcceptLanguage(): void
    {
        self::assertSame('de', Translator::normalize('de_DE.UTF-8'));
        self::assertSame('en', Translator::normalize('EN-us'));
        self::assertNull(Translator::normalize('fr'));
        self::assertNull(Translator::normalize('C'));
        self::assertSame('de', Translator::fromAcceptLanguage('fr;q=0.9, de-AT;q=0.8, en;q=0.5'));
        self::assertSame('en', Translator::fromAcceptLanguage('en;q=0.4, de;q=0.2'));
        self::assertNull(Translator::fromAcceptLanguage('fr, es'));
    }

    public function testLocalePrecedenceUserBeforeAcceptBeforeDefault(): void
    {
        self::assertSame('en', Translator::locale());
        Translator::setDefault('de');
        self::assertSame('de', Translator::locale());
        Translator::setAccept('en');
        self::assertSame('en', Translator::locale());
        Translator::setUser('de');
        self::assertSame('de', Translator::locale());
        Translator::resetRequest();
        self::assertSame('de', Translator::locale(), 'Instanz-Standard bleibt');
    }

    public function testFallbackAndMarkers(): void
    {
        self::assertSame('err.does_not_exist', Translator::t('err.does_not_exist'));
        self::assertSame('Not found', Translator::t('err.not_found'));
        self::assertSame('Nicht gefunden', Translator::t('err.not_found', [], 'de'));
        $m = Translator::m('err.allowed', ['values' => 'a, b']);
        self::assertSame('Allowed: a, b', Translator::render($m, 'en'));
        self::assertSame('Erlaubt: a, b', Translator::render($m, 'de'));
        self::assertSame('Klartext bleibt', Translator::render('Klartext bleibt', 'en'));
    }

    public function testPluralAndNumbers(): void
    {
        self::assertSame('1 file', Translator::format('{n, plural, one {# file} other {# files}}', ['n' => 1], 'en'));
        self::assertSame('1.234 Dateien', Translator::format('{n, plural, one {# Datei} other {# Dateien}}', ['n' => 1234], 'de'));
        self::assertSame('1,234 files', Translator::format('{n, plural, one {# file} other {# files}}', ['n' => 1234], 'en'));
        self::assertSame('2,5 GB', Translator::format('{x, number, 1} GB', ['x' => 2.5], 'de'));
        self::assertSame('2.5 GB', Translator::format('{x, number, 1} GB', ['x' => 2.5], 'en'));
    }

    /** Alle Beschriftungen der Einstellungen (Schlüssel mit Großbuchstaben, z. B. setting.FCM_SENDER_ID.label) werden übersetzt. */
    public function testSettingsLabelsAndHelpAreRendered(): void
    {
        $keys = array_values(SettingsRegistry::GROUPS);
        foreach (SettingsRegistry::all() as $def) {
            $keys[] = $def['label'];
            if (isset($def['help'])) {
                $keys[] = $def['help'];
            }
        }
        foreach (['en', 'de'] as $locale) {
            foreach ($keys as $key) {
                $text = Translator::render($key, $locale);
                self::assertNotSame($key, $text, "$locale: $key nicht übersetzt");
                self::assertNotSame('', trim($text), "$locale: $key leer");
            }
        }
        self::assertSame('Firebase: Sender-ID (Projektnummer)', Translator::render('setting.FCM_SENDER_ID.label', 'de'));
    }
}
