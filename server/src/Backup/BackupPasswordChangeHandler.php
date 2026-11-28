<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Job „backup.password_change“ {userId}: neues Backup-Passwort in alle vorhandenen Repositories des Nutzers.
 *
 * Je Repository:
 *   1. öffnet das neue Passwort es noch nicht → restic key add (mit dem alten Passwort; das neue kommt über
 *      eine Pipe, nie als Argument), danach Prüfung mit restic cat config und dem neuen Passwort,
 *   2. password_version = neue Version (ab jetzt bekommt der Agent dieses Geräts das neue Passwort,
 *      secretVersion in Heartbeat und /agent/config),
 *   3. alten Schlüssel entfernen (restic key remove <id>) – erst, wenn das Repository keine aktive Sperre
 *      mehr hat: ein laufendes Backup mit dem alten Passwort darf nicht scheitern (sonst später erneut).
 * Erst wenn alle Repositories umgestellt sind, wird das neue Passwort in user_backup_secrets aktiv; bis
 * dahin liegen beide verschlüsselt vor. Jeder Schritt ist wiederholbar (Absturz, Box-Ausfall).
 * Repositories, die während des Wechsels entstehen, legt der Agent gleich mit dem neuen Passwort an.
 * Der Ordnerbaum-Zwischenspeicher des Nutzers wird beim Start (BackupController) und am Ende verworfen.
 */
final class BackupPasswordChangeHandler implements JobHandler
{
    /** restic erneuert Sperren alle 5 min; ältere als 30 min gelten als verwaist */
    public const STALE_LOCK_SECONDS = 1800;
    private const TIMEOUT = 900;

    public function __construct(
        private readonly Database $db,
        private readonly BackupSecrets $secrets,
        private readonly BackupRepos $repos,
        private readonly ResticRunner $restic,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
        private readonly SnapshotTreeCache $trees,
    ) {
    }

    public function handle(array $payload): void
    {
        $userId = (int) ($payload['userId'] ?? 0);
        $status = $this->secrets->status($userId);
        if ($userId <= 0 || !$status['pending']) {
            return;
        }
        $old = $this->secrets->password($userId);
        $new = $this->secrets->pending($userId);
        if ($old === null || $new === null) {
            return;
        }
        $next = $status['version'] + 1;
        $done = [];
        // Neu initialisierte Repositories während des Laufs mit erfassen
        do {
            $todo = array_values(array_filter($this->repos->activeForUser($userId), fn (array $r): bool => !isset($done[$r['id']])));
            foreach ($todo as $repo) {
                $this->migrate($repo, $old, $new, $next);
                $done[$repo['id']] = true;
            }
        } while ($todo !== []);
        $this->secrets->completeChange($userId);
        // Ordnerbaum-Zwischenspeicher: Einträge aus der Zeit des Wechsels gehören noch zum alten Passwort
        $this->trees->dropUser($userId);
        $this->log->info('Backup-Passwort gewechselt', ['user' => $userId, 'repos' => count($done)]);
    }

    /** @param array<string, mixed> $repo */
    private function migrate(array $repo, string $old, string $new, int $next): void
    {
        if (!$this->repos->isAvailable((int) $repo['box_id'])) {
            throw new RetryLater('Storage Box ' . $repo['box_id'] . ' nicht erreichbar', 600);
        }
        $path = $this->repos->path($repo);
        if (!$this->opens($repo, $path, $new)) {
            if (!$this->opens($repo, $path, $old)) {
                $this->problem($repo, null, 'Repository lässt sich weder mit dem alten noch mit dem neuen Backup-Passwort öffnen');
                throw new \RuntimeException('Repository ' . $repo['id'] . ' lässt sich nicht öffnen');
            }
            $this->guard($repo, fn () => $this->restic->run($path, $old, ['key', 'add', '--new-password-file', ResticRunner::NEW_PASSWORD_FILE], self::TIMEOUT, $new), 'Neuer Schlüssel ließ sich nicht hinzufügen');
            if (!$this->opens($repo, $path, $new)) {
                $this->problem($repo, null, 'Neuer Schlüssel ist nach key add nicht nutzbar');
                throw new \RuntimeException('Neuer Schlüssel in Repository ' . $repo['id'] . ' nicht nutzbar');
            }
        }
        $this->db->exec('UPDATE backup_repos SET password_version = ?, updated_at = now() WHERE id = ?', [$next, $repo['id']]);

        // Alten Schlüssel entfernen (nur wenn das alte Passwort noch öffnet)
        $oldKey = $this->currentKeyId($repo, $path, $old);
        if ($oldKey === null) {
            return;
        }
        if ($this->hasActiveLock($repo, $path, $new)) {
            throw new RetryLater('Repository ' . $repo['id'] . ' ist gesperrt (Backup läuft) – alter Schlüssel wird später entfernt', 600);
        }
        $this->guard($repo, fn () => $this->restic->run($path, $new, ['key', 'remove', $oldKey], self::TIMEOUT), 'Alter Schlüssel ließ sich nicht entfernen');
    }

    /**
     * @param array<string, mixed> $repo
     * @phpstan-impure
     */
    private function opens(array $repo, string $path, string $password): bool
    {
        try {
            $this->restic->run($path, $password, ['cat', 'config', '--no-lock'], self::TIMEOUT);
            return true;
        } catch (ResticException $e) {
            if ($e->isWrongPassword()) {
                return false;
            }
            $this->problem($repo, $e, 'Repository nicht lesbar');
            throw $e;
        }
    }

    /**
     * ID des Schlüssels, der zu $password gehört; null, wenn das Passwort nicht (mehr) öffnet.
     *
     * @param array<string, mixed> $repo
     */
    private function currentKeyId(array $repo, string $path, string $password): ?string
    {
        try {
            $keys = $this->restic->json($path, $password, ['key', 'list', '--no-lock'], self::TIMEOUT);
        } catch (ResticException $e) {
            if ($e->isWrongPassword()) {
                return null;
            }
            $this->problem($repo, $e, 'Schlüssel nicht lesbar');
            throw $e;
        }
        foreach (is_array($keys) ? $keys : [] as $k) {
            if (is_array($k) && ($k['current'] ?? false) === true && is_string($k['id'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $k['id'])) {
                return $k['id'];
            }
        }
        return null;
    }

    /**
     * Aktive (nicht verwaiste) Sperre im Repository, z. B. ein laufendes Backup?
     *
     * @param array<string, mixed> $repo
     */
    private function hasActiveLock(array $repo, string $path, string $password): bool
    {
        $out = $this->guard($repo, fn () => $this->restic->run($path, $password, ['list', 'locks', '--no-lock'], self::TIMEOUT), 'Sperren nicht lesbar');
        foreach (explode("\n", $out['stdout']) as $id) {
            $id = trim($id);
            if (!preg_match('/^[0-9a-f]{64}$/', $id)) {
                continue;
            }
            try {
                $lock = $this->restic->json($path, $password, ['cat', 'lock', $id, '--no-lock'], self::TIMEOUT);
            } catch (ResticException) {
                continue; // inzwischen entfernt
            }
            $time = is_array($lock) && is_string($lock['time'] ?? null) ? strtotime($lock['time']) : false;
            if ($time === false || time() - $time < self::STALE_LOCK_SECONDS) {
                return true;
            }
        }
        return false;
    }

    /**
     * restic-Aufruf mit Sperr- und Fehlerbehandlung.
     *
     * @param array<string, mixed> $repo
     * @param callable(): array{exit: int, stdout: string, stderr: string} $fn
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function guard(array $repo, callable $fn, string $what): array
    {
        try {
            return $fn();
        } catch (ResticException $e) {
            if ($e->isLocked()) {
                throw new RetryLater('Repository ' . $repo['id'] . ' gesperrt', 600);
            }
            $this->problem($repo, $e, $what);
            throw $e;
        }
    }

    /** @param array<string, mixed> $repo */
    private function problem(array $repo, ?ResticException $e, string $what): void
    {
        $msg = $what . ($e !== null ? ': ' . $e->getMessage() : '');
        $this->db->exec('UPDATE backup_repos SET last_error = ?, updated_at = now() WHERE id = ?', [mb_substr($msg, 0, 1000), $repo['id']]);
        $this->log->error('Backup-Passwortwechsel gestört', ['repo' => $repo['id'], 'error' => $msg]);
        $this->notifier->send(
            Notifier::CRITICAL,
            'Backup-Passwortwechsel gestört',
            "$what (Repository {$repo['id']}). Der Wechsel wird wiederholt; Details: journalctl -u polder-worker@backup",
            'backup-password:' . $repo['id'],
            86400,
        );
    }
}
