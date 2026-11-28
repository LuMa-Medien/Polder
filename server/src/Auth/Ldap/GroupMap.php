<?php

declare(strict_types=1);

namespace Polder\Auth\Ldap;

/**
 * Zuordnung LDAP-Gruppe → Polder. Ein Eintrag: group (DN oder Name der Gruppe), und mindestens eines von
 * role (Rollenschlüssel), instanceAdmin (Instanz-Administrator), org (Organisations-ID, mit orgRole).
 * Gespeichert als JSON-Liste in der Einstellung LDAP_GROUP_MAP.
 *
 * @phpstan-type Rule array{group: string, role: ?string, instanceAdmin: bool, org: ?int, orgRole: ?string}
 */
final class GroupMap
{
    public const ORG_ROLES = ['viewer', 'member', 'admin', 'owner'];
    public const MAX_RULES = 200;

    /**
     * Eingabe prüfen und vereinheitlichen.
     *
     * @return array{rules: list<array{group: string, role: ?string, instanceAdmin: bool, org: ?int, orgRole: ?string}>, error: ?string}
     */
    public static function normalize(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return ['rules' => [], 'error' => 'Liste von Zuordnungen erwartet'];
        }
        if (count($raw) > self::MAX_RULES) {
            return ['rules' => [], 'error' => 'Höchstens ' . self::MAX_RULES . ' Zuordnungen'];
        }
        $rules = [];
        foreach ($raw as $i => $r) {
            $n = $i + 1;
            if (!is_array($r)) {
                return ['rules' => [], 'error' => "Zuordnung $n: Objekt erwartet"];
            }
            $group = is_string($r['group'] ?? null) ? trim($r['group']) : '';
            if ($group === '' || mb_strlen($group) > 500 || preg_match('/\p{Cc}/u', $group) === 1) {
                return ['rules' => [], 'error' => "Zuordnung $n: Gruppe (Name oder DN) fehlt"];
            }
            $role = $r['role'] ?? null;
            if ($role === '') {
                $role = null;
            }
            if ($role !== null && (!is_string($role) || preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $role) !== 1)) {
                return ['rules' => [], 'error' => "Zuordnung $n: ungültiger Rollenschlüssel"];
            }
            $admin = ($r['instanceAdmin'] ?? false) === true;
            $org = $r['org'] ?? null;
            if ($org === '' || $org === 0) {
                $org = null;
            }
            if ($org !== null) {
                if (is_string($org) && ctype_digit($org)) {
                    $org = (int) $org;
                }
                if (!is_int($org) || $org < 1) {
                    return ['rules' => [], 'error' => "Zuordnung $n: ungültige Organisation"];
                }
            }
            $orgRole = $r['orgRole'] ?? null;
            if ($org === null) {
                $orgRole = null;
            } else {
                $orgRole = $orgRole === null || $orgRole === '' ? 'member' : $orgRole;
                if (!is_string($orgRole) || !in_array($orgRole, self::ORG_ROLES, true)) {
                    return ['rules' => [], 'error' => "Zuordnung $n: Organisationsrolle viewer, member, admin oder owner"];
                }
            }
            if ($role === null && !$admin && $org === null) {
                return ['rules' => [], 'error' => "Zuordnung $n: Rolle, Instanz-Administrator oder Organisation fehlt"];
            }
            $rules[] = ['group' => $group, 'role' => $role, 'instanceAdmin' => $admin, 'org' => $org, 'orgRole' => $orgRole];
        }
        return ['rules' => $rules, 'error' => null];
    }

    /** @return list<array{group: string, role: ?string, instanceAdmin: bool, org: ?int, orgRole: ?string}> */
    public static function parse(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }
        return self::normalize(json_decode($json, true))['rules'];
    }

    /**
     * Gilt ein Gruppeneintrag der Zuordnung? Vergleich mit dem DN (vereinheitlicht) oder dem Namen (cn), ohne
     * Beachtung der Groß-/Kleinschreibung.
     *
     * @param array{group: string, role: ?string, instanceAdmin: bool, org: ?int, orgRole: ?string} $rule
     * @param list<array{dn: string, name: string}> $groups
     */
    public static function matches(array $rule, array $groups): bool
    {
        $isDn = str_contains($rule['group'], '=');
        $want = $isDn ? LdapFilter::normalizeDn($rule['group']) : mb_strtolower($rule['group']);
        foreach ($groups as $g) {
            if ($isDn ? LdapFilter::normalizeDn($g['dn']) === $want : mb_strtolower($g['name']) === $want) {
                return true;
            }
        }
        return false;
    }

    /**
     * Was die Gruppen eines Nutzers ergeben: role (erste passende Zuordnung mit Rolle), instanceAdmin, orgs
     * (Organisation → stärkste Organisationsrolle), dazu was die Zuordnung überhaupt verwaltet.
     *
     * @param list<array{group: string, role: ?string, instanceAdmin: bool, org: ?int, orgRole: ?string}> $rules
     * @param list<array{dn: string, name: string}> $groups
     * @return array{role: ?string, instanceAdmin: bool, orgs: array<int, string>, managesRole: bool, managesAdmin: bool, managedOrgs: list<int>}
     */
    public static function evaluate(array $rules, array $groups): array
    {
        $out = ['role' => null, 'instanceAdmin' => false, 'orgs' => [], 'managesRole' => false, 'managesAdmin' => false, 'managedOrgs' => []];
        $rank = array_flip(self::ORG_ROLES);
        foreach ($rules as $r) {
            if ($r['role'] !== null) {
                $out['managesRole'] = true;
            }
            if ($r['instanceAdmin']) {
                $out['managesAdmin'] = true;
            }
            if ($r['org'] !== null && !in_array($r['org'], $out['managedOrgs'], true)) {
                $out['managedOrgs'][] = $r['org'];
            }
            if (!self::matches($r, $groups)) {
                continue;
            }
            if ($r['role'] !== null && $out['role'] === null) {
                $out['role'] = $r['role'];
            }
            if ($r['instanceAdmin']) {
                $out['instanceAdmin'] = true;
            }
            if ($r['org'] !== null && $r['orgRole'] !== null) {
                $cur = $out['orgs'][$r['org']] ?? null;
                if ($cur === null || $rank[$r['orgRole']] > $rank[$cur]) {
                    $out['orgs'][$r['org']] = $r['orgRole'];
                }
            }
        }
        return $out;
    }
}
