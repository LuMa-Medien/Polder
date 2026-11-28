<?php

declare(strict_types=1);

namespace Polder\Modules;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Setup\InstanceSettings;

/**
 * Wählbare Module der Instanz (docs/API.md „Module“): backup, dashboard, photos, drive.
 *
 * „Geräte“ (Kopplung, Geräteliste) ist die gemeinsame Basis und aktiv, sobald backup oder dashboard aktiv ist.
 * Die Auswahl steht als kommagetrennte Liste in den verwalteten Einstellungen (Schlüssel MODULES, Datenbank vor
 * polder.env). Ohne Eintrag sind alle Module aktiv (Standard und Verhalten vor Einführung der Module).
 *
 * Abschalten blendet ein Modul aus und sperrt seine API-Routen (404 module_disabled), pausiert Scheduler und
 * Worker-Jobs des Moduls – Daten, Jobs in der Warteschlange und Einstellungen bleiben unverändert erhalten.
 * Gelesen wird bei jedem Aufruf aus der Datenbank (eine Zeile): Änderungen wirken sofort, auch in langlaufenden
 * Workern, ohne Zwischenspeicher.
 */
final class Modules
{
    public const SETTING = 'MODULES';
    public const START_PAGE = 'START_PAGE';

    public const BACKUP = 'backup';
    public const DASHBOARD = 'dashboard';
    public const PHOTOS = 'photos';
    public const DRIVE = 'drive';
    /** Basis, kein wählbares Modul: aktiv, wenn backup oder dashboard aktiv ist. */
    public const DEVICES = 'devices';

    /** @var array<string, array{label: string, description: string}> */
    public const CATALOG = [
        self::BACKUP => ['label' => 'Backups', 'description' => 'Geräte und Server per Agent sichern (restic), Sicherungen durchsuchen und wiederherstellen.'],
        self::DASHBOARD => ['label' => 'Dashboard', 'description' => 'Auslastung und Betriebsdetails von Servern und Geräten, Display-Links.'],
        self::PHOTOS => ['label' => 'Fotos', 'description' => 'Foto-Backup mit der Android-App und Galerie (Alben, Videos, Archiv).'],
        self::DRIVE => ['label' => 'Drive', 'description' => 'Dateien, Desktop-Synchronisierung, Freigaben und Workspaces.'],
    ];

    /**
     * Bereiche der Oberfläche, aus denen die Startseite gewählt wird: Bereich => Module, von denen mindestens eines
     * aktiv sein muss. Die Reihenfolge ist die der Navigation.
     *
     * @var array<string, list<string>>
     */
    public const AREAS = [
        'devices' => [self::BACKUP, self::DASHBOARD],
        'backups' => [self::BACKUP],
        'dashboard' => [self::DASHBOARD],
        'photos' => [self::PHOTOS],
        'drive' => [self::DRIVE],
    ];

    /**
     * Jobtyp => Module, von denen mindestens eines aktiv sein muss. Jobtypen ohne Eintrag (Speicher, Wartung,
     * Überwachung) laufen immer: Sie halten Uploads und die Integrität der Daten in Ordnung. Dieselben Namen
     * gelten für die geplanten Aufgaben des Schedulers.
     *
     * @var array<string, list<string>>
     */
    public const JOBS = [
        'backup.refresh' => [self::BACKUP],
        'backup.prune' => [self::BACKUP],
        'backup.check' => [self::BACKUP],
        'backup.delete_repo' => [self::BACKUP],
        'backup.password_change' => [self::BACKUP],
        'backup.tree_cache' => [self::BACKUP],
        'backup.schedule' => [self::BACKUP],
        'metrics.rollup' => [self::DASHBOARD],
        'domains.check' => [self::DASHBOARD],
        'media.extract' => [self::PHOTOS],
        'preview.ensure' => [self::PHOTOS],
        'packs.build' => [self::PHOTOS],
        'packs.compact' => [self::PHOTOS],
        'previews.cleanup' => [self::PHOTOS],
        'trash.empty' => [self::PHOTOS],
        'trash.purge' => [self::PHOTOS],
        'files.cleanup' => [self::DRIVE],
        'files.trash_empty' => [self::DRIVE],
        'files.preview' => [self::DRIVE],
        'files.preview_backfill' => [self::DRIVE],
        'files.lrv_backfill' => [self::DRIVE],
        'workspace.notify' => [self::DRIVE],
        'import.run' => [self::PHOTOS, self::DRIVE],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly InstanceSettings $settings,
        private readonly Config $config,
    ) {
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::CATALOG);
    }

    /**
     * Aktive Module in der Reihenfolge des Katalogs.
     *
     * @return list<string>
     */
    public function enabled(): array
    {
        $raw = $this->settings->get(self::SETTING) ?? $this->config->envValue(self::SETTING);
        if ($raw === null) {
            return self::ids();
        }
        $want = self::parse($raw);
        return $want === [] ? self::ids() : $want;
    }

    /**
     * Kommagetrennte Liste → bekannte Module in Katalogreihenfolge (unbekannte Namen entfallen).
     *
     * @return list<string>
     */
    public static function parse(string $raw): array
    {
        $given = array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $raw));
        return array_values(array_filter(self::ids(), static fn (string $id): bool => in_array($id, $given, true)));
    }

    public function isEnabled(string $module): bool
    {
        return $this->anyEnabled($module);
    }

    /** Mindestens eines der Module aktiv? Die Basis „devices“ gilt als aktiv, wenn backup oder dashboard aktiv ist. */
    public function anyEnabled(string ...$modules): bool
    {
        $on = $this->enabled();
        foreach ($modules as $m) {
            if ($m === self::DEVICES) {
                if (in_array(self::BACKUP, $on, true) || in_array(self::DASHBOARD, $on, true)) {
                    return true;
                }
            } elseif (in_array($m, $on, true)) {
                return true;
            }
        }
        return false;
    }

    /** @throws ApiException 404 module_disabled */
    public function require(string ...$modules): void
    {
        if (!$this->anyEnabled(...$modules)) {
            throw self::disabled($modules[0] ?? '');
        }
    }

    public static function disabled(string $module): ApiException
    {
        return new ApiException(404, 'module_disabled', 'err.this_area_is_not_enabled_on_this_server', ['module' => $module]);
    }

    /** Läuft der Job (bzw. die geplante Aufgabe) mit der aktuellen Modulauswahl? */
    public function jobAllowed(string $type): bool
    {
        $need = self::JOBS[$type] ?? null;
        return $need === null || $this->anyEnabled(...$need);
    }

    /**
     * Jobtypen, die wegen abgeschalteter Module nicht angenommen werden.
     *
     * @return list<string>
     */
    public function blockedJobTypes(): array
    {
        $on = $this->enabled();
        if (count($on) === count(self::CATALOG)) {
            return [];
        }
        $out = [];
        foreach (self::JOBS as $type => $need) {
            if (array_intersect($need, $on) === []) {
                $out[] = $type;
            }
        }
        return $out;
    }

    /**
     * Welche Module braucht der Pfad einer API-Anfrage (ohne Basispfad /api/v1)? null = immer erreichbar
     * (Anmeldung, Konto, Verwaltung, Speicher, Clients). Mehrere Module: eines davon genügt.
     *
     * @return list<string>|null
     */
    public static function modulesForPath(string $path): ?array
    {
        $p = '/' . trim($path, '/');
        $rules = [
            // Geräte-Backups (internal/restic-auth prüft das Modul selbst: nginx erwartet 401/403)
            '#^/(backup(/|$)|agent/(repo|runs|databases)(/|$))#' => [self::BACKUP],
            '#^/devices/(?!self/|pair)[^/]+/(snapshots|versions|browse|databases|database-dumps|runs|confirm-backup)(/|$)#' => [self::BACKUP],
            // Dashboard
            '#^/(dashboard|display)(/|$)#' => [self::DASHBOARD],
            '#^/devices/(?!self/|pair)[^/]+/ops(/|$)#' => [self::DASHBOARD],
            // 360°-Abspielversionen, die PCs für Fotos und Dateien erzeugen
            '#^/devices/self/proxy-jobs(/|$)#' => [self::PHOTOS, self::DRIVE],
            // Geräte (Basis)
            '#^/(devices|agent)(/|$)#' => [self::DEVICES],
            // Fotos
            '#^/(media|trash|uploads|packs|albums|people|sync|source-rules)(/|$)#' => [self::PHOTOS],
            // Drive
            '#^/(files|invitations|workspaces|workspace-links|public/workspace)(/|$)#' => [self::DRIVE],
        ];
        foreach ($rules as $re => $mods) {
            if (preg_match($re, $p) === 1) {
                return $mods;
            }
        }
        return null;
    }

    // --- Startseite -------------------------------------------------------------------------------------

    /**
     * Bereiche, die mit der aktuellen Modulauswahl sichtbar sind.
     *
     * @return list<string>
     */
    public function activeAreas(): array
    {
        $out = [];
        foreach (self::AREAS as $area => $need) {
            if ($this->anyEnabled(...$need)) {
                $out[] = $area;
            }
        }
        return $out;
    }

    /** Standard-Startseite des Administrators (nur wenn sie noch aktiv ist), sonst der erste aktive Bereich. */
    public function defaultStartPage(): string
    {
        $active = $this->activeAreas();
        $set = $this->settings->get(self::START_PAGE) ?? $this->config->envValue(self::START_PAGE);
        if ($set !== null && in_array($set, $active, true)) {
            return $set;
        }
        return $active[0] ?? 'devices';
    }

    /**
     * Wirksame Startseite eines Kontos: eigene Wahl (wenn das Konto das Recht startpage.choose hat und der Bereich noch
     * aktiv ist), sonst Standard des Administrators, sonst erster aktiver Bereich.
     */
    public function startPageFor(?string $own, bool $mayChoose): string
    {
        if ($own !== null && $mayChoose && in_array($own, $this->activeAreas(), true)) {
            return $own;
        }
        return $this->defaultStartPage();
    }

    /** @return array<string, bool> Modul => Daten vorhanden (für Übernahme und Verwaltung) */
    public function hasData(): array
    {
        $exists = fn (string $sql): bool => filter_var($this->db->value("SELECT EXISTS ($sql)"), FILTER_VALIDATE_BOOLEAN);
        return [
            self::BACKUP => $exists('SELECT 1 FROM backup_repos') || $exists('SELECT 1 FROM backup_runs'),
            self::DASHBOARD => $exists('SELECT 1 FROM device_metrics_latest') || $exists('SELECT 1 FROM device_ops_latest')
                || $exists('SELECT 1 FROM dashboard_displays'),
            self::PHOTOS => $exists('SELECT 1 FROM media'),
            self::DRIVE => $exists('SELECT 1 FROM file_nodes'),
        ];
    }

    /**
     * Beschreibung für Verwaltung und Einrichtung.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $on = $this->enabled();
        $data = $this->hasData();
        $mods = [];
        foreach (self::CATALOG as $id => $m) {
            $mods[] = ['id' => $id, 'label' => $m['label'], 'description' => $m['description'], 'enabled' => in_array($id, $on, true), 'hasData' => $data[$id] ?? false];
        }
        return [
            'modules' => $mods,
            'enabled' => $on,
            'areas' => $this->activeAreas(),
            'startPage' => $this->defaultStartPage(),
        ];
    }

    /**
     * Vorschlag für Einrichtung/Übernahme: bisher gewählte Module, sonst die mit Daten, sonst (neue Instanz) alle.
     *
     * @return list<string>
     */
    public function suggested(): array
    {
        if ($this->settings->get(self::SETTING) !== null || $this->config->envValue(self::SETTING) !== null) {
            return $this->enabled();
        }
        $data = array_keys(array_filter($this->hasData()));
        return $data === [] ? self::ids() : array_values(array_filter(self::ids(), static fn (string $m): bool => in_array($m, $data, true)));
    }
}
