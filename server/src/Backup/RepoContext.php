<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Crypto\Uuid;
use Polder\Jobs\RetryLater;

/**
 * Gemeinsamer Einstieg der backup.*-Jobs: Repository laden, Box-Erreichbarkeit prüfen, Passwort entschlüsseln.
 */
final class RepoContext
{
    public function __construct(private readonly BackupRepos $repos, private readonly BackupSecrets $secrets)
    {
    }

    /**
     * Aktives, initialisiertes Repository mit Pfad und Passwort; null, wenn es nichts zu tun gibt
     * (gelöscht, noch nicht initialisiert, kein Backup-Passwort).
     *
     * @param array<string, mixed> $payload
     * @return array{repo: array<string, mixed>, path: string, password: string}|null
     * @throws RetryLater Box gerade nicht erreichbar
     */
    public function load(array $payload): ?array
    {
        $id = $payload['repoId'] ?? null;
        if (!is_string($id) || !Uuid::isValid($id)) {
            return null;
        }
        $repo = $this->repos->find($id);
        if ($repo === null || $repo['state'] !== 'active' || $repo['initialized_at'] === null) {
            return null;
        }
        if (!$this->repos->isAvailable((int) $repo['box_id'])) {
            throw new RetryLater('Storage Box ' . $repo['box_id'] . ' nicht erreichbar', 600);
        }
        $password = $this->secrets->forRepo((int) $repo['user_id'], $repo);
        if ($password === null) {
            return null;
        }
        return ['repo' => $repo, 'path' => $this->repos->path($repo), 'password' => $password];
    }
}
