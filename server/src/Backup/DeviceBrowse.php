<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Http\ApiException;

/**
 * Ordnerauswahl (docs/API.md „Ordnerauswahl“): Das Web legt eine Anfrage für ein online Agent-Gerät an, der Agent
 * holt sie mit dem Heartbeat ab und liefert die Unterordner. Nur Ordner, keine Dateien und keine Inhalte.
 *
 * Anfragen verfallen nach TTL_SECONDS (Zustand „expired“), Zeilen werden KEEP_SECONDS nach der Antwort (bzw. nach
 * dem Anlegen) nicht mehr ausgeliefert und vom Wartungsjob gelöscht. Jede Abfrage ist an das Gerät gebunden;
 * Zugriffsprüfung (eigenes, aktives Gerät) machen die Aufrufer.
 */
final class DeviceBrowse
{
    public const TTL_SECONDS = 120;
    public const KEEP_SECONDS = 600;
    public const MAX_OPEN = 10;
    public const MAX_ENTRIES = 5000;
    public const MAX_NAME_LENGTH = 255;
    public const MAX_ERROR_LENGTH = 1000;
    /** Heartbeat-Takt im Ruhezustand bzw. solange eine Ordnerauswahl offen ist (Sekunden) */
    public const HEARTBEAT_IDLE = 20;
    public const HEARTBEAT_ACTIVE = 1;
    public const TYPES = ['dir', 'drive', 'mount'];
    public const REASONS = ['system', 'cache', 'temp', 'database', 'mount', 'other'];
    private const ENTRY_KEYS = ['name', 'path', 'type', 'hasChildren', 'defaultExcluded', 'excludeReason'];
    /** Zeile noch sichtbar: höchstens KEEP_SECONDS nach der Antwort bzw. nach dem Anlegen */
    private const VISIBLE = 'coalesce(b.answered_at, b.created_at) > now() - make_interval(secs => ' . self::KEEP_SECONDS . ')';
    private const OPEN = "b.state = 'pending' AND b.expires_at > now()";

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Neue Anfrage. Höchstens MAX_OPEN offene Anfragen je Gerät (sonst 429 rate_limited).
     *
     * @return string ID der Anfrage
     */
    public function create(int $userId, string $deviceId, string $path): string
    {
        return $this->db->transaction(function (Database $db) use ($userId, $deviceId, $path): string {
            // Sperre auf das Gerät: parallele Anfragen zählen nacheinander
            $db->one('SELECT id FROM devices WHERE id = ? AND user_id = ? FOR UPDATE', [$deviceId, $userId]);
            $open = (int) $db->value('SELECT count(*) FROM device_browse_requests b WHERE b.device_id = ? AND ' . self::OPEN, [$deviceId]);
            if ($open >= self::MAX_OPEN) {
                throw new ApiException(429, 'rate_limited', 'err.too_many_open_folder_picker_requests', [], ['Retry-After' => '5']);
            }
            return (string) $db->value(
                'INSERT INTO device_browse_requests (device_id, created_by, path, expires_at)
                 VALUES (?, ?, ?, now() + make_interval(secs => ' . self::TTL_SECONDS . ')) RETURNING id',
                [$deviceId, $userId, $path],
            );
        });
    }

    /**
     * Anfrage eines Geräts des Nutzers (null = gibt es nicht, gehört jemand anderem oder ist schon gelöscht).
     *
     * @return array<string, mixed>|null
     */
    public function find(int $userId, string $deviceId, string $requestId): ?array
    {
        return $this->db->one(
            'SELECT b.*, (b.expires_at <= now()) AS expired FROM device_browse_requests b JOIN devices d ON d.id = b.device_id
             WHERE d.user_id = ? AND b.device_id = ? AND b.id = ? AND ' . self::VISIBLE,
            [$userId, $deviceId, $requestId],
        );
    }

    /**
     * Offene Anfragen für den Heartbeat (bleiben bis zur Antwort in der Liste) und als zugestellt markieren.
     *
     * @return list<array{id: string, path: string}>
     */
    public function takeForAgent(string $deviceId): array
    {
        $rows = $this->db->all(
            'UPDATE device_browse_requests b SET delivered_at = coalesce(b.delivered_at, now())
             WHERE b.device_id = ? AND ' . self::OPEN . ' RETURNING b.id, b.path, b.created_at',
            [$deviceId],
        );
        usort($rows, fn (array $a, array $b): int => strcmp((string) $a['created_at'], (string) $b['created_at']));
        return array_map(fn (array $r): array => ['id' => (string) $r['id'], 'path' => (string) $r['path']], $rows);
    }

    /**
     * Läuft gerade eine Ordnerauswahl (Anfrage jünger als TTL_SECONDS, auch schon beantwortet)? Dann soll der
     * Agent im Sekundentakt nachfragen – der nächste Klick im Web folgt meist gleich.
     */
    public function active(string $deviceId): bool
    {
        return $this->db->value(
            'SELECT 1 FROM device_browse_requests WHERE device_id = ? AND created_at > now() - make_interval(secs => ' . self::TTL_SECONDS . ') LIMIT 1',
            [$deviceId],
        ) !== null;
    }

    /**
     * Antwort des Agents speichern. false = keine offene Anfrage dieses Geräts (unbekannt, fremd, verfallen).
     * Eine bereits beantwortete Anfrage gilt als erledigt (Wiederholung nach Verbindungsabbruch) → true.
     *
     * @param list<array<string, mixed>> $entries
     */
    public function answer(string $deviceId, string $requestId, array $entries, bool $truncated, ?string $error): bool
    {
        return $this->db->transaction(function (Database $db) use ($deviceId, $requestId, $entries, $truncated, $error): bool {
            $row = $db->one(
                'SELECT state, (expires_at <= now()) AS expired FROM device_browse_requests WHERE id = ? AND device_id = ? FOR UPDATE',
                [$requestId, $deviceId],
            );
            if ($row === null) {
                return false;
            }
            if ($row['state'] !== 'pending') {
                return true;
            }
            if ($row['expired'] === true) {
                return false;
            }
            $db->exec(
                'UPDATE device_browse_requests SET state = ?, entries = ?::jsonb, truncated = ?, error = ?, answered_at = now(),
                        delivered_at = coalesce(delivered_at, now())
                 WHERE id = ?',
                [$error === null ? 'done' : 'error', $entries, $truncated, $error, $requestId],
            );
            return true;
        });
    }

    /** Wartung: alte Anfragen und Ergebnisse löschen. */
    public function cleanup(): int
    {
        return $this->db->exec('DELETE FROM device_browse_requests b WHERE NOT (' . self::VISIBLE . ')');
    }

    /**
     * Antwort für GET /devices/{id}/browse/{requestId}.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $state = (string) $row['state'];
        if ($state === 'pending' && $row['expired'] === true) {
            $state = 'expired';
        }
        $entries = [];
        if ($state === 'done' || $state === 'error') {
            $stored = is_string($row['entries']) ? json_decode($row['entries'], true) : $row['entries'];
            // jsonb sortiert Schlüssel um: wieder in die dokumentierte Reihenfolge bringen
            foreach (is_array($stored) ? $stored : [] as $e) {
                $entries[] = array_combine(self::ENTRY_KEYS, array_map(fn (string $k): mixed => $e[$k] ?? null, self::ENTRY_KEYS));
            }
        }
        return [
            'state' => $state,
            'path' => (string) $row['path'],
            'entries' => $entries,
            'truncated' => $row['truncated'] === true,
            'error' => $state === 'expired' ? 'Gerät hat nicht rechtzeitig geantwortet' : $row['error'],
        ];
    }

    /** Pfad einer Anfrage: '' (Wurzeln) oder absolut wie in den Einstellungen. */
    public static function isValidPath(string $path): bool
    {
        return $path === '' || DeviceSettings::isAbsolutePath($path);
    }

    /**
     * Einträge der Agent-Antwort streng prüfen. Mehr als MAX_ENTRIES werden gekürzt (truncated).
     *
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: array<string, string>} [Einträge, gekürzt, Fehler]
     */
    public static function validateEntries(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return [[], false, ['entries' => 'err.list_expected']];
        }
        $truncated = count($raw) > self::MAX_ENTRIES;
        $raw = array_slice($raw, 0, self::MAX_ENTRIES);
        $out = [];
        $errors = [];
        foreach ($raw as $i => $e) {
            $k = "entries.$i";
            if (!is_array($e) || ($e !== [] && array_is_list($e))) {
                $errors[$k] = 'err.object_expected';
                continue;
            }
            foreach (array_keys($e) as $extra) {
                if (!in_array($extra, self::ENTRY_KEYS, true)) {
                    $errors["$k.$extra"] = 'err.unknown_field';
                }
            }
            $name = $e['name'] ?? null;
            $path = $e['path'] ?? null;
            $type = $e['type'] ?? null;
            $reason = $e['excludeReason'] ?? null;
            if (!is_string($name) || $name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > self::MAX_NAME_LENGTH
                || preg_match('/\p{Cc}/u', $name)) {
                $errors["$k.name"] = Translator::m('err.name_length_expected', ['max' => self::MAX_NAME_LENGTH]);
            }
            if (!is_string($path) || !DeviceSettings::isAbsolutePath($path)) {
                $errors["$k.path"] = 'err.absolute_path_expected';
            }
            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                $errors["$k.type"] = Translator::m('err.allowed', ['values' => implode(', ', self::TYPES)]);
            }
            foreach (['hasChildren', 'defaultExcluded'] as $b) {
                if (!is_bool($e[$b] ?? null)) {
                    $errors["$k.$b"] = 'err.true_false_expected';
                }
            }
            if ($reason !== null && (!is_string($reason) || !in_array($reason, self::REASONS, true))) {
                $errors["$k.excludeReason"] = Translator::m('err.null_or_values_expected', ['values' => implode(', ', self::REASONS)]);
            }
            $out[] = [
                'name' => $name, 'path' => $path, 'type' => $type, 'hasChildren' => $e['hasChildren'] ?? false,
                'defaultExcluded' => $e['defaultExcluded'] ?? false,
                // ohne Ausschluss kein Grund; ausgeschlossen ohne Grund = „other“
                'excludeReason' => ($e['defaultExcluded'] ?? false) === true ? ($reason ?? 'other') : null,
            ];
        }
        return [$errors === [] ? $out : [], $truncated, $errors];
    }
}
