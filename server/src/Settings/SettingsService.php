<?php

declare(strict_types=1);

namespace Polder\Settings;

use Polder\I18n\Translator;
use Polder\Auth\Ldap\GroupMap;
use Polder\Auth\Ldap\LdapFilter;
use Polder\Auth\Ldap\LdapSettings;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Setup\InstanceSettings;

/**
 * Einstellungen für die Verwaltung lesen und ändern. Geheime Werte verlassen den Server nie: Die API meldet
 * nur „gesetzt“; Ersetzen geht, Auslesen nicht. Jede Änderung steht im audit_log (Schlüssel, bei
 * nicht geheimen Werten alter und neuer Wert).
 */
final class SettingsService
{
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly InstanceSettings $settings,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $meta = $this->settings->meta();
        $out = [];
        foreach (SettingsRegistry::all() as $key => $def) {
            $secret = SettingsRegistry::isSecret($key);
            $db = $meta[$key] ?? null;
            $env = in_array($key, SettingsRegistry::dbOnly(), true) ? null : $this->config->envValue($key);
            $source = $db !== null ? 'admin' : ($env !== null ? 'env' : 'default');
            $value = null;
            if (!$secret) {
                $value = $db['value'] ?? $env ?? ($def['default'] ?? null);
            }
            $out[] = [
                'key' => $key,
                'group' => $def['group'],
                'groupLabel' => Translator::render(SettingsRegistry::GROUPS[$def['group']] ?? $def['group']),
                'type' => $def['type'],
                'label' => Translator::render($def['label']),
                'help' => isset($def['help']) ? Translator::render($def['help']) : null,
                'options' => $def['options'] ?? null,
                'min' => $def['min'] ?? null,
                'max' => $def['max'] ?? null,
                'default' => $secret ? null : ($def['default'] ?? null),
                'secret' => $secret,
                'value' => $value,
                'isSet' => $secret ? ($db !== null || $env !== null) : $value !== null,
                'source' => $source,
                'updatedAt' => $db['updatedAt'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Änderungen übernehmen: Wert (string/int/bool) setzt, null entfernt den Wert der Verwaltung (dann gilt
     * polder.env bzw. der Standard). Unbekannte Schlüssel und ungültige Werte → 422 mit fields.
     *
     * @param array<string, mixed> $changes
     * @return list<string> geänderte Schlüssel
     */
    public function update(array $changes, int $byUser): array
    {
        $defs = SettingsRegistry::all();
        $errors = [];
        $normalized = [];
        foreach ($changes as $key => $raw) {
            $key = (string) $key;
            if (!isset($defs[$key])) {
                $errors[$key] = 'err.unknown_setting';
                continue;
            }
            if ($raw === null) {
                $normalized[$key] = null;
                continue;
            }
            $err = null;
            $v = self::normalize($defs[$key], $raw, $err);
            if ($err !== null) {
                $errors[$key] = $err;
                continue;
            }
            $normalized[$key] = $v;
        }
        if ($errors === []) {
            $errors = $this->ldapProblems($normalized);
        }
        if ($errors !== []) {
            throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => $errors]);
        }
        $before = $this->settings->meta();
        $changed = [];
        $this->db->transaction(function () use ($normalized, $before, $byUser, &$changed): void {
            foreach ($normalized as $key => $v) {
                $secret = SettingsRegistry::isSecret($key);
                if ($v === null) {
                    if ($this->settings->delete($key)) {
                        $changed[$key] = $secret ? ['cleared' => true] : ['old' => $before[$key]['value'] ?? null, 'new' => null];
                    }
                    continue;
                }
                if ($secret) {
                    $this->settings->setSecret($key, $v, $byUser);
                    $changed[$key] = ['replaced' => true];
                } elseif (($before[$key]['value'] ?? null) !== $v) {
                    $this->settings->set($key, $v, $byUser);
                    $changed[$key] = ['old' => $before[$key]['value'] ?? null, 'new' => $v];
                }
            }
            if ($changed !== []) {
                $this->db->exec(
                    "INSERT INTO audit_log (user_id, event, details) VALUES (?, 'settings_changed', ?::jsonb)",
                    [$byUser, ['settings' => $changed]],
                );
            }
        });
        return array_keys($changed);
    }

    /**
     * Zusammenhänge der LDAP-Einstellungen: Rollen und Organisationen der Gruppen-Zuordnung müssen existieren; wird
     * die Anmeldung eingeschaltet (oder bleibt sie an), müssen die Einstellungen als Ganzes brauchbar sein
     * (u. a. keine unverschlüsselte Verbindung ohne ausdrückliche Bestätigung).
     *
     * @param array<string, string|null> $normalized
     * @return array<string, string>
     */
    private function ldapProblems(array $normalized): array
    {
        $touched = array_filter(array_keys($normalized), static fn (string $k): bool => str_starts_with($k, 'LDAP_'));
        if ($touched === []) {
            return [];
        }
        $errors = [];
        if (isset($normalized['LDAP_GROUP_MAP'])) {
            foreach (GroupMap::parse($normalized['LDAP_GROUP_MAP']) as $i => $r) {
                if ($r['role'] !== null && $this->db->value('SELECT 1 FROM roles WHERE key = ?', [$r['role']]) === null) {
                    $errors['LDAP_GROUP_MAP'] = Translator::m('err.mapping_role_missing', ['n' => $i + 1, 'role' => $r['role']]);
                    break;
                }
                if ($r['org'] !== null && $this->db->value('SELECT 1 FROM orgs WHERE id = ?', [$r['org']]) === null) {
                    $errors['LDAP_GROUP_MAP'] = Translator::m('err.mapping_org_missing', ['n' => $i + 1, 'org' => $r['org']]);
                    break;
                }
            }
        }
        $values = [];
        foreach (SettingsRegistry::keys() as $key) {
            if (!str_starts_with($key, 'LDAP_')) {
                continue;
            }
            $v = array_key_exists($key, $normalized) ? $normalized[$key] : $this->config->get($key);
            if ($v !== null) {
                $values[$key] = $v;
            }
        }
        $effective = LdapSettings::fromConfig(Config::fromArray($values));
        if ($effective->enabled && ($p = $effective->problems()) !== []) {
            $errors['LDAP_ENABLED'] = implode(' · ', $p);
        }
        return $errors;
    }

    /** @param array<string, mixed> $def */
    private static function normalize(array $def, mixed $raw, ?string &$err): string
    {
        $type = (string) $def['type'];
        if ($type === 'bool') {
            if (!is_bool($raw) && !in_array($raw, [0, 1, '0', '1'], true)) {
                $err = 'err.true_or_false_expected';
                return '';
            }
            return ($raw === true || $raw === 1 || $raw === '1') ? '1' : '0';
        }
        if ($type === 'int') {
            if (!is_int($raw) && !(is_string($raw) && preg_match('/^-?\d{1,9}$/', $raw))) {
                $err = 'err.whole_number_expected';
                return '';
            }
            $n = (int) $raw;
            if ((isset($def['min']) && $n < $def['min']) || (isset($def['max']) && $n > $def['max'])) {
                $err = Translator::m('err.allowed_range', ['min' => $def['min'] ?? '…', 'max' => $def['max'] ?? '…']);
                return '';
            }
            return (string) $n;
        }
        if ($type === 'groupmap' && is_array($raw)) {
            $g = GroupMap::normalize($raw);
            if ($g['error'] !== null) {
                $err = $g['error'];
                return '';
            }
            $raw = json_encode($g['rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        }
        if ($type === 'multi' && is_array($raw) && array_is_list($raw) && array_filter($raw, 'is_string') === $raw) {
            $raw = implode(',', $raw);
        }
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            $err = 'err.text_expected';
            return '';
        }
        $v = trim($raw);
        if (!in_array($type, ['json-secret', 'pem', 'groupmap'], true) && preg_match('/\p{Cc}/u', $v) === 1) {
            $err = 'err.no_control_characters';
            return '';
        }
        $maxLen = match ($type) {
            'json-secret' => 65536,
            'groupmap' => 60000,
            'pem' => 20000,
            default => 4000,
        };
        if ($v === '' || strlen($v) > $maxLen) {
            $err = Translator::m('err.not_empty_send_null_max_kb', ['kb' => intdiv($maxLen, 1000)]);
            return '';
        }
        if (isset($def['max']) && $type === 'text' && mb_strlen($v) > $def['max']) {
            $err = Translator::m('err.max_characters', ['max' => $def['max']]);
            return '';
        }
        switch ($type) {
            case 'url':
                $p = parse_url($v);
                if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['query']) || isset($p['fragment'])) {
                    $err = 'err.https_address_without_user_query_and_fragment_ex';
                    return '';
                }
                return rtrim($v, '/');
            case 'email':
                if (filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
                    $err = 'err.email_address_expected';
                }
                return $v;
            case 'emails':
                $list = array_values(array_filter(array_map('trim', explode(',', $v)), fn (string $s): bool => $s !== ''));
                foreach ($list as $a) {
                    if (filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
                        $err = Translator::m('err.not_an_email_address', ['value' => $a]);
                        return '';
                    }
                }
                return implode(',', $list);
            case 'list':
                return implode(',', array_values(array_filter(array_map('trim', explode(',', $v)), fn (string $s): bool => $s !== '')));
            case 'multi':
                $given = array_values(array_unique(array_filter(array_map(fn (string $x): string => strtolower(trim($x)), explode(',', $v)), fn (string $x): bool => $x !== '')));
                $unknown = array_diff($given, $def['options'] ?? []);
                if ($unknown !== []) {
                    $err = Translator::m('err.unknown_allowed', ['unknown' => implode(', ', $unknown), 'allowed' => implode(', ', $def['options'] ?? [])]);
                    return '';
                }
                if ($given === []) {
                    $err = 'err.at_least_one_entry';
                    return '';
                }
                return implode(',', array_values(array_filter($def['options'] ?? [], fn (string $o): bool => in_array($o, $given, true))));
            case 'enum':
                if (!in_array($v, $def['options'] ?? [], true)) {
                    $err = Translator::m('err.allowed', ['values' => implode(', ', $def['options'] ?? [])]);
                }
                return $v;
            case 'uris':
                $list = array_values(array_filter(array_map('trim', explode(',', $v)), static fn (string $x): bool => $x !== ''));
                foreach ($list as $u) {
                    if (!LdapSettings::validUri($u)) {
                        $err = Translator::m('err.invalid_ldap_address', ['value' => $u]);
                        return '';
                    }
                }
                if ($list === []) {
                    $err = 'err.at_least_one_address';
                    return '';
                }
                return implode(',', $list);
            case 'dn':
                if (!str_contains($v, '=')) {
                    $err = 'err.dn_expected_e_g_ou_people_dc_example_dc_org';
                }
                return $v;
            case 'attr':
                if (preg_match('/^[A-Za-z][A-Za-z0-9;-]{0,63}$/', $v) !== 1) {
                    $err = 'err.attribute_name_expected_e_g_uid';
                }
                return $v;
            case 'filter':
                $err = LdapFilter::problem($v, $def['required'] ?? [], $def['placeholders'] ?? []);
                return $v;
            case 'pem':
                $v = str_replace("\r\n", "\n", $v);
                if (preg_match('/\A(-----BEGIN CERTIFICATE-----\n[A-Za-z0-9+\/=\n]+\n-----END CERTIFICATE-----\n?)+\z/', $v) !== 1) {
                    $err = 'err.certificate_s_in_pem_format_expected_begin_certi';
                }
                return $v;
            case 'groupmap':
                $g = GroupMap::normalize(json_decode($v, true));
                if ($g['error'] !== null) {
                    $err = $g['error'];
                    return '';
                }
                return json_encode($g['rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
            case 'secret':
                return $v;
            case 'json-secret':
                $j = json_decode($v, true);
                if (!is_array($j) || !isset($j['client_email'], $j['private_key'])) {
                    $err = 'err.service_account_json_expected_with_client_email';
                }
                return $v;
        }
        return $v;
    }
}
