<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Db\Database;

/**
 * Anordnung der Server-Kacheln im Dashboard je Nutzer (docs/API.md „Dashboard: Anordnung der Server“).
 *
 * Gespeichert sind Positionen eigener Agent-Geräte (Tabelle dashboard_server_order). Beim Anzeigen kommen die
 * angeordneten Geräte in ihrer Reihenfolge zuerst, alle anderen (neu gekoppelte) dahinter in der
 * Standardreihenfolge. Speichern ersetzt nur die Plätze der übergebenen Geräte: Geräte mit gespeicherter
 * Position, die gerade nicht angezeigt werden (z. B. ausgeblendete PCs), behalten ihren Platz.
 */
final class ServerOrder
{
    /** Höchstzahl der Einträge in PUT /dashboard/server-order */
    public const MAX_ITEMS = 500;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Gespeicherte Reihenfolge (Geräte-IDs), auf die übergebenen aktiven Geräte beschränkt.
     *
     * @param list<string> $activeIds
     * @return list<string>
     */
    public function load(int $userId, array $activeIds): array
    {
        $active = array_flip($activeIds);
        $out = [];
        foreach ($this->db->all('SELECT device_id FROM dashboard_server_order WHERE user_id = ? ORDER BY position, device_id', [$userId]) as $r) {
            $id = (string) $r['device_id'];
            if (isset($active[$id])) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Neue Reihenfolge speichern. $deviceIds: gewünschte Reihenfolge (nur die angezeigten Geräte genügen);
     * fremde, unbekannte oder entfernte Geräte werden übergangen. Liefert die gespeicherte Reihenfolge.
     *
     * @param list<string> $deviceIds kleingeschriebene UUIDs ohne Doppelte
     * @param list<string> $activeIds aktive Agent-Geräte des Nutzers
     * @return list<string>
     */
    public function save(int $userId, array $deviceIds, array $activeIds): array
    {
        $active = array_flip($activeIds);
        $given = array_values(array_filter($deviceIds, fn (string $id): bool => isset($active[$id])));
        return $this->db->transaction(function (Database $db) use ($userId, $given, $activeIds): array {
            // gleichzeitiges Speichern desselben Nutzers nacheinander (sonst Konflikte beim Neuschreiben)
            $db->value('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $order = self::merge($this->load($userId, $activeIds), $given);
            $db->exec('DELETE FROM dashboard_server_order WHERE user_id = ?', [$userId]);
            if ($order !== []) {
                $db->exec(
                    'INSERT INTO dashboard_server_order (user_id, device_id, position)
                     SELECT ?, d.id, d.pos - 1 FROM unnest(?::uuid[]) WITH ORDINALITY AS d(id, pos)',
                    [$userId, '{' . implode(',', $order) . '}'],
                );
            }
            return $order;
        });
    }

    /** Gespeicherte Anordnung verwerfen (wieder alphabetisch). */
    public function reset(int $userId): void
    {
        $this->db->exec('DELETE FROM dashboard_server_order WHERE user_id = ?', [$userId]);
    }

    /** Ersatzgerät (Koppeln mit replacesDeviceId) übernimmt den Platz des alten Geräts. */
    public static function transfer(Database $db, string $oldDeviceId, string $newDeviceId): void
    {
        $db->exec(
            'UPDATE dashboard_server_order o SET device_id = ?, updated_at = now() WHERE o.device_id = ?
               AND NOT EXISTS (SELECT 1 FROM dashboard_server_order n WHERE n.user_id = o.user_id AND n.device_id = ?)',
            [$newDeviceId, $oldDeviceId, $newDeviceId],
        );
    }

    /**
     * Alte Reihenfolge mit der gewünschten zusammenführen: Die übergebenen Geräte übernehmen in ihrer neuen
     * Reihenfolge die Plätze, die sie bisher belegt haben; was übrig bleibt (bisher ohne Platz), kommt ans Ende.
     * Geräte der alten Reihenfolge, die nicht übergeben wurden, bleiben an ihrem Platz.
     *
     * @param list<string> $old
     * @param list<string> $given
     * @return list<string>
     */
    public static function merge(array $old, array $given): array
    {
        $in = array_flip($given);
        $out = $old;
        $next = 0;
        foreach ($old as $i => $id) {
            if (isset($in[$id])) {
                $out[$i] = $given[$next++];
            }
        }
        for (; $next < count($given); $next++) {
            $out[] = $given[$next];
        }
        return array_values($out);
    }

    /**
     * Server-Einträge (mit ['device']['id']) nach der Reihenfolge sortieren; Einträge ohne Platz folgen dahinter
     * in ihrer bisherigen Reihenfolge (stabil).
     *
     * @param list<array<string, mixed>> $servers
     * @param list<string> $order
     * @return list<array<string, mixed>>
     */
    public static function apply(array $servers, array $order): array
    {
        if ($order === []) {
            return $servers;
        }
        $pos = array_flip($order);
        $n = count($order);
        $keyed = [];
        foreach ($servers as $i => $s) {
            $keyed[] = [$pos[(string) $s['device']['id']] ?? $n + $i, $s];
        }
        usort($keyed, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        return array_map(fn (array $k): array => $k[1], $keyed);
    }
}
