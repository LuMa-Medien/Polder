<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Maintenance\Scheduler;
use Polder\Tests\TestCase;

final class SchedulerTest extends TestCase
{
    private function at(string $iso): \DateTimeImmutable
    {
        return new \DateTimeImmutable($iso);
    }

    public function testTickPlansPeriodicJobs(): void
    {
        $s = $this->c->get(Scheduler::class);
        // Erster Takt (Mittwoch 2026-10-14 10:02 UTC): alles fällig (Nachholen)
        $first = $s->tick($this->at('2026-10-14T10:02:00Z'));
        sort($first);
        self::assertSame(['backup.schedule', 'domains.check', 'files.cleanup', 'files.lrv_backfill', 'files.preview_backfill', 'maintenance.cleanup', 'metrics.rollup', 'monitor.check', 'packs.compact', 'previews.cleanup', 'storage.scrub', 'trash.purge', 'update.check'], $first);
        self::assertSame('packs', $this->db->value("SELECT queue FROM jobs WHERE type = 'packs.compact'"));
        self::assertSame('maintenance', $this->db->value("SELECT queue FROM jobs WHERE type = 'storage.scrub'"));
        self::assertNotNull($this->db->value("SELECT value FROM system_state WHERE key = 'schedule:trash.purge'"));

        // 5 Minuten später: nur monitor.check und metrics.rollup (laufen direkt im Takt, kein Job in der maintenance-Queue)
        self::assertSame(['monitor.check', 'metrics.rollup'], $s->tick($this->at('2026-10-14T10:07:00Z')));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type IN ('monitor.check', 'backup.schedule')"));
        $this->db->exec("UPDATE jobs SET state = 'done'");

        // nächste volle Stunde: stündliche Jobs
        $planned = $s->tick($this->at('2026-10-14T11:00:30Z'));
        sort($planned);
        self::assertSame(['backup.schedule', 'files.lrv_backfill', 'files.preview_backfill', 'maintenance.cleanup', 'metrics.rollup', 'monitor.check', 'previews.cleanup'], $planned);

        // nachts 02:00: packs.compact + tägliches trash.purge
        $planned = $s->tick($this->at('2026-10-15T02:01:00Z'));
        sort($planned);
        self::assertSame(['backup.schedule', 'files.lrv_backfill', 'files.preview_backfill', 'maintenance.cleanup', 'metrics.rollup', 'monitor.check', 'packs.compact', 'previews.cleanup', 'trash.purge'], $planned);
        self::assertNotContains('packs.compact', $s->tick($this->at('2026-10-15T02:06:00Z')));

        // Sonntag 04:00: Scrubbing
        self::assertNotContains('storage.scrub', $s->tick($this->at('2026-10-18T03:55:00Z')));
        self::assertContains('storage.scrub', $s->tick($this->at('2026-10-18T04:00:00Z')));
        self::assertNotContains('storage.scrub', $s->tick($this->at('2026-10-18T09:00:00Z')));
        // verpasster Termin (Server war aus) wird nachgeholt
        self::assertContains('storage.scrub', $s->tick($this->at('2026-10-26T08:00:00Z')));
    }

    public function testDueSince(): void
    {
        $now = $this->at('2026-10-15T01:30:00Z'); // Donnerstag
        self::assertSame('2026-10-14T02:00:00+00:00', Scheduler::dueSince('daily@02:00', $now)?->format(DATE_ATOM));
        self::assertSame('2026-10-11T04:00:00+00:00', Scheduler::dueSince('weekly@0 04:00', $now)?->format(DATE_ATOM));
        self::assertSame('2026-10-15T01:00:00+00:00', Scheduler::dueSince('hourly', $now)?->format(DATE_ATOM));
        self::assertNull(Scheduler::dueSince('tick', $now));
    }
}
