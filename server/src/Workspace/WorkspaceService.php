<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\I18n\Translator;
use Polder\Config\Config;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Files\FileAccess;
use Polder\Files\FileNames;
use Polder\Files\FileService;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Time;
use Polder\Upload\UploadService;
use Psr\Log\LoggerInterface;

/**
 * Verwaltung der Workspaces und ihrer Links durch den Eigentümer (docs/API.md „Workspaces“, Verwaltung).
 * Jede Abfrage ist fest an den Eigentümer gebunden; fremde IDs → 404.
 *
 * Widerruf (Link löschen, Workspace löschen) wirkt sofort: Sitzungen weg, offene Uploads verworfen; die
 * öffentlichen Zugriffe prüfen den Link bei jeder Anfrage (WorkspaceAccess) und beim Abschluss eines Uploads in
 * derselben Transaktion (FOR SHARE).
 */
final class WorkspaceService
{
    public const MAX_WORKSPACES = 100;
    public const MAX_ACTIVE_LINKS = 50;
    public const DEFAULT_MAX_FILE_BYTES = 5_368_709_120;
    public const MIN_FILE_BYTES = 1_048_576;
    public const MAX_FILE_BYTES = 53_687_091_200;
    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX = 200;
    public const ROOT_FOLDER = 'Workspaces';
    private const ACTIVE = '(l.revoked_at IS NULL AND (l.expires_at IS NULL OR l.expires_at > now()))';

    public function __construct(
        private readonly Database $db,
        private readonly FileAccess $access,
        private readonly FileService $files,
        private readonly UploadService $uploads,
        private readonly WorkspaceTokens $tokens,
        private readonly Config $config,
        private readonly LoggerInterface $log,
        private readonly WorkspaceConsent $consent,
    ) {
    }

    // --- Workspaces --------------------------------------------------------------------------------

    /** @return list<array<string, mixed>> neueste zuerst */
    public function list(int $ownerId): array
    {
        return array_map(self::presentWorkspace(...), $this->db->all(self::workspaceSql() . ' WHERE w.owner_id = ? ORDER BY w.created_at DESC, w.id DESC', [$ownerId]));
    }

    /** @return array<string, mixed> Workspace + links (aktive zuerst, widerrufene danach) */
    public function get(int $ownerId, string $id): array
    {
        $ws = self::presentWorkspace($this->row($ownerId, $id));
        $ws['links'] = array_map($this->presentLink(...), $this->db->all(
            'SELECT l.* FROM workspace_links l WHERE l.workspace_id = ? ORDER BY l.revoked_at IS NOT NULL, l.created_at DESC, l.id',
            [$id],
        ));
        return $ws;
    }

    /** @return array<string, mixed> Workspace */
    public function create(int $ownerId, Input $in): array
    {
        $name = self::text($in, 'name');
        $folderId = $this->folderIdInput($in, false);
        $in->validate();
        if ((int) $this->db->value('SELECT count(*) FROM workspaces WHERE owner_id = ?', [$ownerId]) >= self::MAX_WORKSPACES) {
            throw ApiException::conflict(Translator::m('err.max_workspaces_per_account', ['max' => self::MAX_WORKSPACES]));
        }
        if ($folderId === null) {
            // /Workspaces/<Name>: vorhandener Ordner „Workspaces“ wird wiederverwendet, Namenskonflikt → „Name (2)“
            $parent = $this->files->createFolder($ownerId, null, self::ROOT_FOLDER, 'reuse')['id'];
            $folderId = $this->files->createFolder($ownerId, $parent, self::folderName((string) $name), 'rename')['id'];
        } else {
            $this->ownFolder($ownerId, $folderId);
        }
        $id = $this->db->transaction(function (Database $db) use ($ownerId, $name, $folderId): string {
            // Sperre je Nutzer, damit parallele Anfragen die Obergrenze nicht überschreiten
            $db->value('SELECT id FROM users WHERE id = ? FOR UPDATE', [$ownerId]);
            if ((int) $db->value('SELECT count(*) FROM workspaces WHERE owner_id = ?', [$ownerId]) >= self::MAX_WORKSPACES) {
                throw ApiException::conflict(Translator::m('err.max_workspaces_per_account', ['max' => self::MAX_WORKSPACES]));
            }
            return (string) $db->value('INSERT INTO workspaces (owner_id, name, folder_id) VALUES (?, ?, ?) RETURNING id', [$ownerId, $name, $folderId]);
        });
        $this->log->info('Workspace angelegt', ['user' => $ownerId, 'workspace' => $id]);
        return self::presentWorkspace($this->row($ownerId, $id));
    }

    /** @return array<string, mixed> Workspace (Umbenennen ändert den Ordnernamen nicht) */
    public function update(int $ownerId, string $id, Input $in): array
    {
        $this->row($ownerId, $id);
        $name = $in->has('name') ? self::text($in, 'name') : null;
        $folderId = $in->has('folderId') ? $this->folderIdInput($in, true) : null;
        $in->validate();
        if ($folderId !== null) {
            $this->ownFolder($ownerId, $folderId);
        }
        $this->db->exec(
            'UPDATE workspaces SET name = coalesce(?, name), folder_id = coalesce(?::uuid, folder_id), updated_at = now() WHERE id = ? AND owner_id = ?',
            [$name, $folderId, $id, $ownerId],
        );
        return self::presentWorkspace($this->row($ownerId, $id));
    }

    /** Workspace löschen: alle Links sofort ungültig, offene Uploads verworfen; Ordner und Inhalt bleiben. */
    public function delete(int $ownerId, string $id): void
    {
        $this->db->transaction(function (Database $db) use ($ownerId, $id): void {
            $ws = $db->one('SELECT id FROM workspaces WHERE id = ? AND owner_id = ? FOR UPDATE', [$id, $ownerId]) ?? throw ApiException::notFound();
            $links = array_map('strval', array_column($db->all('SELECT id FROM workspace_links WHERE workspace_id = ? FOR UPDATE', [$ws['id']]), 'id'));
            $this->uploads->discardForLinks($links);
            $db->exec('DELETE FROM workspaces WHERE id = ?', [$id]);
        });
        $this->log->info('Workspace gelöscht', ['user' => $ownerId, 'workspace' => $id]);
    }

    // --- Links -------------------------------------------------------------------------------------

    /** @return array<string, mixed> WorkspaceLink */
    public function createLink(int $ownerId, string $workspaceId, Input $in): array
    {
        $ws = $this->row($ownerId, $workspaceId);
        $label = self::text($in, 'label');
        $canUpload = $in->bool('canUpload', true);
        $canView = $in->bool('canView', true);
        $password = $this->passwordInput($in);
        $expiresAt = $this->expiresInput($in);
        $maxFile = $in->int('maxFileBytes', false, self::MIN_FILE_BYTES, self::MAX_FILE_BYTES) ?? self::DEFAULT_MAX_FILE_BYTES;
        $consent = $this->consent->linkInput($in, null);
        if ($canUpload === false && $canView === false) {
            $in->addError('canView', 'err.at_least_upload_or_view');
        }
        $in->validate();
        if ($ws['folder_id'] === null) {
            throw ApiException::conflict('err.the_target_folder_has_been_permanently_deleted');
        }
        $hash = $password === null ? null : password_hash($password, PASSWORD_ARGON2ID);
        $id = Uuid::v4();
        $token = WorkspaceTokens::newLinkToken();
        $version = $this->tokens->currentVersion();
        $this->db->transaction(function (Database $db) use ($workspaceId, $id, $token, $version, $label, $canUpload, $canView, $hash, $expiresAt, $maxFile, $consent): void {
            $db->value('SELECT id FROM workspaces WHERE id = ? FOR UPDATE', [$workspaceId]);
            if ((int) $db->value('SELECT count(*) FROM workspace_links l WHERE l.workspace_id = ? AND ' . self::ACTIVE, [$workspaceId]) >= self::MAX_ACTIVE_LINKS) {
                throw ApiException::conflict(Translator::m('err.max_active_links_per_workspace', ['max' => self::MAX_ACTIVE_LINKS]));
            }
            $db->exec(
                'INSERT INTO workspace_links (id, workspace_id, token_hash, token_sealed, kek_version, label, can_upload, can_view,
                                              password_hash, expires_at, max_file_bytes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz, ?)',
                [$id, $workspaceId, Database::bytes(WorkspaceTokens::hash($token)), Database::bytes($this->tokens->seal($id, $token, $version)),
                 $version, $label, (bool) $canUpload, (bool) $canView, $hash, $expiresAt, $maxFile],
            );
            self::applyConsent($db, $id, $consent);
        });
        $this->log->info('Workspace-Link angelegt', ['user' => $ownerId, 'workspace' => $workspaceId, 'link' => $id]);
        return $this->presentLink($this->linkRow($ownerId, $id));
    }

    /** @return array<string, mixed> WorkspaceLink (nur aktive Links; Passwortwechsel beendet Sitzungen) */
    public function updateLink(int $ownerId, string $linkId, Input $in): array
    {
        $link = $this->linkRow($ownerId, $linkId);
        $label = $in->has('label') ? self::text($in, 'label') : null;
        $canUpload = $in->bool('canUpload');
        $canView = $in->bool('canView');
        $passwordGiven = $in->has('password');
        $password = $passwordGiven ? $this->passwordInput($in) : null;
        $expiresGiven = $in->has('expiresAt');
        $expiresAt = $expiresGiven ? $this->expiresInput($in) : null;
        $maxGiven = $in->has('maxFileBytes') && $in->raw('maxFileBytes') !== null;
        $maxFile = $in->int('maxFileBytes', false, self::MIN_FILE_BYTES, self::MAX_FILE_BYTES);
        $consent = $this->consent->linkInput($in, $link);
        if (!($canUpload ?? (bool) $link['can_upload']) && !($canView ?? (bool) $link['can_view'])) {
            $in->addError('canView', 'err.at_least_upload_or_view');
        }
        $in->validate();
        if ($link['revoked_at'] !== null) {
            throw ApiException::conflict('err.link_has_been_revoked');
        }
        $this->db->transaction(function (Database $db) use ($linkId, $label, $canUpload, $canView, $passwordGiven, $password, $expiresGiven, $expiresAt, $maxGiven, $maxFile, $consent): void {
            $db->exec(
                'UPDATE workspace_links SET label = coalesce(?, label), can_upload = coalesce(?, can_upload), can_view = coalesce(?, can_view),
                        max_file_bytes = coalesce(?, max_file_bytes), updated_at = now() WHERE id = ?',
                [$label, $canUpload, $canView, $maxGiven ? $maxFile : null, $linkId],
            );
            self::applyConsent($db, $linkId, $consent);
            if ($expiresGiven) {
                $db->exec('UPDATE workspace_links SET expires_at = ?::timestamptz WHERE id = ?', [$expiresAt, $linkId]);
            }
            if ($passwordGiven) {
                // neues Passwort oder Schutz entfernen: neuer Passwortstand, offene Sitzungen und signierte URLs ungültig
                $db->exec(
                    'UPDATE workspace_links SET password_hash = ?, password_version = password_version + 1 WHERE id = ?',
                    [$password === null ? null : password_hash($password, PASSWORD_ARGON2ID), $linkId],
                );
                $db->exec('DELETE FROM workspace_sessions WHERE link_id = ?', [$linkId]);
            }
        });
        return $this->presentLink($this->linkRow($ownerId, $linkId));
    }

    /** Widerruf: sofort wirksam (Sitzungen, offene Uploads); schon widerrufen → nichts zu tun. */
    public function revokeLink(int $ownerId, string $linkId): void
    {
        $this->linkRow($ownerId, $linkId);
        $this->revoke($linkId);
        $this->log->info('Workspace-Link widerrufen', ['user' => $ownerId, 'link' => $linkId]);
    }

    /** Widerruf ohne Eigentümerprüfung (CLI). false = gibt es nicht. */
    public function revoke(string $linkId): bool
    {
        return $this->db->transaction(function (Database $db) use ($linkId): bool {
            $row = $db->one(
                'UPDATE workspace_links SET revoked_at = coalesce(revoked_at, now()), updated_at = now() WHERE id = ?::uuid RETURNING id',
                [$linkId],
            );
            if ($row === null) {
                return false;
            }
            $db->exec('DELETE FROM workspace_sessions WHERE link_id = ?', [$linkId]);
            $this->uploads->discardForLinks([$linkId]);
            return true;
        });
    }

    // --- Hilfen ------------------------------------------------------------------------------------

    /**
     * Urhebernennung/Nutzungsrecht des Links setzen (nur angegebene Felder; Textänderung gilt für künftige Uploads).
     *
     * @param array{attribution: ?bool, enabled: ?bool, textGiven: bool, text: ?string} $c aus WorkspaceConsent::linkInput()
     */
    private static function applyConsent(Database $db, string $linkId, array $c): void
    {
        $db->exec(
            'UPDATE workspace_links SET attribution_enabled = coalesce(?, attribution_enabled),
                    usage_rights_enabled = coalesce(?, usage_rights_enabled),
                    usage_rights_text = CASE WHEN ? THEN ? ELSE usage_rights_text END WHERE id = ?',
            [$c['attribution'], $c['enabled'], $c['textGiven'], $c['text'], $linkId],
        );
    }

    /** @return array<string, mixed> eigener Workspace (sonst 404) */
    public function row(int $ownerId, string $id): array
    {
        return $this->db->one(self::workspaceSql() . ' WHERE w.id = ? AND w.owner_id = ?', [$id, $ownerId]) ?? throw ApiException::notFound();
    }

    /** @return array<string, mixed> Link eines eigenen Workspace (sonst 404) */
    private function linkRow(int $ownerId, string $linkId): array
    {
        return $this->db->one(
            'SELECT l.* FROM workspace_links l JOIN workspaces w ON w.id = l.workspace_id WHERE l.id = ? AND w.owner_id = ?',
            [$linkId, $ownerId],
        ) ?? throw ApiException::notFound();
    }

    private static function workspaceSql(): string
    {
        return "SELECT w.id, w.owner_id, w.name, w.folder_id, w.created_at, w.updated_at, f.name AS folder_name,
                (SELECT string_agg(p.name, '/' ORDER BY a.depth DESC) FROM file_ancestors(w.folder_id) a
                 JOIN file_nodes p ON p.id = a.node_id) AS folder_path,
                (SELECT count(*) FROM workspace_links l WHERE l.workspace_id = w.id AND " . self::ACTIVE . ') AS active_links
            FROM workspaces w LEFT JOIN file_nodes f ON f.id = w.folder_id';
    }

    /**
     * Zielordner prüfen: eigener Ordner, nicht im Papierkorb. Nur über eine Freigabe sichtbar → 404, Datei bzw.
     * Papierkorb → 409 conflict.
     */
    private function ownFolder(int $ownerId, string $folderId): void
    {
        if ($this->access->role($ownerId, $folderId) !== 'owner') {
            throw ApiException::notFound();
        }
        $node = $this->access->node($ownerId, $folderId, 'owner');
        if ($node['kind'] !== 'folder') {
            throw ApiException::conflict('err.not_a_folder');
        }
    }

    private function folderIdInput(Input $in, bool $required): ?string
    {
        $v = $in->raw('folderId');
        if ($v === null) {
            if ($required) {
                $in->addError('folderId', 'err.folder_id_expected');
            }
            return null;
        }
        if (!is_string($v) || !Uuid::isValid($v)) {
            $in->addError('folderId', 'err.uuid_expected');
            return null;
        }
        return strtolower($v);
    }

    /** Name/Bezeichnung: 1…100 Zeichen ohne Steuerzeichen (Leerraum am Rand wird entfernt). */
    private static function text(Input $in, string $key): ?string
    {
        $v = $in->raw($key);
        if (!is_string($v)) {
            $in->addError($key, $v === null ? 'err.required' : 'err.text_expected');
            return null;
        }
        $v = trim($v);
        if ($v === '' || !mb_check_encoding($v, 'UTF-8') || mb_strlen($v) > 100 || preg_match('/\p{Cc}/u', $v)) {
            $in->addError($key, 'err.1_100_characters_without_control_characters');
            return null;
        }
        return $v;
    }

    private function passwordInput(Input $in): ?string
    {
        $v = $in->raw('password');
        if ($v === null) {
            return null;
        }
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || mb_strlen($v) < self::PASSWORD_MIN || mb_strlen($v) > self::PASSWORD_MAX || str_contains($v, "\0")) {
            $in->addError('password', Translator::m('err.length_range', ['min' => self::PASSWORD_MIN, 'max' => self::PASSWORD_MAX]));
            return null;
        }
        return $v;
    }

    /** expiresAt: null oder Zeitpunkt in der Zukunft (UTC, ISO 8601). */
    private function expiresInput(Input $in): ?string
    {
        $t = $in->timestamp('expiresAt');
        if ($t === null) {
            return null;
        }
        if ($t->getTimestamp() <= time()) {
            $in->addError('expiresAt', 'err.must_be_in_the_future');
            return null;
        }
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }

    /** Ordnername aus dem Workspace-Namen (Schrägstriche ersetzt, verbotene Namen vermieden). */
    private static function folderName(string $name): string
    {
        $folder = trim((string) preg_replace('#[/\\\\]#', '-', $name));
        $nfc = \Normalizer::normalize($folder, \Normalizer::FORM_C);
        $folder = is_string($nfc) ? $nfc : $folder;
        return FileNames::problem($folder) === null ? $folder : 'Workspace';
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function presentWorkspace(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'folder' => $r['folder_id'] === null ? null : [
                'id' => (string) $r['folder_id'],
                'name' => (string) $r['folder_name'],
                'path' => '/' . (string) $r['folder_path'],
            ],
            'createdAt' => Time::iso($r['created_at']),
            'updatedAt' => Time::iso($r['updated_at']),
            'activeLinks' => (int) $r['active_links'],
        ];
    }

    /**
     * @param array<string, mixed> $r Zeile aus workspace_links
     * @return array<string, mixed>
     */
    private function presentLink(array $r): array
    {
        $url = null;
        try {
            $base = $this->config->publicUrl();
            $url = $base . '/#/w/' . $this->tokens->open((string) $r['id'], (string) $r['token_sealed'], (int) $r['kek_version']);
        } catch (\Throwable $e) {
            // z. B. alter Hauptschlüssel nach key:rotate schon entfernt: Link bleibt gültig, ist aber nicht mehr anzeigbar
            $this->log->warning('Workspace-Link nicht entschlüsselbar', ['link' => $r['id'], 'error' => $e->getMessage()]);
        }
        return [
            'id' => (string) $r['id'],
            'workspaceId' => (string) $r['workspace_id'],
            'label' => (string) $r['label'],
            'canUpload' => (bool) $r['can_upload'],
            'canView' => (bool) $r['can_view'],
            'passwordProtected' => $r['password_hash'] !== null,
            'expiresAt' => Time::iso($r['expires_at']),
            'maxFileBytes' => (int) $r['max_file_bytes'],
            'url' => $url,
            'createdAt' => Time::iso($r['created_at']),
            'revokedAt' => Time::iso($r['revoked_at']),
            'lastUsedAt' => Time::iso($r['last_used_at']),
            'uploadCount' => (int) $r['upload_count'],
            'uploadBytes' => (int) $r['upload_bytes'],
            'attributionEnabled' => (bool) $r['attribution_enabled'],
            'usageRights' => ['enabled' => (bool) $r['usage_rights_enabled'], 'text' => $r['usage_rights_text'] === null ? null : (string) $r['usage_rights_text']],
        ];
    }
}
