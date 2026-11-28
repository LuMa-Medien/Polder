<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\I18n\Translator;
use Polder\Import\ImportReport;
use Polder\Notify\Notifier;

/** Ausgaben des Takeout-Imports (Bericht, Abschluss, Benachrichtigung) in beiden Sprachen; Meldungen in der DB sind Marker. */
final class TakeoutI18nTest extends ImportTestCase
{
    public function testReportAndNotificationFollowTheLanguage(): void
    {
        $user = $this->createUser();
        TakeoutFixture::standard($this->dir);
        $run = $this->importAll($user);
        $report = new ImportReport($this->db);

        // Meldungen liegen sprachneutral als Marker in der DB
        $messages = array_column($this->db->all("SELECT message FROM import_entries WHERE run_id = ? AND message IS NOT NULL", [$run]), 'message');
        self::assertNotSame([], $messages);
        foreach ($messages as $m) {
            self::assertMatchesRegularExpression('/^import\.msg\.[a-z_]+(\?\{.*\})?$/s', (string) $m);
        }

        // Benachrichtigung: Titel und Text sind Marker, erst die Ausgabe wählt die Sprache
        self::assertCount(1, $this->notes);
        Translator::force('en');
        $problems = $report->problems($run);
        $reasons = array_column(array_filter($problems, static fn (array $p): bool => $p['category'] === ImportReport::CAT_NOTE || $p['category'] === ImportReport::CAT_NO_JSON), 'reason');
        self::assertNotSame([], $reasons);
        foreach ($reasons as $r) {
            self::assertDoesNotMatchRegularExpression('/nicht|Datei|Fehler|Eintr/', $r);
        }
        self::assertSame('Error', Translator::t(ImportReport::CAT_ERROR));
        self::assertSame('Fehler', Translator::t(ImportReport::CAT_ERROR, [], 'de'));

        $lines = $report->completionLines($run);
        self::assertContains($lines[0], ['Not finished yet – do NOT delete the ZIP files:', 'All three product groups are done – the ZIP files can be deleted.']);
        foreach ($lines as $l) {
            self::assertDoesNotMatchRegularExpression('/nicht|Datei\b|ZIP-Dateien können|Hinweis:/', $l);
        }
        $rows = $report->groupTable($run);
        self::assertSame('Google Photos', $rows[0][0]);
        self::assertSame('Other products', $rows[2][0]);

        Translator::force('de');
        self::assertSame('Google Fotos', $report->groupTable($run)[0][0]);
        self::assertSame('Übrige Produkte', $report->groupTable($run)[2][0]);
        self::assertSame('Takeout-Import abgeschlossen', Translator::render('import.notify.done_title'));
        Translator::force('en');
        self::assertSame('Takeout import finished', Translator::render('import.notify.done_title'));
        self::assertSame(
            '13 files imported, 1 duplicate, 2 problems; Google Takeout: 1 archive(s)',
            Translator::render(Translator::m('import.notify.done_body', ['imported' => 13, 'duplicates' => 1, 'problems' => 2, 'drive' => 0, 'archives' => 1])),
        );
        self::assertInstanceOf(Notifier::class, $this->c->get(Notifier::class));
    }
}
