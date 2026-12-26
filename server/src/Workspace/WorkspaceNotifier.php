<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\Crypto\Uuid;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Notify\UserNotifier;
use Psr\Log\LoggerInterface;

/**
 * Push an den Eigentümer bei Link-Uploads: „N Dateien über ‚<Workspace>‘ hochgeladen“, gesammelt – höchstens alle
 * INTERVAL_SECONDS je Workspace. Jeder Upload zählt workspaces.notify_pending hoch (in seiner Transaktion);
 * danach meldet uploaded() sofort, wenn die letzte Meldung lange genug her ist, sonst plant es den Job
 * „workspace.notify“ (Queue maintenance) für das Ende des Fensters ein. Der Job meldet alles bis dahin Gesammelte.
 */
final class WorkspaceNotifier implements JobHandler
{
    public const INTERVAL_SECONDS = 600;
    public const PUSH_TYPE = 'workspace';

    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $jobs,
        private readonly UserNotifier $push,
        private readonly LoggerInterface $log,
    ) {
    }

    /** Nach dem Commit eines Link-Uploads aufrufen. Fehler stören den Upload nie. */
    public function uploaded(string $workspaceId): void
    {
        try {
            if ($this->flush($workspaceId)) {
                return;
            }
            $wait = $this->db->value(
                'SELECT greatest(1, ceil(extract(epoch FROM notified_at + make_interval(secs => ?) - now())))::int
                 FROM workspaces WHERE id = ? AND notify_pending > 0',
                [self::INTERVAL_SECONDS, $workspaceId],
            );
            if ($wait !== null) {
                $this->jobs->enqueue('maintenance', 'workspace.notify', ['workspace_id' => $workspaceId], 'workspace.notify:' . $workspaceId, (int) $wait, 120);
            }
        } catch (\Throwable $e) {
            $this->log->warning('Workspace-Push nicht eingeplant', ['workspace' => $workspaceId, 'error' => $e->getMessage()]);
        }
    }

    public function handle(array $payload): void
    {
        $id = (string) ($payload['workspace_id'] ?? '');
        if (!Uuid::isValid($id) || $this->flush($id)) {
            return;
        }
        $wait = $this->db->value(
            'SELECT ceil(extract(epoch FROM notified_at + make_interval(secs => ?) - now()))::int
             FROM workspaces WHERE id = ? AND notify_pending > 0',
            [self::INTERVAL_SECONDS, $id],
        );
        if ($wait !== null && (int) $wait > 0) {
            throw new RetryLater('Fenster der Sammelmeldung läuft noch', (int) $wait);
        }
    }

    /**
     * Gesammelte Uploads melden, falls das Fenster abgelaufen ist (atomar: nur ein Aufrufer meldet).
     *
     * @return bool true, wenn gemeldet wurde
     */
    private function flush(string $workspaceId): bool
    {
        $row = $this->db->one(
            'UPDATE workspaces w SET notify_pending = 0, notified_at = now()
             FROM (SELECT id, notify_pending FROM workspaces WHERE id = ? FOR UPDATE) old
             WHERE w.id = old.id AND old.notify_pending > 0
               AND (w.notified_at IS NULL OR w.notified_at <= now() - make_interval(secs => ?))
             RETURNING old.notify_pending AS n, w.name, w.owner_id',
            [$workspaceId, self::INTERVAL_SECONDS],
        );
        if ($row === null) {
            return false;
        }
        $n = (int) $row['n'];
        $this->push->notifyUser(
            (int) $row['owner_id'],
            self::PUSH_TYPE,
            Translator::m('notify.workspace.title'),
            Translator::m('notify.workspace_uploaded.body', ['count' => $n, 'name' => (string) $row['name']]),
            ['workspaceId' => $workspaceId],
        );
        return true;
    }
}
