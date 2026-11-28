<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\I18n\Translator;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Notify\MailException;
use Polder\Notify\Mailer;
use Psr\Log\LoggerInterface;

/**
 * Freigaben von Ordnern und Einladungen (docs/KONZEPT-DATEIEN-BACKUP.md 3.2).
 *
 * - Nur der Eigentümer lädt ein (E-Mail + Rolle viewer/editor). Freigaben verschachteln sich nicht:
 *   ein Ordner in bzw. über einer aktiven Freigabe kann nicht geteilt werden (409 conflict).
 * - Einladung per Mail mit Link PUBLIC_URL/#/invitation/<token>: 256 Bit Zufall, in der DB nur der
 *   SHA-256, 30 Tage gültig, einmalig. Erneut einladen = neues Token, neue Mail (das alte gilt nicht mehr).
 * - Annehmen über den Link (Token, unabhängig von der E-Mail-Adresse des Kontos) oder über die
 *   Konto-E-Mail (ohne Groß-/Kleinschreibung) unter „Einladungen“.
 * - Entziehen (Eigentümer) bzw. Verlassen (Mitglied): state = revoked; Zugriff endet sofort.
 */
final class ShareService
{
    public const TOKEN_DAYS = 30;
    public const ROLES = ['viewer', 'editor'];
    /** Schutz vor Mail-Fluten: höchstens so viele Einladungen (Mails) je Nutzer und Stunde */
    public const MAX_INVITES_PER_HOUR = 50;

    public function __construct(
        private readonly Database $db,
        private readonly FileAccess $access,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * Mitglieder einer Freigabe (nur Eigentümer; ohne entzogene).
     *
     * @return list<array<string, mixed>>
     */
    public function members(int $userId, string $nodeId): array
    {
        $this->access->node($userId, $nodeId, 'owner', true);
        return $this->db->all(
            "SELECT m.*, u.display_name AS user_name FROM share_members m JOIN shares s ON s.id = m.share_id
             LEFT JOIN users u ON u.id = m.user_id
             WHERE s.node_id = ? AND m.state <> 'revoked' ORDER BY m.invited_at, m.id",
            [$nodeId],
        );
    }

    /**
     * Einladen (bzw. erneut einladen: neues Token, neue Mail).
     *
     * @return array{member: array<string, mixed>, mail_sent: bool}
     */
    public function invite(int $userId, string $nodeId, string $email, string $role, ?string $message): array
    {
        $email = trim($email);
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ApiException::validation(['email' => 'err.invalid_email_address']);
        }
        $recent = (int) $this->db->value(
            "SELECT count(*) FROM audit_log WHERE user_id = ? AND event = 'share_invited' AND created_at > now() - interval '1 hour'",
            [$userId],
        );
        if ($recent >= self::MAX_INVITES_PER_HOUR) {
            throw new ApiException(429, 'rate_limited', 'err.too_many_invitations_try_again_later', [], ['Retry-After' => '3600']);
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        [$member, $folder, $inviter] = $this->db->transaction(function (Database $db) use ($userId, $nodeId, $email, $role, $message, $token): array {
            $owner = $db->value('SELECT owner_id FROM file_nodes WHERE id = ?', [$nodeId]);
            if ($owner === null) {
                throw ApiException::notFound();
            }
            FileAccess::lockTree($db, (int) $owner);
            $node = $this->access->node($userId, $nodeId, 'owner');
            if ($node['kind'] !== 'folder') {
                throw ApiException::conflict('err.only_folders_can_be_shared');
            }
            $inviter = $db->one('SELECT id, email, display_name, locale FROM users WHERE id = ?', [$userId]) ?? throw ApiException::notFound();
            if (mb_strtolower($email) === mb_strtolower((string) $inviter['email'])) {
                throw ApiException::validation(['email' => 'err.that_is_your_own_address']);
            }
            // Keine verschachtelten Freigaben
            if ($node['parent_id'] !== null && $this->access->shareOf((string) $node['parent_id']) !== null) {
                throw ApiException::conflict('err.the_folder_is_already_inside_a_share');
            }
            $nested = (bool) $db->value(
                "SELECT EXISTS (SELECT 1 FROM file_subtree(?::uuid) t JOIN shares s ON s.node_id = t.node_id
                    WHERE t.node_id <> ?::uuid AND EXISTS (SELECT 1 FROM share_members m WHERE m.share_id = s.id AND m.state IN ('invited', 'accepted')))",
                [$nodeId, $nodeId],
            );
            if ($nested) {
                throw ApiException::conflict('err.the_folder_already_contains_a_share');
            }
            $shareId = $db->value('SELECT id FROM shares WHERE node_id = ?', [$nodeId])
                ?? $db->value('INSERT INTO shares (node_id, owner_id) VALUES (?, ?) RETURNING id', [$nodeId, $userId]);
            $existing = $db->one(
                "SELECT * FROM share_members WHERE share_id = ? AND lower(email) = lower(?) AND state IN ('invited', 'accepted') FOR UPDATE",
                [$shareId, $email],
            );
            if ($existing !== null && $existing['state'] === 'accepted') {
                throw ApiException::conflict('err.already_a_member_change_the_role_via_patch_files');
            }
            $hash = Database::bytes(hash('sha256', $token, true));
            $msg = $message === null || trim($message) === '' ? null : trim($message);
            if ($existing !== null) {
                $member = $db->one(
                    'UPDATE share_members SET role = ?, token_hash = ?, token_expires_at = now() + make_interval(days => ?),
                            message = ?, invited_by = ?, invited_at = now(), updated_at = now()
                     WHERE id = ? RETURNING *',
                    [$role, $hash, self::TOKEN_DAYS, $msg, $userId, $existing['id']],
                );
            } else {
                $member = $db->one(
                    'INSERT INTO share_members (share_id, email, role, token_hash, token_expires_at, message, invited_by)
                     VALUES (?, ?, ?, ?, now() + make_interval(days => ?), ?, ?) RETURNING *',
                    [$shareId, $email, $role, $hash, self::TOKEN_DAYS, $msg, $userId],
                );
            }
            $db->exec(
                "INSERT INTO audit_log (user_id, event, details) VALUES (?, 'share_invited', ?::jsonb)",
                [$userId, ['node_id' => $nodeId, 'member_id' => $member['id'] ?? null, 'role' => $role]],
            );
            return [$member, (string) $node['name'], $inviter];
        });
        if ($member === null) {
            throw new \RuntimeException('Einladung nicht gespeichert');
        }
        $sent = $this->sendInvitation($email, $token, $folder, $role, $inviter, $member['message'] ?? null);
        return ['member' => $member + ['user_name' => null], 'mail_sent' => $sent];
    }

    /** @return array<string, mixed> */
    public function changeRole(int $userId, string $memberId, string $role): array
    {
        $m = $this->ownedMember($userId, $memberId);
        if (!in_array($m['state'], ['invited', 'accepted'], true)) {
            throw ApiException::notFound();
        }
        $this->db->exec('UPDATE share_members SET role = ?, updated_at = now() WHERE id = ?', [$role, $memberId]);
        return $this->member($memberId);
    }

    /** Eigentümer entzieht; Mitglied verlässt die Freigabe (eigene, angenommene Mitgliedschaft). */
    public function remove(int $userId, string $memberId): void
    {
        $m = $this->db->one(
            'SELECT m.*, s.owner_id, s.node_id FROM share_members m JOIN shares s ON s.id = m.share_id WHERE m.id = ?',
            [$memberId],
        );
        if ($m === null || $m['state'] === 'revoked') {
            throw ApiException::notFound();
        }
        $isOwner = (int) $m['owner_id'] === $userId;
        if (!$isOwner && !((int) $m['user_id'] === $userId && $m['state'] === 'accepted')) {
            throw ApiException::notFound();
        }
        $this->db->exec(
            "UPDATE share_members SET state = 'revoked', revoked_at = now(), token_hash = NULL, updated_at = now() WHERE id = ?",
            [$memberId],
        );
        $this->db->exec(
            'INSERT INTO audit_log (user_id, event, details) VALUES (?, ?, ?::jsonb)',
            [$userId, $isOwner ? 'share_revoked' : 'share_left', ['node_id' => $m['node_id'], 'member_id' => $memberId]],
        );
    }

    /**
     * Offene Einladungen an die E-Mail-Adresse des Kontos.
     *
     * @return list<array<string, mixed>>
     */
    public function invitations(int $userId): array
    {
        return $this->db->all(
            "SELECT m.id, n.name AS folder_name, m.role, u.display_name AS inviter_name, u.email AS inviter_email,
                    m.invited_at, m.token_expires_at
             FROM share_members m JOIN shares s ON s.id = m.share_id JOIN file_nodes n ON n.id = s.node_id
             LEFT JOIN users u ON u.id = m.invited_by
             WHERE m.state = 'invited' AND m.token_expires_at > now() AND n.trashed_at IS NULL AND s.owner_id <> :u
               AND lower(m.email) = (SELECT lower(email) FROM users WHERE id = :u)
             ORDER BY m.invited_at DESC, m.id",
            ['u' => $userId],
        );
    }

    /** Einladung (an die Konto-E-Mail) annehmen; liefert die ID des freigegebenen Ordners. */
    public function accept(int $userId, string $memberId): string
    {
        return $this->db->transaction(function (Database $db) use ($userId, $memberId): string {
            $m = $db->one(
                "SELECT m.*, s.node_id, s.owner_id FROM share_members m JOIN shares s ON s.id = m.share_id
                 WHERE m.id = ? AND m.state = 'invited' AND m.token_expires_at > now()
                   AND lower(m.email) = (SELECT lower(email) FROM users WHERE id = ?)
                 FOR UPDATE OF m",
                [$memberId, $userId],
            );
            return $this->acceptRow($db, $userId, $m);
        });
    }

    /** Link aus der Mail: gilt unabhängig von der E-Mail-Adresse des Kontos, einmalig. */
    public function acceptToken(int $userId, string $token): string
    {
        if ($token === '' || strlen($token) > 200) {
            throw ApiException::notFound();
        }
        return $this->db->transaction(function (Database $db) use ($userId, $token): string {
            $m = $db->one(
                "SELECT m.*, s.node_id, s.owner_id FROM share_members m JOIN shares s ON s.id = m.share_id
                 WHERE m.token_hash = ? AND m.state = 'invited' AND m.token_expires_at > now()
                 FOR UPDATE OF m",
                [Database::bytes(hash('sha256', $token, true))],
            );
            return $this->acceptRow($db, $userId, $m);
        });
    }

    public function decline(int $userId, string $memberId): void
    {
        $n = $this->db->exec(
            "UPDATE share_members SET state = 'declined', declined_at = now(), token_hash = NULL, updated_at = now()
             WHERE id = ? AND state = 'invited' AND lower(email) = (SELECT lower(email) FROM users WHERE id = ?)",
            [$memberId, $userId],
        );
        if ($n === 0) {
            throw ApiException::notFound();
        }
    }

    /**
     * Angenommene Freigaben anderer: Wurzelordner mit Eigentümer und eigener Mitgliedschaft (zum Verlassen).
     *
     * @return list<array{node_id: string, owner_id: int, owner_name: ?string, owner_email: string, member_id: string, role: string}>
     */
    public function sharedWithMe(int $userId): array
    {
        $rows = $this->db->all(
            "SELECT s.node_id, s.owner_id, u.display_name AS owner_name, u.email AS owner_email, m.id AS member_id, m.role
             FROM share_members m JOIN shares s ON s.id = m.share_id JOIN file_nodes n ON n.id = s.node_id
             JOIN users u ON u.id = s.owner_id
             WHERE m.user_id = ? AND m.state = 'accepted' AND n.trashed_at IS NULL
             ORDER BY lower(n.name), n.id",
            [$userId],
        );
        return array_map(fn (array $r): array => [
            'node_id' => (string) $r['node_id'],
            'owner_id' => (int) $r['owner_id'],
            'owner_name' => $r['owner_name'] === null ? null : (string) $r['owner_name'],
            'owner_email' => (string) $r['owner_email'],
            'member_id' => (string) $r['member_id'],
            'role' => (string) $r['role'],
        ], $rows);
    }

    /** @return array<string, mixed> */
    public function member(string $memberId): array
    {
        return $this->db->one(
            'SELECT m.*, u.display_name AS user_name FROM share_members m LEFT JOIN users u ON u.id = m.user_id WHERE m.id = ?',
            [$memberId],
        ) ?? throw ApiException::notFound();
    }

    /** @return array<string, mixed> */
    private function ownedMember(int $userId, string $memberId): array
    {
        $m = $this->db->one(
            'SELECT m.*, s.owner_id FROM share_members m JOIN shares s ON s.id = m.share_id WHERE m.id = ?',
            [$memberId],
        );
        if ($m === null || $m['state'] === 'revoked') {
            throw ApiException::notFound();
        }
        if ((int) $m['owner_id'] !== $userId) {
            // Mitglieder sehen ihre eigene Mitgliedschaft, verwalten sie aber nicht
            if ((int) $m['user_id'] === $userId) {
                throw new ApiException(403, 'forbidden', 'err.only_the_owner_may_do_that');
            }
            throw ApiException::notFound();
        }
        return $m;
    }

    /** @param array<string, mixed>|null $m */
    private function acceptRow(Database $db, int $userId, ?array $m): string
    {
        if ($m === null) {
            throw ApiException::notFound();
        }
        if ((int) $m['owner_id'] === $userId) {
            throw ApiException::conflict('err.your_own_share');
        }
        $node = $db->one('SELECT trashed_at FROM file_nodes WHERE id = ?', [$m['node_id']]);
        if ($node === null || $node['trashed_at'] !== null) {
            throw ApiException::notFound();
        }
        $already = $db->value(
            "SELECT id FROM share_members WHERE share_id = ? AND user_id = ? AND state = 'accepted' AND id <> ?",
            [$m['share_id'], $userId, $m['id']],
        );
        if ($already !== null) {
            // Schon Mitglied (z. B. über eine zweite Adresse eingeladen): Einladung verbrauchen
            $db->exec("UPDATE share_members SET state = 'revoked', revoked_at = now(), token_hash = NULL, updated_at = now() WHERE id = ?", [$m['id']]);
            return (string) $m['node_id'];
        }
        $db->exec(
            "UPDATE share_members SET state = 'accepted', user_id = ?, accepted_at = now(), token_hash = NULL, updated_at = now() WHERE id = ?",
            [$userId, $m['id']],
        );
        $db->exec(
            "INSERT INTO audit_log (user_id, event, details) VALUES (?, 'share_accepted', ?::jsonb)",
            [$userId, ['node_id' => $m['node_id'], 'member_id' => $m['id']]],
        );
        return (string) $m['node_id'];
    }

    /**
     * Einladungs-Mail (zweisprachig, ohne Dateinamen außer dem Ordnernamen). Fehler werden nur protokolliert:
     * die Einladung bleibt gültig und ist auch im Web/in der App unter „Einladungen“ annehmbar.
     *
     * @param array<string, mixed> $inviter
     */
    private function sendInvitation(string $email, string $token, string $folder, string $role, array $inviter, mixed $message): bool
    {
        $base = $this->config->publicUrl();
        $link = $base . '/#/invitation/' . $token;
        $who = is_string($inviter['display_name'] ?? null) && $inviter['display_name'] !== ''
            ? $inviter['display_name'] . ' (' . $inviter['email'] . ')'
            : (string) $inviter['email'];
        $note = is_string($message) && $message !== '' ? $message : null;
        // Sprache: eingeladenes Konto (falls es eines gibt), sonst Sprache des Einladenden, sonst Standard der Instanz
        $recipient = $this->db->value('SELECT locale FROM users WHERE lower(email) = lower(?)', [$email]);
        $loc = Translator::normalize(is_string($recipient) ? $recipient : null)
            ?? Translator::normalize(is_string($inviter['locale'] ?? null) ? $inviter['locale'] : null)
            ?? Translator::defaultLocale();
        $what = Translator::t($role === 'editor' ? 'mail.invite.role_editor' : 'mail.invite.role_viewer', [], $loc);
        $days = self::TOKEN_DAYS;

        $text = Translator::t('mail.greeting', [], $loc) . "\n\n"
            . Translator::t('mail.invite.intro', ['who' => $who, 'folder' => $folder, 'what' => $what], $loc) . "\n\n"
            . ($note !== null ? Translator::t('mail.invite.message', [], $loc) . "\n$note\n\n" : '')
            . Translator::t('mail.invite.accept', [], $loc) . ":\n$link\n\n"
            . Translator::t('mail.invite.validity', ['days' => $days], $loc) . "\n\n"
            . Translator::t('mail.invite.ignore', [], $loc) . "\n\n" . Translator::t('mail.signature', [], $loc) . "\n";
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="' . $loc . '"><body style="font-family:sans-serif;line-height:1.5;color:#222">'
            . '<p>' . $h(Translator::t('mail.greeting', [], $loc)) . '</p>'
            . '<p>' . $h(Translator::t('mail.invite.intro', ['who' => $who, 'folder' => '@@FOLDER@@', 'what' => $what], $loc)) . '</p>'
            . ($note !== null ? '<blockquote style="border-left:3px solid #ccc;margin:0;padding-left:12px">' . nl2br($h($note)) . '</blockquote>' : '')
            . '<p><a href="' . $h($link) . '" style="display:inline-block;padding:10px 18px;background:#1a73e8;color:#fff;'
            . 'text-decoration:none;border-radius:6px">' . $h(Translator::t('mail.invite.accept', [], $loc)) . '</a></p>'
            . '<p style="font-size:13px;color:#555">' . $h(Translator::t('mail.invite.validity', ['days' => $days], $loc)) . ' '
            . $h(Translator::t('mail.invite.ignore', [], $loc)) . '</p>'
            . '<p>' . $h(Translator::t('mail.signature', [], $loc)) . '</p></body></html>';
        $html = str_replace('@@FOLDER@@', '<strong>' . $h($folder) . '</strong>', $html);
        try {
            $this->mailer->send($email, Translator::t('mail.invite.subject', ['folder' => $folder], $loc), $text, $html);
            return true;
        } catch (MailException $e) {
            $this->log->warning('Einladungs-Mail nicht versendet', ['error' => $e->getMessage()]);
            return false;
        }
    }
}
