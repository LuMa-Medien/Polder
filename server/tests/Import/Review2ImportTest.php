<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Import\ImportOptions;
use Polder\Import\ImportRunHandler;
use Polder\Jobs\RetryLater;
use Polder\Jobs\StopSignal;
use Polder\Media\ExternalTool;

/**
 * Review Runde 2 – Takeout-Import: Bewegungsfoto-Verknüpfung nur bei zeitlicher Nähe, sauberes Anhalten
 * des Import-Jobs, Sandbox-Ausfall ist kein Dateifehler, Standard-Drosselung.
 */
final class Review2ImportTest extends ImportTestCase
{
    protected function tearDown(): void
    {
        ExternalTool::configure('none');
        parent::tearDown();
    }

    // M10: ein eigenständiges Video gleichen Namens (eigenes JSON, anderer Zeitpunkt) ist kein Bewegungsfoto-Teil
    public function testMotionLinkRequiresTemporalProximity(): void
    {
        $user = $this->createUser();
        TakeoutFixture::zip($this->dir . '/a.zip', [
            'Takeout/Google Fotos/Fotos von 2019/IMG_1234.HEIC' => TakeoutFixture::jpeg(1),
            'Takeout/Google Fotos/Fotos von 2019/IMG_1234.HEIC.json' => TakeoutFixture::json('IMG_1234.HEIC', 1_560_000_000),
            'Takeout/Google Fotos/Fotos von 2019/IMG_1234.MOV' => random_bytes(3000),
            'Takeout/Google Fotos/Fotos von 2019/IMG_1234.MOV.json' => TakeoutFixture::json('IMG_1234.MOV', 1_570_000_000),
            'Takeout/Google Fotos/Fotos von 2019/IMG_5678.HEIC' => TakeoutFixture::jpeg(2),
            'Takeout/Google Fotos/Fotos von 2019/IMG_5678.HEIC.json' => TakeoutFixture::json('IMG_5678.HEIC', 1_560_000_100),
            'Takeout/Google Fotos/Fotos von 2019/IMG_5678.MOV' => random_bytes(3001),
        ]);
        $this->importAll($user);
        $links = $this->db->all(
            "SELECT s.original_filename FROM media_links l JOIN media_sources s ON s.media_id = l.media_id WHERE l.kind = 'motion_part'",
        );
        // nur das Live-Foto-Video ohne eigenes JSON (erbt den Zeitpunkt) wird verknüpft
        self::assertSame(['IMG_5678.MOV'], array_column($links, 'original_filename'));
    }

    // N4: SIGTERM des Workers → Import hält zwischen zwei Dateien an und wird später fortgesetzt
    public function testImportJobStopsCleanlyOnWorkerStop(): void
    {
        $user = $this->createUser();
        TakeoutFixture::standard($this->dir);
        $run = $this->startRun($user);
        $stop = $this->c->get(StopSignal::class);
        $stop->request();
        try {
            $this->c->get(ImportRunHandler::class)->handle(['run_id' => $run]);
            self::fail('RetryLater erwartet');
        } catch (RetryLater $e) {
            self::assertFalse($e->countsAttempt);
            self::assertStringContainsString('angehalten', $e->getMessage());
        }
        self::assertNotSame('done', $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$run]));
    }

    // A1: Sandbox startet nicht → Importlauf pausiert (RetryLater + Alarm), keine Dateifehler
    public function testSandboxFailureDoesNotMarkEntriesAsErrors(): void
    {
        $user = $this->createUser();
        TakeoutFixture::zip($this->dir . '/a.zip', [
            'Takeout/Google Fotos/Fotos von 2020/NOJSON.jpg' => TakeoutFixture::jpeg(3),
        ]);
        $fake = POLDER_TEST_TMP . '/fake-bwrap-import';
        @mkdir($fake, 0777, true);
        file_put_contents("$fake/bwrap", "#!/bin/sh\necho 'bwrap: No permissions to create new namespace' >&2\nexit 1\n");
        chmod("$fake/bwrap", 0755);
        $oldPath = (string) getenv('PATH');
        putenv("PATH=$fake:$oldPath");
        ExternalTool::configure('bwrap');
        try {
            $run = $this->startRun($user);
            try {
                $this->c->get(ImportRunHandler::class)->handle(['run_id' => $run]);
                self::fail('RetryLater erwartet');
            } catch (RetryLater) {
            }
            self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND state = 'error'", [$run]));
            self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media'));
        } finally {
            putenv("PATH=$oldPath");
        }
    }

    // Standard-Drosselung für einen kleinen Server (40 GB SSD)
    public function testDefaultMaxPendingIsFiveGb(): void
    {
        self::assertSame(5, ImportOptions::DEFAULT_MAX_PENDING_GB);
        $run = $this->startRun($this->createUser());
        $stats = json_decode((string) $this->db->value('SELECT stats FROM import_runs WHERE id = ?', [$run]), true);
        self::assertEquals(5, $stats['options']['max_pending_gb']);
    }
}
