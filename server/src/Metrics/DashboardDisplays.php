<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Http\Time;

/**
 * Display-Links des Dashboards (docs/API.md „Dashboard-Anzeige ohne Anmeldung (Web-Displays)“).
 *
 * Token: „ldd_“ + base64url(32 Byte Zufall) = 256 Bit; in der DB steht nur SHA-256(Token). Der Klartext
 * wird genau einmal beim Anlegen zurückgegeben (API bzw. CLI) und nie protokolliert. Ein Display zeigt die
 * Sicht seines Nutzers zum Zeitpunkt des Abrufs (Admin-Recht, aktive Geräte); gesperrte Nutzer → ungültig.
 */
final class DashboardDisplays
{
    public const PREFIX = 'ldd_';
    public const MAX_ACTIVE = 50;
    public const MAX_ITEMS = 200;
    public const MAX_PER_PAGE = 50;
    public const MIN_ROTATE = 5;
    public const MAX_ROTATE = 3600;
    public const DEFAULT_ROTATE = 30;
    /** Eintrag der Auswahl: Gerät (UUID) oder Storage Box (Kennung wie im Dashboard, z. B. u123456 oder pool-1) */
    public const ITEM_PATTERN = '/^(?:device:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|box:[A-Za-z0-9._-]{1,100})$/';
    private const TOKEN_PATTERN = '/^ldd_[A-Za-z0-9_-]{43}$/';

    public function __construct(private readonly Database $db, private readonly Config $config, private readonly \Polder\Access\Policy $policy)
    {
    }

    public static function isWellFormed(string $token): bool
    {
        return (bool) preg_match(self::TOKEN_PATTERN, $token);
    }

    /** Link zum Display (Token nur im Fragment, geht so nie an den Server). */
    public function url(string $token): string
    {
        $base = $this->config->publicUrl();
        return $base . '/#/display/' . $token;
    }

    /**
     * Neues Display. null, wenn der Nutzer schon MAX_ACTIVE aktive Displays hat.
     *
     * @param list<string>|null $items Auswahl (ITEM_PATTERN), null = alle
     * @return array{id: string, token: string, url: string}|null
     */
    public function create(int $userId, string $label, bool $includeDesktops, ?array $items = null, ?int $perPage = null, int $rotateSeconds = self::DEFAULT_ROTATE): ?array
    {
        $token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = $this->db->transaction(function (Database $db) use ($userId, $label, $includeDesktops, $token, $items, $perPage, $rotateSeconds): ?string {
            // Sperre je Nutzer, damit parallele Anfragen die Obergrenze nicht überschreiten
            $db->value('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ((int) $db->value('SELECT count(*) FROM dashboard_displays WHERE user_id = ? AND revoked_at IS NULL', [$userId]) >= self::MAX_ACTIVE) {
                return null;
            }
            $id = $db->value(
                'INSERT INTO dashboard_displays (user_id, token_hash, ref_key, label, include_desktops, items, per_page, rotate_seconds)
                 VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?) RETURNING id',
                [$userId, Database::bytes(hash('sha256', $token, true)), Database::bytes(random_bytes(32)), $label, $includeDesktops,
                    $items === null ? null : json_encode(array_values($items)), $perPage, $rotateSeconds],
            );
            return $id === null ? null : (string) $id;
        });
        if ($id === null) {
            return null;
        }
        return ['id' => $id, 'token' => $token, 'url' => $this->url($token)];
    }

    /**
     * Einstellungen eines aktiven Displays ändern (nur die übergebenen Felder: label, includeDesktops, items,
     * perPage, rotateSeconds). Der Link (Token) bleibt gleich. 'missing' = gibt es für diesen Nutzer nicht,
     * 'revoked' = schon widerrufen.
     *
     * @param array<string, mixed> $changes
     */
    public function update(int $userId, string $id, array $changes): string
    {
        $row = $this->db->one('SELECT revoked_at FROM dashboard_displays WHERE id = ?::uuid AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            return 'missing';
        }
        if ($row['revoked_at'] !== null) {
            return 'revoked';
        }
        $cols = ['label' => 'label', 'includeDesktops' => 'include_desktops', 'items' => 'items', 'perPage' => 'per_page', 'rotateSeconds' => 'rotate_seconds'];
        $set = ['updated_at = now()'];
        $args = [];
        foreach ($cols as $key => $col) {
            if (!array_key_exists($key, $changes)) {
                continue;
            }
            $v = $changes[$key];
            if ($key === 'items') {
                $set[] = 'items = ?::jsonb';
                $args[] = $v === null ? null : json_encode(array_values($v));
            } else {
                $set[] = "$col = ?";
                $args[] = $v;
            }
        }
        $this->db->exec('UPDATE dashboard_displays SET ' . implode(', ', $set) . ' WHERE id = ?::uuid AND user_id = ?', [...$args, $id, $userId]);
        return 'ok';
    }

    /**
     * Displays eines Nutzers (auch widerrufene), neueste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $userId): array
    {
        return array_map(fn (array $r): array => [
            'id' => (string) $r['id'],
            'label' => (string) $r['label'],
            'includeDesktops' => (bool) $r['include_desktops'],
            'items' => self::items($r['items']),
            'perPage' => $r['per_page'] === null ? null : (int) $r['per_page'],
            'rotateSeconds' => (int) $r['rotate_seconds'],
            'createdAt' => Time::iso($r['created_at']),
            'updatedAt' => Time::iso($r['updated_at']),
            'lastUsedAt' => Time::iso($r['last_used_at']),
            'revokedAt' => Time::iso($r['revoked_at']),
        ], $this->db->all(
            'SELECT id, label, include_desktops, items, per_page, rotate_seconds, created_at, updated_at, last_used_at, revoked_at
               FROM dashboard_displays WHERE user_id = ? ORDER BY revoked_at IS NOT NULL, created_at DESC, id',
            [$userId],
        ));
    }

    /** @return list<string>|null */
    private static function items(mixed $json): ?array
    {
        $v = is_string($json) ? json_decode($json, true) : null;
        return is_array($v) ? array_values(array_filter($v, fn (mixed $i): bool => is_string($i) && preg_match(self::ITEM_PATTERN, $i) === 1)) : null;
    }

    /**
     * Widerrufen. false, wenn es das Display (für diesen Nutzer) nicht gibt; ein schon widerrufenes bleibt es (true).
     * $userId null = beliebiger Nutzer (CLI).
     */
    public function revoke(?int $userId, string $id): bool
    {
        $row = $this->db->one(
            'UPDATE dashboard_displays SET revoked_at = coalesce(revoked_at, now())
              WHERE id = ?::uuid AND (?::bigint IS NULL OR user_id = ?::bigint) RETURNING user_id',
            [$id, $userId, $userId],
        );
        return $row !== null;
    }

    /**
     * Gültiges Display zum Token (nicht widerrufen, Nutzer aktiv) oder null. Das Token wird nur gehasht
     * gesucht (Index auf dem Hash, also kein zeichenweiser Vergleich des Geheimnisses) und der Treffer
     * zusätzlich mit hash_equals bestätigt.
     */
    public function lookup(string $token): ?DisplayContext
    {
        if (!self::isWellFormed($token)) {
            return null;
        }
        $hash = hash('sha256', $token, true);
        $row = $this->db->one(
            "SELECT d.id, d.user_id, d.include_desktops, d.label, d.ref_key, d.token_hash, u.id AS id_user, u.is_admin, u.locale, " . \Polder\Access\Policy::USER_COLUMNS . ", d.items, d.per_page, d.rotate_seconds,
                    (d.last_used_at IS NULL OR d.last_used_at < now() - interval '1 minute') AS needs_touch
               FROM dashboard_displays d JOIN users u ON u.id = d.user_id " . \Polder\Access\Policy::ROLE_JOIN . "
              WHERE d.token_hash = ? AND d.revoked_at IS NULL AND u.status = 'active'",
            [Database::bytes($hash)],
        );
        if ($row === null || !hash_equals(self::binary($row['token_hash']), $hash)) {
            return null;
        }
        $access = $this->policy->forRow(['id' => $row['user_id']] + $row);
        return new DisplayContext(
            (string) $row['id'],
            (int) $row['user_id'],
            $access->can(\Polder\Access\Permissions::ADMIN_STORAGE),
            (bool) $row['include_desktops'],
            (string) $row['label'],
            self::binary($row['ref_key']),
            $row['needs_touch'] === true,
            self::items($row['items']),
            $row['per_page'] === null ? null : (int) $row['per_page'],
            (int) $row['rotate_seconds'],
            $access,
            is_string($row['locale'] ?? null) ? $row['locale'] : null,
        );
    }

    /** lastUsedAt höchstens einmal pro Minute schreiben. */
    public function touch(string $id): void
    {
        $this->db->exec(
            "UPDATE dashboard_displays SET last_used_at = now()
              WHERE id = ? AND (last_used_at IS NULL OR last_used_at < now() - interval '1 minute')",
            [$id],
        );
    }

    /** bytea aus PDO (Stream oder String) als Binärstring. */
    private static function binary(mixed $v): string
    {
        if (is_resource($v)) {
            $v = stream_get_contents($v);
        }
        return is_string($v) ? $v : '';
    }
}
