<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

use Polder\Db\Database;
use Polder\Http\ApiException;
use Psr\Log\LoggerInterface;

/**
 * Konten zu LDAP-Identitäten: finden (stabile Kennung, sonst vom Administrator vorbereiteter Anmeldename),
 * bei Bedarf anlegen und bei jeder Anmeldung E-Mail, Name sowie – wenn eine Gruppen-Zuordnung eingerichtet
 * ist – Rolle, Instanz-Administrator und Organisationen angleichen. Änderungen stehen im audit_log.
 *
 * Schutz: Gesperrte Konten bleiben gesperrt (kein Abgleich). Instanz-Administrator wird nur über eine
 * Zuordnung mit instanceAdmin vergeben und mit der Gruppe wieder entzogen – nie den letzten aktiven.
 */
final class LdapAccounts
{
    public function __construct(private readonly Database $db, private readonly LoggerInterface $log)
    {
    }

    /**
     * Konto zur Identität: bestehend (per Kennung oder vorbereitetem Anmeldenamen), neu angelegt (Auto-Anlage) oder
     * 403 ldap_no_account. Die Zeile enthält den Stand vor dem Abgleich.
     *
     * @return array<string, mixed>
     */
    public function resolve(LdapIdentity $id, LdapSettings $s, ?string $ip): array
    {
        $user = $this->db->one('SELECT * FROM users WHERE ldap_id = ?', [$id->id]);
        if ($user === null) {
            // Vorbereitetes Konto (Administrator hat den Anmeldenamen eingetragen): bei der ersten Anmeldung verknüpfen
            $user = $this->db->one(
                "UPDATE users SET ldap_id = ? WHERE lower(ldap_login) = lower(?) AND ldap_id IS NULL AND auth_source = 'ldap' RETURNING *",
                [$id->id, $id->login],
            );
            if ($user !== null) {
                $this->audit((int) $user['id'], 'ldap_account_linked', ['target' => (int) $user['id']], $ip);
            }
        }
        if ($user !== null) {
            return $user;
        }
        if (!$s->autoCreate) {
            $this->audit(null, 'ldap_login_no_account', [], $ip);
            throw new ApiException(403, 'ldap_no_account', 'err.there_is_no_polder_account_for_this_sign_in_yet');
        }
        if ($id->email === null || filter_var($id->email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(403, 'ldap_no_email', 'err.the_directory_has_no_valid_email_address_for_thi');
        }
        if ($this->db->value('SELECT 1 FROM users WHERE lower(email) = lower(?)', [$id->email]) !== null) {
            // Nie ein bestehendes Konto (z. B. den Administrator) über eine Adresse aus dem Verzeichnis übernehmen
            $this->audit(null, 'ldap_login_email_conflict', [], $ip);
            throw new ApiException(409, 'email_taken', 'err.a_polder_account_already_exists_for_this_email_a');
        }
        $newId = (int) $this->db->value(
            "INSERT INTO users (email, display_name, status, auth_source, ldap_id, ldap_login, ldap_dn, role_id)
             VALUES (?, ?, 'active', 'ldap', ?, ?, ?, (SELECT id FROM roles WHERE key = 'standard')) RETURNING id",
            [$id->email, $id->name, $id->id, $id->login, $id->dn],
        );
        $this->audit($newId, 'account_created', ['method' => 'ldap', 'target' => $newId], $ip);
        $this->log->info('Neues Konto aus LDAP angelegt', ['user' => $newId]);
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$newId]) ?? throw new \RuntimeException('Konto fehlt');
    }

    /**
     * Stammdaten und – bei eingerichteter Zuordnung – Rechte angleichen.
     *
     * @param array<string, mixed> $user Zeile aus resolve()
     * @return array<string, mixed> aktueller Stand
     */
    public function sync(array $user, LdapIdentity $id, LdapSettings $s, ?string $ip): array
    {
        $userId = (int) $user['id'];
        $changes = [];
        $this->db->transaction(function (Database $db) use ($userId, $id, $s, &$changes): void {
            // Gleiche Sperrreihenfolge wie die Kontenverwaltung (Schutz „letzter Administrator“)
            $db->exec('SELECT pg_advisory_xact_lock(1431323469)');
            $u = $db->one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($u === null) {
                return;
            }
            $set = ["auth_source = 'ldap'", 'ldap_dn = ?', 'ldap_login = ?', 'ldap_synced_at = now()'];
            $args = [$id->dn, $id->login];
            if ($u['ldap_id'] === null) {
                $set[] = 'ldap_id = ?';
                $args[] = $id->id;
            }
            if ($id->email !== null && filter_var($id->email, FILTER_VALIDATE_EMAIL) !== false && strtolower((string) $u['email']) !== strtolower($id->email)) {
                if ($db->value('SELECT 1 FROM users WHERE lower(email) = lower(?) AND id <> ?', [$id->email, $userId]) === null) {
                    $set[] = 'email = ?';
                    $args[] = $id->email;
                    $changes['email'] = true;
                } else {
                    $this->log->warning('LDAP: E-Mail-Adresse gehört schon einem anderen Konto, bleibt unverändert', ['user' => $userId]);
                }
            }
            if ($id->name !== null && $id->name !== $u['display_name']) {
                $set[] = 'display_name = ?';
                $args[] = $id->name;
                $changes['displayName'] = true;
            }
            $db->exec('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?', [...$args, $userId]);
            if ($s->hasGroupMap()) {
                $this->applyGroups($db, $u, $id, $s, $changes);
            }
        });
        if ($changes !== []) {
            $this->audit($userId, 'ldap_sync', ['target' => $userId] + $changes, $ip);
        }
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$userId]) ?? $user;
    }

    /**
     * @param array<string, mixed> $u
     * @param array<string, mixed> $changes
     */
    private function applyGroups(Database $db, array $u, LdapIdentity $id, LdapSettings $s, array &$changes): void
    {
        $userId = (int) $u['id'];
        $want = GroupMap::evaluate($s->groupMap, $id->groups);

        // Instanz-Administrator
        $isAdmin = (bool) $u['is_admin'];
        $ldapAdmin = (bool) $u['ldap_admin'];
        $newAdmin = $isAdmin;
        if ($want['managesAdmin']) {
            if ($want['instanceAdmin'] && !$isAdmin) {
                $newAdmin = true;
                $ldapAdmin = true;
            } elseif (!$want['instanceAdmin'] && $isAdmin && $ldapAdmin) {
                $others = (int) $db->value("SELECT count(*) FROM users WHERE is_admin AND status = 'active' AND id <> ?", [$userId]);
                if ($others > 0) {
                    $newAdmin = false;
                    $ldapAdmin = false;
                } else {
                    $this->log->warning('LDAP: Administrator-Recht bleibt, weil es der letzte aktive Administrator ist', ['user' => $userId]);
                }
            }
        }
        if ($newAdmin !== $isAdmin) {
            $db->exec('UPDATE users SET is_admin = ?, ldap_admin = ? WHERE id = ?', [$newAdmin, $ldapAdmin, $userId]);
            $changes['admin'] = [$isAdmin, $newAdmin];
        }

        // Rolle: verwaltet die Zuordnung Rollen, gilt die der passenden Gruppe (sonst „standard“); sonst folgt
        // höchstens die mitgelieferte Rolle dem Administrator-Recht
        $current = $db->one('SELECT r.key FROM roles r WHERE r.id = ?', [(int) ($u['role_id'] ?? 0)]);
        $currentKey = $current === null ? null : (string) $current['key'];
        $targetKey = $currentKey;
        if ($want['managesRole']) {
            $targetKey = $want['role'] ?? ($newAdmin ? 'administrator' : 'standard');
        } elseif ($newAdmin !== $isAdmin) {
            $targetKey = $newAdmin ? 'administrator' : 'standard';
        }
        if ($targetKey !== null && $targetKey !== $currentKey) {
            $roleId = $db->value('SELECT id FROM roles WHERE key = ?', [$targetKey]);
            if ($roleId === null) {
                $this->log->warning('LDAP: Rolle der Gruppen-Zuordnung existiert nicht', ['role' => $targetKey]);
            } else {
                $db->exec('UPDATE users SET role_id = ? WHERE id = ?', [(int) $roleId, $userId]);
                $changes['role'] = [$currentKey, $targetKey];
            }
        }

        // Organisationen: nur Mitgliedschaften, die eine Zuordnung angelegt hat, werden auch wieder entfernt
        foreach ($want['managedOrgs'] as $orgId) {
            if ($db->value('SELECT id FROM orgs WHERE id = ?', [$orgId]) === null) {
                continue;
            }
            $row = $db->one('SELECT role, ldap_managed FROM org_members WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
            $role = $want['orgs'][$orgId] ?? null;
            if ($role !== null) {
                if ($row === null) {
                    $db->exec('INSERT INTO org_members (org_id, user_id, role, ldap_managed) VALUES (?, ?, ?, true)', [$orgId, $userId, $role]);
                    $changes['orgs'][$orgId] = [null, $role];
                } elseif ($row['ldap_managed'] === true && $row['role'] !== $role) {
                    $db->exec('UPDATE org_members SET role = ? WHERE org_id = ? AND user_id = ?', [$role, $orgId, $userId]);
                    $changes['orgs'][$orgId] = [$row['role'], $role];
                }
            } elseif ($row !== null && $row['ldap_managed'] === true) {
                if ($row['role'] === 'owner' && (int) $db->value("SELECT count(*) FROM org_members WHERE org_id = ? AND role = 'owner' AND user_id <> ?", [$orgId, $userId]) === 0) {
                    $this->log->warning('LDAP: Mitgliedschaft bleibt, weil es der letzte Eigentümer der Organisation ist', ['user' => $userId, 'org' => $orgId]);
                    continue;
                }
                $db->exec('DELETE FROM org_members WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
                $db->exec('UPDATE devices SET org_id = NULL, updated_at = now() WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
                $changes['orgs'][$orgId] = [$row['role'], null];
            }
        }
    }

    /** @param array<string, mixed> $details */
    private function audit(?int $userId, string $event, array $details, ?string $ip): void
    {
        $ip = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
        $this->db->exec(
            'INSERT INTO audit_log (user_id, event, details, ip) VALUES (?, ?, ?::jsonb, ?::inet)',
            [$userId, $event, $details === [] ? new \stdClass() : $details, $ip],
        );
    }
}
