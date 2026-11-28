<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\I18n\Translator;
use Polder\Crypto\Uuid;

/**
 * Geräte-Einstellungen (devices.settings, Konzept 5.3): Standardwerte, strenge Prüfung, eingebaute Ausschlüsse.
 * Fehler werden je Feld gesammelt ("settings.retention.dailyDays" => Meldung) und als 422 gemeldet.
 * Alle Felder sind Pflicht außer excludePaths (Ordnerauswahl im Web, kam später dazu; Standard []),
 * databases (Datenbank-Dumps, siehe DatabaseSettings; ersetzt das frühere databaseDumps, das weiter angenommen wird) und
 * proxyJobs (360°-Abspielversionen auf PCs erzeugen, Polder\Playback\ProxyJobs; Standard aus).
 */
final class DeviceSettings
{
    public const KEYS = [
        'paused', 'intervalHours', 'window', 'uploadLimitKBps', 'downloadLimitKBps', 'onlyOnAC', 'scope',
        'includePaths', 'excludePatterns', 'excludePaths', 'excludeLargerThanMB', 'databases', 'retention', 'syncFolders',
        'proxyJobs',
    ];
    public const PROXY_JOB_KEYS = ['enabled', 'window', 'onlyOnAC'];
    /** Früheres Feld (bool), wird als databases.enabled angenommen, aber nicht mehr geliefert. */
    public const LEGACY_KEYS = ['databaseDumps'];
    public const RETENTION_KEYS = ['keepWithinDays', 'dailyDays', 'weeklyDays', 'monthlyDays'];
    private const MAX_LIMIT_KBPS = 10_000_000;
    private const MAX_PATHS = 100;
    private const MAX_EXCLUDE_PATHS = 500;
    private const MAX_PATTERNS = 200;
    private const MAX_SYNC_FOLDERS = 50;
    private const MAX_PATH_LENGTH = 4096;
    /**
     * Server synchronisieren keine Ordner: polder-agent läuft als root und schreibt beim Sync heruntergeladene Dateien
     * in localPath – ein gestohlenes Agent-Token bzw. eine fremde Web-Sitzung könnte sonst z. B. nach /etc/cron.d
     * schreiben lassen. (Im Web gibt es Sync-Ordner ohnehin nur bei PCs.)
     */
    public const NO_SYNC_ON_SERVERS = 'err.servers_have_no_sync_folders';
    /**
     * Sync-Ordner legt nur das Gerät selbst an (lokale Freigabe im Agent, Agent-Token). Mit einer Web-/App-Sitzung lassen
     * sie sich nur pausieren oder entfernen: ein Paar aus dem Web (bzw. von einer gestohlenen Sitzung) würde der Agent
     * ohnehin ignorieren – der Server lehnt es deshalb gleich ab.
     */
    public const SYNC_ONLY_ON_DEVICE = 'Sync-Ordner werden am Gerät (Desktop-App „Polder“) angelegt; hier lassen sie sich nur pausieren oder entfernen';

    /** @var array<string, string> */
    private array $errors = [];

    private function __construct(private readonly string $prefix)
    {
    }

    /** @return array<string, mixed> */
    public static function defaults(string $kind): array
    {
        return [
            'paused' => false,
            'intervalHours' => 24,
            'window' => null,
            'uploadLimitKBps' => 0,
            'downloadLimitKBps' => 0,
            'onlyOnAC' => false,
            'scope' => 'computer',
            'includePaths' => [],
            'excludePatterns' => [],
            'excludePaths' => [],
            'excludeLargerThanMB' => 0,
            'databases' => DatabaseSettings::defaults($kind),
            'retention' => ['keepWithinDays' => 14, 'dailyDays' => 90, 'weeklyDays' => 365, 'monthlyDays' => 1825],
            'syncFolders' => [],
            'proxyJobs' => self::proxyJobDefaults(),
        ];
    }

    /**
     * 360°-Abspielversionen erzeugen (nur PCs): aus, nachts, nur am Netzteil. Zeitfenster und Netzteil beachtet der
     * Agent; der Server vergibt Jobs nur bei enabled.
     *
     * @return array{enabled: bool, window: array{from: string, to: string}|null, onlyOnAC: bool}
     */
    public static function proxyJobDefaults(): array
    {
        return ['enabled' => false, 'window' => ['from' => '22:00', 'to' => '07:00'], 'onlyOnAC' => true];
    }

    /**
     * Prüft vollständige Einstellungen (alle Felder Pflicht, keine unbekannten Felder).
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, string>} [Einstellungen oder null, Fehler]
     */
    public static function validate(mixed $raw, string $prefix = 'settings'): array
    {
        $v = new self($prefix);
        $out = $v->settings($raw);
        return [$v->errors === [] ? $out : null, $v->errors];
    }

    /**
     * Nur settings.syncFolders prüfen (Agent-Token: die Desktop-Oberfläche legt Sync-Paare an).
     *
     * @return array{0: list<array<string, mixed>>|null, 1: array<string, string>}
     */
    public static function validateSyncFolders(mixed $raw, string $prefix = 'settings.syncFolders'): array
    {
        $v = new self('');
        $out = $v->syncFolders($raw, $prefix);
        return [$v->errors === [] ? $out : null, $v->errors];
    }

    /**
     * Sync-Ordner-Änderung mit einer Web-/App-Sitzung prüfen: erlaubt sind nur bestehende Paare (gleiche ID, gleicher
     * lokaler Ordner, gleicher Zielordner), „paused“ darf sich ändern, Paare dürfen fehlen (entfernt). Fehlertext oder null.
     *
     * @param array<mixed> $old gespeicherte syncFolders
     * @param array<mixed> $new neue (geprüfte) syncFolders
     */
    public static function syncFolderChangeError(array $old, array $new): ?string
    {
        $known = [];
        foreach ($old as $f) {
            if (is_array($f) && is_string($f['id'] ?? null)) {
                $known[strtolower($f['id'])] = $f;
            }
        }
        foreach ($new as $f) {
            $id = is_array($f) && is_string($f['id'] ?? null) ? strtolower($f['id']) : '';
            $was = $known[$id] ?? null;
            if ($was === null || ($was['localPath'] ?? null) !== ($f['localPath'] ?? null)
                || strtolower((string) ($was['remoteFolderId'] ?? '')) !== strtolower((string) ($f['remoteFolderId'] ?? ''))) {
                return self::SYNC_ONLY_ON_DEVICE;
            }
        }
        return null;
    }

    /**
     * Wird die Aufbewahrung verkürzt (mindestens ein Wert kleiner als bisher)? Dann verlangt der Server die Freischaltung
     * mit dem Backup-Passwort: eine gestohlene Sitzung soll alte Stände nicht über „prune“ löschen lassen können.
     *
     * @param array<mixed> $old
     * @param array<mixed> $new
     */
    public static function retentionShortened(array $old, array $new): bool
    {
        foreach (self::RETENTION_KEYS as $k) {
            if (is_int($new[$k] ?? null) && is_int($old[$k] ?? null) && $new[$k] < $old[$k]) {
                return true;
            }
        }
        return false;
    }

    /**
     * Gespeicherte Einstellungen lesen; fehlende Felder (ältere Stände) mit Standardwerten ergänzen.
     *
     * @return array<string, mixed>
     */
    public static function fromStored(mixed $stored, string $kind): array
    {
        $data = is_string($stored) ? json_decode($stored, true) : $stored;
        $defaults = self::defaults($kind);
        if (!is_array($data)) {
            return $defaults;
        }
        $out = [];
        foreach ($defaults as $k => $d) {
            $out[$k] = array_key_exists($k, $data) ? $data[$k] : $d;
        }
        $out['databases'] = DatabaseSettings::fromStored($data, $kind);
        // jsonb sortiert Schlüssel um: wieder in die dokumentierte Reihenfolge bringen
        if (is_array($out['retention'])) {
            $r = [];
            foreach (self::RETENTION_KEYS as $k) {
                $r[$k] = $out['retention'][$k] ?? $defaults['retention'][$k];
            }
            $out['retention'] = $r;
        }
        if (is_array($out['window'])) {
            $out['window'] = ['from' => $out['window']['from'] ?? null, 'to' => $out['window']['to'] ?? null];
        }
        $out['proxyJobs'] = self::proxyJobsFromStored($out['proxyJobs']);
        if ($kind === 'server') {
            $out['syncFolders'] = []; // siehe NO_SYNC_ON_SERVERS (auch für früher gespeicherte)
        } elseif (is_array($out['syncFolders'])) {
            $out['syncFolders'] = array_values(array_map(fn (mixed $f): mixed => is_array($f) ? [
                'id' => $f['id'] ?? null, 'localPath' => $f['localPath'] ?? null,
                'remoteFolderId' => $f['remoteFolderId'] ?? null, 'paused' => $f['paused'] ?? false,
            ] : $f, $out['syncFolders']));
        }
        return $out;
    }

    /**
     * Gespeicherte proxyJobs in die dokumentierte Form bringen (fehlende/ungültige Teile → Standard).
     *
     * @return array{enabled: bool, window: array{from: string, to: string}|null, onlyOnAC: bool}
     */
    private static function proxyJobsFromStored(mixed $p): array
    {
        $d = self::proxyJobDefaults();
        if (!is_array($p)) {
            return $d;
        }
        $w = array_key_exists('window', $p) ? $p['window'] : $d['window'];
        return [
            'enabled' => is_bool($p['enabled'] ?? null) ? $p['enabled'] : $d['enabled'],
            'window' => is_array($w) && is_string($w['from'] ?? null) && is_string($w['to'] ?? null)
                ? ['from' => $w['from'], 'to' => $w['to']] : ($w === null ? null : $d['window']),
            'onlyOnAC' => is_bool($p['onlyOnAC'] ?? null) ? $p['onlyOnAC'] : $d['onlyOnAC'],
        ];
    }

    /**
     * Eingebaute Ausschlüsse je Plattform („keine Systemdateien“, Konzept 5.4) als restic-Muster.
     *
     * @return array<string, list<string>>
     */
    public static function builtinExcludes(): array
    {
        $common = ['*.tmp', '~$*', '.DS_Store', 'Thumbs.db'];
        return [
            'windows' => array_merge([
                'C:\\Windows', 'C:\\Program Files', 'C:\\Program Files (x86)', 'C:\\ProgramData\\Microsoft',
                '*\\$Recycle.Bin', '*\\System Volume Information', '*\\pagefile.sys', '*\\hiberfil.sys', '*\\swapfile.sys',
                'C:\\Recovery', 'C:\\$WinREAgent', 'C:\\Windows.old',
                'C:\\Users\\*\\AppData\\Local\\Temp', 'C:\\Users\\*\\AppData\\Local\\Microsoft\\Windows\\INetCache',
                'C:\\Users\\*\\AppData\\Local\\Google\\Chrome\\User Data\\*\\Cache',
                'C:\\Users\\*\\AppData\\Local\\Google\\Chrome\\User Data\\*\\Code Cache',
                'C:\\Users\\*\\AppData\\Local\\Microsoft\\Edge\\User Data\\*\\Cache',
                'C:\\Users\\*\\AppData\\Local\\Microsoft\\Edge\\User Data\\*\\Code Cache',
                'C:\\Users\\*\\AppData\\Local\\Mozilla\\Firefox\\Profiles\\*\\cache2',
            ], $common),
            'macos' => array_merge([
                '/System', '/Library/Caches', '/Users/*/Library/Caches', '/Users/*/.Trash', '/private/var/vm', '/private/tmp',
                '.Spotlight-V100', '.fseventsd', '.DocumentRevisions-V100', '/Volumes/*/Backups.backupdb',
                '/Volumes/com.apple.TimeMachine.localsnapshots',
            ], $common),
            'linux' => array_merge([
                '/proc', '/sys', '/dev', '/run', '/tmp', '/var/tmp', '/var/cache', '/var/lib/apt/lists',
                '/var/lib/docker/overlay2', '/lost+found', '/swapfile', '/mnt', '/media',
                '/usr/*', '!/usr/local', '/bin', '/sbin', '/lib*', '/boot', '/snap',
                '/var/lib/postgresql', '/var/lib/mysql',
            ], $common),
        ];
    }

    /** @return array<string, mixed>|null */
    private function settings(mixed $raw): ?array
    {
        if (!self::isObject($raw)) {
            $this->errors[$this->prefix] = 'err.object_expected';
            return null;
        }
        foreach (array_keys($raw) as $k) {
            if (!in_array($k, self::KEYS, true) && !in_array($k, self::LEGACY_KEYS, true)) {
                $this->errors[$this->key((string) $k)] = 'err.unknown_field';
            }
        }
        $out = [
            'paused' => $this->bool($raw, 'paused'),
            'intervalHours' => $this->int($raw, 'intervalHours', 1, 168),
            'window' => $this->window($raw),
            'uploadLimitKBps' => $this->int($raw, 'uploadLimitKBps', 0, self::MAX_LIMIT_KBPS),
            'downloadLimitKBps' => $this->int($raw, 'downloadLimitKBps', 0, self::MAX_LIMIT_KBPS),
            'onlyOnAC' => $this->bool($raw, 'onlyOnAC'),
            'scope' => $this->enum($raw, 'scope', ['computer', 'folders']),
            'includePaths' => $this->pathList($raw, 'includePaths'),
            'excludePatterns' => $this->patternList($raw, 'excludePatterns'),
            'excludePaths' => array_key_exists('excludePaths', $raw) ? $this->pathList($raw, 'excludePaths', self::MAX_EXCLUDE_PATHS) : [],
            'excludeLargerThanMB' => $this->int($raw, 'excludeLargerThanMB', 0, 10_000_000),
            'databases' => $this->databases($raw),
            'retention' => $this->retention($raw),
            'syncFolders' => array_key_exists('syncFolders', $raw)
                ? $this->syncFolders($raw['syncFolders'], $this->key('syncFolders'))
                : $this->missing('syncFolders'),
            // optional: ohne das Feld übernimmt DeviceController den gespeicherten Stand
            'proxyJobs' => array_key_exists('proxyJobs', $raw) ? $this->proxyJobs($raw['proxyJobs']) : self::proxyJobDefaults(),
        ];
        if ($out['scope'] === 'folders' && $out['includePaths'] === []) {
            $this->errors[$this->key('includePaths')] = 'err.at_least_one_path_with_scope_folders';
        }
        return $out;
    }

    /**
     * settings.databases prüfen. Fehlt es, gilt databaseDumps (früher) als enabled – sonst der Standard; den
     * gespeicherten Stand (Regeln) übernimmt dann DeviceController (wie bei excludePaths).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    private function databases(array $raw): ?array
    {
        if (array_key_exists('databaseDumps', $raw) && !is_bool($raw['databaseDumps'])) {
            $this->errors[$this->key('databaseDumps')] = 'err.true_false_expected';
        }
        if (array_key_exists('databases', $raw)) {
            return DatabaseSettings::validate($raw['databases'], $this->key('databases'), $this->errors);
        }
        return DatabaseSettings::fromLegacy(is_bool($raw['databaseDumps'] ?? null) ? $raw['databaseDumps'] : true);
    }

    /** @param array<string, mixed> $raw */
    private function bool(array $raw, string $k): ?bool
    {
        if (!array_key_exists($k, $raw)) {
            return $this->missing($k);
        }
        if (!is_bool($raw[$k])) {
            $this->errors[$this->key($k)] = 'err.true_false_expected';
            return null;
        }
        return $raw[$k];
    }

    /** @param array<string, mixed> $raw */
    private function int(array $raw, string $k, int $min, int $max, ?string $key = null): ?int
    {
        $key ??= $this->key($k);
        if (!array_key_exists($k, $raw)) {
            $this->errors[$key] = 'err.required';
            return null;
        }
        $v = $raw[$k];
        if (is_float($v) && floor($v) === $v && abs($v) < 9.0e15) {
            $v = (int) $v;
        }
        if (!is_int($v)) {
            $this->errors[$key] = 'err.integer_expected';
            return null;
        }
        if ($v < $min || $v > $max) {
            $this->errors[$key] = Translator::m('err.value_outside_range', ['min' => $min, 'max' => $max]);
            return null;
        }
        return $v;
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string> $allowed
     */
    private function enum(array $raw, string $k, array $allowed): ?string
    {
        if (!array_key_exists($k, $raw)) {
            return $this->missing($k);
        }
        if (!is_string($raw[$k]) || !in_array($raw[$k], $allowed, true)) {
            $this->errors[$this->key($k)] = Translator::m('err.allowed', ['values' => implode(', ', $allowed)]);
            return null;
        }
        return $raw[$k];
    }

    /**
     * settings.proxyJobs: { enabled, window: null|{from,to}, onlyOnAC } – alle Felder Pflicht, keine weiteren.
     *
     * @return array<string, mixed>|null
     */
    private function proxyJobs(mixed $p): ?array
    {
        $key = $this->key('proxyJobs');
        if (!self::isObject($p)) {
            $this->errors[$key] = 'err.object_expected';
            return null;
        }
        foreach (array_keys($p) as $k) {
            if (!in_array($k, self::PROXY_JOB_KEYS, true)) {
                $this->errors["$key.$k"] = 'err.unknown_field';
            }
        }
        $out = [];
        foreach (['enabled', 'onlyOnAC'] as $k) {
            if (!is_bool($p[$k] ?? null)) {
                $this->errors["$key.$k"] = array_key_exists($k, $p) ? 'err.true_false_expected' : 'err.required';
                continue;
            }
            $out[$k] = $p[$k];
        }
        $window = $this->window($p, $key . '.window');
        if (count($out) < 2 || (!array_key_exists('window', $p) || ($p['window'] !== null && $window === null))) {
            return null;
        }
        return ['enabled' => $out['enabled'], 'window' => $window, 'onlyOnAC' => $out['onlyOnAC']];
    }

    /**
     * @param array<string, mixed> $raw
     * @param string|null $key Fehlerschlüssel (Standard settings.window)
     * @return array{from: string, to: string}|null
     */
    private function window(array $raw, ?string $key = null): ?array
    {
        $key ??= $this->key('window');
        if (!array_key_exists('window', $raw)) {
            $this->errors[$key] = 'err.required';
            return null;
        }
        $w = $raw['window'];
        if ($w === null) {
            return null;
        }
        if (!self::isObject($w) || array_diff(array_keys($w), ['from', 'to']) !== []) {
            $this->errors[$key] = 'err.null_or_from_hh_mm_to_hh_mm_expected';
            return null;
        }
        $ok = true;
        foreach (['from', 'to'] as $f) {
            if (!isset($w[$f]) || !is_string($w[$f]) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $w[$f])) {
                $this->errors["$key.$f"] = 'err.time_hh_mm_expected';
                $ok = false;
            }
        }
        if (!$ok) {
            return null;
        }
        if ($w['from'] === $w['to']) {
            $this->errors[$key] = 'err.start_and_end_must_differ';
            return null;
        }
        return ['from' => $w['from'], 'to' => $w['to']];
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<string>
     */
    private function pathList(array $raw, string $k, int $max = self::MAX_PATHS): array
    {
        $list = $this->list($raw, $k, $max);
        $out = [];
        foreach ($list as $i => $p) {
            if (!is_string($p) || !self::isAbsolutePath($p)) {
                $this->errors[$this->key($k) . ".$i"] = 'err.absolute_path_expected';
                continue;
            }
            $out[] = $p;
        }
        return array_values(array_unique($out));
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<string>
     */
    private function patternList(array $raw, string $k): array
    {
        $list = $this->list($raw, $k, self::MAX_PATTERNS);
        $out = [];
        foreach ($list as $i => $p) {
            if (!is_string($p) || $p === '' || mb_strlen($p) > 1024 || !mb_check_encoding($p, 'UTF-8') || preg_match('/\p{Cc}/u', $p)) {
                $this->errors[$this->key($k) . ".$i"] = 'err.pattern_1_1024_characters_no_control_characters';
                continue;
            }
            $out[] = $p;
        }
        return array_values(array_unique($out));
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<mixed>
     */
    private function list(array $raw, string $k, int $max): array
    {
        if (!array_key_exists($k, $raw)) {
            $this->missing($k);
            return [];
        }
        $v = $raw[$k];
        if (!is_array($v) || !array_is_list($v)) {
            $this->errors[$this->key($k)] = 'err.list_expected';
            return [];
        }
        if (count($v) > $max) {
            $this->errors[$this->key($k)] = Translator::m('err.max_entries', ['max' => $max]);
            return [];
        }
        return $v;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, int>|null
     */
    private function retention(array $raw): ?array
    {
        if (!array_key_exists('retention', $raw)) {
            return $this->missing('retention');
        }
        $r = $raw['retention'];
        $key = $this->key('retention');
        if (!self::isObject($r)) {
            $this->errors[$key] = 'err.object_expected';
            return null;
        }
        foreach (array_keys($r) as $k) {
            if (!in_array($k, self::RETENTION_KEYS, true)) {
                $this->errors["$key.$k"] = 'err.unknown_field';
            }
        }
        $out = [
            // Mindestens ein Tag „alle Stände“: forget darf nie den gerade erstellten Snapshot verwerfen
            'keepWithinDays' => $this->int($r, 'keepWithinDays', 1, 3650, "$key.keepWithinDays"),
            'dailyDays' => $this->int($r, 'dailyDays', 0, 3650, "$key.dailyDays"),
            'weeklyDays' => $this->int($r, 'weeklyDays', 0, 3650, "$key.weeklyDays"),
            'monthlyDays' => $this->int($r, 'monthlyDays', 0, 36500, "$key.monthlyDays"),
        ];
        return in_array(null, $out, true) ? null : $out;
    }

    /** @return list<array<string, mixed>> */
    private function syncFolders(mixed $v, string $key): array
    {
        if (!is_array($v) || !array_is_list($v)) {
            $this->errors[$key] = 'err.list_expected';
            return [];
        }
        if (count($v) > self::MAX_SYNC_FOLDERS) {
            $this->errors[$key] = Translator::m('err.max_entries', ['max' => self::MAX_SYNC_FOLDERS]);
            return [];
        }
        $out = [];
        $ids = [];
        foreach ($v as $i => $f) {
            $k = "$key.$i";
            if (!self::isObject($f)) {
                $this->errors[$k] = 'err.object_expected';
                continue;
            }
            foreach (array_keys($f) as $extra) {
                if (!in_array($extra, ['id', 'localPath', 'remoteFolderId', 'paused'], true)) {
                    $this->errors["$k.$extra"] = 'err.unknown_field';
                }
            }
            $id = $f['id'] ?? null;
            $remote = $f['remoteFolderId'] ?? null;
            $local = $f['localPath'] ?? null;
            $paused = $f['paused'] ?? null;
            $ok = true;
            if (!is_string($id) || !Uuid::isValid($id)) {
                $this->errors["$k.id"] = 'err.uuid_expected';
                $ok = false;
            } elseif (isset($ids[strtolower($id)])) {
                $this->errors["$k.id"] = 'err.duplicate_id';
                $ok = false;
            }
            if (!is_string($remote) || !Uuid::isValid($remote)) {
                $this->errors["$k.remoteFolderId"] = 'err.uuid_expected';
                $ok = false;
            }
            if (!is_string($local) || !self::isAbsolutePath($local)) {
                $this->errors["$k.localPath"] = 'err.absolute_path_expected';
                $ok = false;
            }
            if (!is_bool($paused)) {
                $this->errors["$k.paused"] = 'err.true_false_expected';
                $ok = false;
            }
            if ($ok) {
                $ids[strtolower($id)] = true;
                $out[] = ['id' => strtolower($id), 'localPath' => $local, 'remoteFolderId' => strtolower($remote), 'paused' => $paused];
            }
        }
        return $out;
    }

    /** Absoluter Pfad: /…, C:\…, C:/… oder \\server\freigabe; ohne Steuerzeichen, höchstens 4096 Zeichen. */
    public static function isAbsolutePath(string $p): bool
    {
        if ($p === '' || mb_strlen($p) > self::MAX_PATH_LENGTH || !mb_check_encoding($p, 'UTF-8') || preg_match('/\p{Cc}/u', $p)) {
            return false;
        }
        return (bool) preg_match('#^(/|[A-Za-z]:[\\\\/]|\\\\\\\\[^\\\\]+\\\\)#', $p);
    }

    private function missing(string $k): null
    {
        $this->errors[$this->key($k)] = 'err.required';
        return null;
    }

    private function key(string $k): string
    {
        return $this->prefix === '' ? $k : $this->prefix . '.' . $k;
    }

    /** @phpstan-assert-if-true array<string, mixed> $v */
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }
}
