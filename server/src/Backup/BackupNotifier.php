<?php

declare(strict_types=1);

namespace Polder\Backup;

/**
 * Hinweise an den Nutzer eines Geräts (Mail). Fehler beim Versand stören nie den Ablauf.
 */
interface BackupNotifier
{
    /**
     * Gerät hatte länger als 2 × intervalHours kein erfolgreiches Backup.
     *
     * @param array<string, mixed> $user Zeile aus users (email, display_name)
     * @param array<string, mixed> $device Zeile aus devices (name, kind)
     * @return bool true, wenn die Mail verschickt wurde
     */
    public function backupOverdue(array $user, array $device, ?\DateTimeImmutable $lastSuccess, int $intervalHours): bool;
}
