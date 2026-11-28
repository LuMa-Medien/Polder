<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

use Polder\Backup\BackupNotifier;

/** Test-Ersatz: merkt sich Hinweise an Nutzer. */
final class RecordingBackupNotifier implements BackupNotifier
{
    /** @var list<array{email: string, device: string, interval: int}> */
    public array $overdue = [];

    public function backupOverdue(array $user, array $device, ?\DateTimeImmutable $lastSuccess, int $intervalHours): bool
    {
        $this->overdue[] = ['email' => (string) $user['email'], 'device' => (string) $device['name'], 'interval' => $intervalHours];
        return true;
    }
}
