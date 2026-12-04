package api

import (
	"context"
	"errors"
	"net/http"
	"regexp"
	"strings"
	"time"
)

// User laut API.
type User struct {
	ID          int64  `json:"id"`
	Email       string `json:"email"`
	DisplayName string `json:"displayName"`
}

// Window ist das Zeitfenster für Backups in lokaler Zeit des Geräts.
type Window struct {
	From string `json:"from"` // "01:00"
	To   string `json:"to"`   // "06:00"
}

// Retention sind die Aufbewahrungsregeln (wertet nur der Server aus).
type Retention struct {
	KeepWithinDays int `json:"keepWithinDays"`
	DailyDays      int `json:"dailyDays"`
	WeeklyDays     int `json:"weeklyDays"`
	MonthlyDays    int `json:"monthlyDays"`
}

// SyncFolder ist ein Sync-Paar „lokaler Ordner ↔ Ordner in Dateien“.
type SyncFolder struct {
	ID             string `json:"id"`
	LocalPath      string `json:"localPath"`
	RemoteFolderID string `json:"remoteFolderId"`
	Paused         bool   `json:"paused"`
}

// Settings sind die Geräte-Einstellungen (Konzept 5.3, Feldnamen identisch).
type Settings struct {
	Paused            bool     `json:"paused"`
	IntervalHours     int      `json:"intervalHours"`
	Window            *Window  `json:"window"`
	UploadLimitKBps   int      `json:"uploadLimitKBps"`
	DownloadLimitKBps int      `json:"downloadLimitKBps"`
	OnlyOnAC          bool     `json:"onlyOnAC"`
	Scope             string   `json:"scope"`
	IncludePaths      []string `json:"includePaths"`
	ExcludePatterns   []string `json:"excludePatterns"`
	// ExcludePaths: Ordner aus der Ordnerauswahl im Web, die nie gesichert werden (samt Inhalt).
	ExcludePaths        []string `json:"excludePaths"`
	ExcludeLargerThanMB int      `json:"excludeLargerThanMB"`
	// Databases: Datenbank-Dumps (MySQL/MariaDB/PostgreSQL, docs/API.md „Datenbanken“). nil = ältere
	// Server ohne das Feld, dann gilt DatabaseDumps als Ein/Aus.
	Databases *DatabaseSettings `json:"databases,omitempty"`
	// DatabaseDumps ist das frühere Ein/Aus der Dumps (der Server liefert es noch für ältere Agents).
	DatabaseDumps bool         `json:"databaseDumps"`
	Retention     *Retention   `json:"retention,omitempty"`
	SyncFolders   []SyncFolder `json:"syncFolders"`
	// ProxyJobs: 360°-Abspielversionen auf diesem PC erzeugen (nil = ältere Server, gilt als aus).
	ProxyJobs *ProxyJobSettings `json:"proxyJobs,omitempty"`
}

// DatabaseSettings ist settings.databases: Dumps ein/aus, Standardmodus, Instanzen, Regeln.
type DatabaseSettings struct {
	Enabled     bool                        `json:"enabled"`
	DefaultMode string                      `json:"defaultMode"` // full | structure | skip
	Instances   map[string]DatabaseInstance `json:"instances"`
	Rules       []DatabaseRule              `json:"rules"`
}

// DatabaseInstance schaltet eine Instanz ab (ohne Eintrag: eingeschaltet).
type DatabaseInstance struct {
	Enabled bool `json:"enabled"`
}

// DatabaseRule gilt für eine Datenbank (Table nil) oder eine Tabelle.
type DatabaseRule struct {
	Instance         string  `json:"instance"`
	Database         string  `json:"database"`
	Table            *string `json:"table"`
	Mode             string  `json:"mode"` // full | structure | skip
	ContentEveryDays *int    `json:"contentEveryDays"`
}

// DatabasesEnabled meldet, ob Datenbank-Dumps eingeschaltet sind (settings.databases bzw. databaseDumps).
func (s Settings) DatabasesEnabled() bool {
	if s.Databases != nil {
		return s.Databases.Enabled
	}
	return s.DatabaseDumps
}

// DatabaseConfig liefert settings.databases (bei älteren Servern aus databaseDumps abgeleitet).
func (s Settings) DatabaseConfig() DatabaseSettings {
	if s.Databases != nil {
		d := *s.Databases
		if d.DefaultMode == "" {
			d.DefaultMode = "full"
		}
		return d
	}
	return DatabaseSettings{Enabled: s.DatabaseDumps, DefaultMode: "full"}
}

// Normalized ergänzt fehlende Werte um die Standardwerte des Konzepts.
func (s Settings) Normalized() Settings {
	if s.IntervalHours < 1 {
		s.IntervalHours = 24
	}
	if s.IntervalHours > 168 {
		s.IntervalHours = 168
	}
	if s.Scope != "folders" {
		s.Scope = "computer"
	}
	if s.UploadLimitKBps < 0 {
		s.UploadLimitKBps = 0
	}
	if s.DownloadLimitKBps < 0 {
		s.DownloadLimitKBps = 0
	}
	return s
}

// DeviceStatus ist der zuletzt gemeldete Zustand eines Geräts.
type DeviceStatus struct {
	State    string    `json:"state"`
	Progress *Progress `json:"progress"`
	Message  *string   `json:"message"`
}

// DeviceBackup fasst den Backup-Stand eines Geräts zusammen.
type DeviceBackup struct {
	RepoID        string     `json:"repoId"`
	LastSuccessAt *time.Time `json:"lastSuccessAt"`
	LastRunStatus string     `json:"lastRunStatus"`
	NextDueAt     *time.Time `json:"nextDueAt"`
	SizeBytes     int64      `json:"sizeBytes"`
	SnapshotCount int        `json:"snapshotCount"`
	Overdue       bool       `json:"overdue"`
	// OldestSnapshotAt: ältester Datei-Snapshot (Anzeige „ältester wiederherstellbarer Stand“, ältere Server: nil).
	OldestSnapshotAt *time.Time `json:"oldestSnapshotAt,omitempty"`
}

// Device laut API.
type Device struct {
	ID              string        `json:"id"`
	Type            string        `json:"type"`
	Name            string        `json:"name"`
	Platform        string        `json:"platform"`
	Kind            string        `json:"kind"`
	Hostname        string        `json:"hostname"`
	OSVersion       string        `json:"osVersion"`
	AgentVersion    string        `json:"agentVersion"`
	Online          bool          `json:"online"`
	LastSeenAt      *time.Time    `json:"lastSeenAt"`
	Status          *DeviceStatus `json:"status"`
	Backup          *DeviceBackup `json:"backup"`
	Settings        *Settings     `json:"settings,omitempty"`
	SettingsVersion int           `json:"settingsVersion,omitempty"`
	SessionID       string        `json:"sessionId,omitempty"`
	CreatedAt       *time.Time    `json:"createdAt,omitempty"`
	// BackupConfirmedAt: Backup-Einstellungen im Web bestätigt (nil = Einrichtung offen oder älterer Server).
	BackupConfirmedAt *time.Time `json:"backupConfirmedAt,omitempty"`
}

// Repo ist das restic-Repository eines Geräts.
type Repo struct {
	ID          string `json:"id"`
	URL         string `json:"url"`
	Username    string `json:"username"`
	Initialized bool   `json:"initialized"`
}

// Module der Instanz (docs/API.md „Module“). Der Server nennt die aktiven in GET /agent/config und im Heartbeat.
const (
	ModBackup    = "backup"    // Sicherungen planen und ausführen, Datenbank-Bestand melden, Wiederherstellung
	ModDashboard = "dashboard" // Messwerte und Betriebsdaten melden
	ModPhotos    = "photos"
	ModDrive     = "drive" // Datei-Sync (Sync-Ordner)
)

// AllModules sind alle wählbaren Module in der Reihenfolge des Servers.
var AllModules = []string{ModBackup, ModDashboard, ModPhotos, ModDrive}

// ModuleEnabled: Ist das Modul in der Liste des Servers? nil (älterer Server ohne die Angabe) = alle aktiv.
func ModuleEnabled(modules []string, name string) bool {
	if modules == nil {
		return true
	}
	for _, m := range modules {
		if m == name {
			return true
		}
	}
	return false
}

// SameModules vergleicht zwei Angaben des Servers (Reihenfolge egal; nil und leer sind verschieden).
func SameModules(a, b []string) bool {
	if (a == nil) != (b == nil) || len(a) != len(b) {
		return false
	}
	for _, m := range a {
		if !ModuleEnabled(b, m) {
			return false
		}
	}
	return true
}

// IsModuleDisabled: Der Server hat den Bereich abgeschaltet (404 module_disabled) – mit den Daten ist nichts
// geschehen, der Agent pausiert die Funktion.
func IsModuleDisabled(err error) bool {
	e, ok := AsError(err)
	return ok && e.Status == http.StatusNotFound && e.Code == "module_disabled"
}

// ModuleEnabled meldet, ob der Server das Modul eingeschaltet hat (ohne Angabe oder ohne Konfiguration: ja).
func (c *AgentConfig) ModuleEnabled(name string) bool {
	return c == nil || ModuleEnabled(c.Modules, name)
}

// AgentConfig ist die Antwort von GET /agent/config.
type AgentConfig struct {
	// Modules: aktive Module der Instanz (backup, dashboard, photos, drive). nil = älterer Server = alle.
	Modules         []string `json:"modules"`
	Device          Device   `json:"device"`
	Settings        Settings `json:"settings"`
	SettingsVersion int      `json:"settingsVersion"`
	Repo            *Repo    `json:"repo"`
	ResticPassword  *string  `json:"resticPassword"`
	// SecretVersion steigt, wenn das Backup-Passwort geändert wurde.
	SecretVersion int `json:"secretVersion"`
	Defaults      struct {
		Excludes map[string][]string `json:"excludes"`
	} `json:"defaults"`
	// DbCredentials: im Web hinterlegte Zugangsdaten je Datenbank-Instanz (nie loggen).
	DbCredentials []DbCredential `json:"dbCredentials"`
	// LastContentDump: letzter Dump mit Inhalt je „<instance>/<database>/<table>“.
	LastContentDump map[string]time.Time `json:"lastContentDump"`
	// BackupConfirmed: false = die Backup-Einstellungen sind im Web noch nicht bestätigt (neuer Server) – keine
	// geplanten Backups, nur manuelle. nil = älterer Server ohne das Feld (gilt als bestätigt).
	BackupConfirmed *bool `json:"backupConfirmed,omitempty"`
	// Allowed: erlaubte Funktionen laut Rechten des Kontos (Rechte, Rollen und Limits); nil = älterer Server = alles.
	Allowed *Allowed `json:"allowed,omitempty"`
	// Limits: Limits des Kontos, soweit der Agent sie betreffen; nil = älterer Server = keine.
	Limits *AgentLimits `json:"limits,omitempty"`
}

// Allowed sind die Funktionen, die das Konto des Agents nutzen darf. Der Server setzt sie ebenfalls durch (Zugriff aufs
// Repository, Datei-Sync, Speicher); der Agent versucht gar nicht erst, was ihm nicht erlaubt ist.
type Allowed struct {
	Backup    bool `json:"backup"`
	Metrics   bool `json:"metrics"`
	Ops       bool `json:"ops"`
	Sync      bool `json:"sync"`
	ProxyJobs bool `json:"proxyJobs"`
	// OpsParts: erlaubte Bereiche der Betriebsdaten (services, updates, tls, software, system, processes, dbload, http, availability).
	OpsParts []string `json:"opsParts"`
}

// AgentLimits: null = unbegrenzt.
type AgentLimits struct {
	// UploadKbps: höchste Upload-Geschwindigkeit in KB/s; der Server rechnet sie schon in settings.uploadLimitKBps ein.
	UploadKbps    *int `json:"uploadKbps"`
	RetentionDays *int `json:"retentionDays"`
}

// MetricsAllowed: Dürfen Messwerte gemeldet werden? Ohne Angabe (älterer Server, keine Konfiguration): ja.
func (c *AgentConfig) MetricsAllowed() bool { return c == nil || c.Allowed == nil || c.Allowed.Metrics }

// OpsAllowed: Dürfen Betriebsdaten gemeldet werden? Ohne Angabe: ja.
func (c *AgentConfig) OpsAllowed() bool { return c == nil || c.Allowed == nil || c.Allowed.Ops }

// OpsPartAllowed: Darf der Bereich der Betriebsdaten gemeldet werden? Ohne Angabe: ja.
func (c *AgentConfig) OpsPartAllowed(part string) bool {
	if c == nil || c.Allowed == nil {
		return true
	}
	if !c.Allowed.Ops {
		return false
	}
	for _, p := range c.Allowed.OpsParts {
		if p == part {
			return true
		}
	}
	return false
}

// SyncAllowed: Darf Dateien synchronisiert werden? Ohne Angabe: ja.
func (c *AgentConfig) SyncAllowed() bool { return c == nil || c.Allowed == nil || c.Allowed.Sync }

// AwaitingConfirmation meldet, ob die erste Sicherung auf die Bestätigung der Einstellungen im Web wartet.
func (c *AgentConfig) AwaitingConfirmation() bool {
	return c != nil && c.BackupConfirmed != nil && !*c.BackupConfirmed
}

// DbCredential sind manuelle Zugangsdaten einer Instanz.
type DbCredential struct {
	Instance string `json:"instance"`
	User     string `json:"user"`
	Password string `json:"password"`
}

// DbInventory ist der Datenbank-Bestand des Geräts (PUT /agent/databases).
type DbInventory struct {
	ScannedAt time.Time    `json:"scannedAt"`
	Instances []DbInstance `json:"instances"`
}

// DbInstance ist eine erkannte Datenbank-Instanz.
type DbInstance struct {
	ID               string       `json:"id"`
	Engine           string       `json:"engine"` // mysql | mariadb | postgresql
	Version          *string      `json:"version"`
	Endpoint         *string      `json:"endpoint"`
	CredentialSource string       `json:"credentialSource"` // socket | debian.cnf | plesk | my.cnf | peer | manual | none
	Error            *string      `json:"error"`
	Databases        []DbDatabase `json:"databases"`
}

// DbDatabase ist eine Datenbank einer Instanz.
type DbDatabase struct {
	Name            string    `json:"name"`
	SizeBytes       *int64    `json:"sizeBytes"`
	System          bool      `json:"system"`
	TablesTruncated bool      `json:"tablesTruncated,omitempty"`
	Tables          []DbTable `json:"tables"`
}

// DbTable ist eine Tabelle oder Sicht.
type DbTable struct {
	Name      string  `json:"name"`
	Kind      string  `json:"kind"` // table | view
	Engine    *string `json:"engine"`
	Rows      *int64  `json:"rows"`
	SizeBytes *int64  `json:"sizeBytes"`
}

// Progress ist der Fortschritt eines Laufs (Heartbeat).
type Progress struct {
	Percent     float64 `json:"percent"`
	FilesDone   int64   `json:"filesDone"`
	TotalFiles  int64   `json:"totalFiles"`
	BytesDone   int64   `json:"bytesDone"`
	TotalBytes  int64   `json:"totalBytes"`
	CurrentFile string  `json:"currentFile,omitempty"`
	EtaSeconds  *int64  `json:"etaSeconds"`
}

// AgentStatus wird im Heartbeat gemeldet.
type AgentStatus struct {
	State    string    `json:"state"` // idle | backing_up | syncing | restoring | error
	Progress *Progress `json:"progress"`
	Message  *string   `json:"message"`
}

// Heartbeat ist der Body von POST /agent/heartbeat.
type Heartbeat struct {
	Status       AgentStatus `json:"status"`
	AgentVersion string      `json:"agentVersion"`
	OSVersion    string      `json:"osVersion"`
	// Metrics: Messwerte fürs Dashboard (höchstens alle 20 s, sonst nil).
	Metrics *Metrics `json:"metrics,omitempty"`
	// Ops: selten wechselnde Betriebsdaten eines Servers (nur bei Änderung bzw. alle paar Minuten, sonst nil).
	Ops *OpsReport `json:"ops,omitempty"`
	// DeviceKind: lokal festgelegte Geräteart (desktop|server). Der Server übernimmt nur „server“ (die
	// einschränkende Richtung); desktop verlangt erneutes Koppeln.
	DeviceKind string `json:"deviceKind,omitempty"`
	// Connectivity: Start des Rechners und des Agents sowie fehlgeschlagene Verbindungsversuche zur Cloud
	// (API „Dashboard: Verfügbarkeit der Server“, Typen in inventory.go).
	Connectivity *ConnectivityReport `json:"connectivity,omitempty"`
}

// Metrics sind die Messwerte fürs Dashboard (API „Dashboard“): Mittel und Maximum über das
// Intervall seit der letzten Meldung; Werte, die die Plattform nicht liefert, fehlen.
type Metrics struct {
	SampledAt       time.Time       `json:"sampledAt"`
	IntervalSeconds int             `json:"intervalSeconds"`
	CPU             *CPUMetrics     `json:"cpu,omitempty"`
	Load            []float64       `json:"load,omitempty"`
	Memory          *MemoryMetrics  `json:"memory,omitempty"`
	Network         *NetworkMetrics `json:"network,omitempty"`
	Disk            *DiskMetrics    `json:"disk,omitempty"`
	UptimeSeconds   *int64          `json:"uptimeSeconds,omitempty"`
	ProcessCount    *int            `json:"processCount,omitempty"`
	Filesystems     []Filesystem    `json:"filesystems"`
	// Betriebsdaten (nur Linux-Server; fehlt, wenn nicht ermittelbar)
	Web       *WebMetrics      `json:"web,omitempty"`
	PhpFpm    *PhpFpmMetrics   `json:"phpFpm,omitempty"`
	Databases []DbStatusMetric `json:"databases,omitempty"`
}

// WebMetrics: Anfragen/s des Webservers (stub_status, server-status oder Zugriffsprotokolle) und Anteil der
// 5xx-Antworten in Prozent (nur aus Protokollen).
type WebMetrics struct {
	Source               string   `json:"source"` // nginx | apache | logs
	RequestsPerSecond    float64  `json:"requestsPerSecond"`
	MaxRequestsPerSecond float64  `json:"maxRequestsPerSecond"`
	ErrorPercent5xx      *float64 `json:"errorPercent5xx,omitempty"`
	ActiveConnections    *int     `json:"activeConnections,omitempty"`
}

// PhpFpmMetrics: Pools und Arbeitsprozesse von PHP-FPM (aus /proc).
type PhpFpmMetrics struct {
	Pools     int `json:"pools"`
	Processes int `json:"processes"`
	Masters   int `json:"masters"`
}

// DbStatusMetric: Verbindungen und Abfragen einer Datenbank-Instanz (nur lesend ermittelt).
type DbStatusMetric struct {
	Instance             string   `json:"instance"`
	Engine               string   `json:"engine"`
	Connections          int64    `json:"connections"`
	QueriesPerSecond     *float64 `json:"queriesPerSecond,omitempty"`
	SlowQueriesPerMinute *float64 `json:"slowQueriesPerMinute,omitempty"`
}

// OpsReport sind die selten wechselnden Betriebsdaten (Feld „ops“ im Heartbeat); eine Meldung ersetzt den
// Stand auf dem Server vollständig, fehlende Gruppen gelten als nicht ermittelbar.
type OpsReport struct {
	Services       *ServicesReport `json:"services,omitempty"`
	TLS            *TLSReport      `json:"tls,omitempty"`
	Updates        *UpdatesReport  `json:"updates,omitempty"`
	RebootRequired *bool           `json:"rebootRequired,omitempty"`
	// Details: Detail-Listen fürs Dashboard des Eigentümers (nur bei Änderung, sonst alle 30 min; fehlt = unverändert).
	Details *OpsDetails `json:"details,omitempty"`
	// Software: installierte Software (alle 6 h ermittelt; nur bei Änderung, sonst alle 24 h; fehlt = unverändert).
	Software *SoftwareInventory `json:"software,omitempty"`
	// Runtime: was läuft – Dienste, Timer, offene Ports, Container (bei Änderung, sonst alle 30 min; fehlt = unverändert).
	Runtime *RuntimeDetails `json:"runtime,omitempty"`
	// Storage: Kurzfassung für Kachel und Alarm (degradierte RAIDs, Datenträger mit SMART-Fehler)
	Storage *OpsStorage `json:"storage,omitempty"`
}

// OpsDetails sind die Detail-Listen eines Servers (API „Dashboard: Betriebsdetails eines Servers“), höchstens
// 256 KB; Truncated = Listen wurden gekürzt.
type OpsDetails struct {
	TLS         []TLSCertDetail `json:"tls"`
	Updates     []UpdateDetail  `json:"updates"`
	FailedUnits []FailedUnit    `json:"failedUnits"`
	HTTP5xx     *HTTP5xxDetails `json:"http5xx"`
	ErrorLog    []ErrorLogEntry `json:"errorLog"`
	// DbLoad: Last je Datenbank-Instanz (Abfrageformen und lange laufende Abfragen, ohne Werte)
	DbLoad []DbLoadDetail `json:"dbLoad"`
	// Processes: Verursacher der Auslastung (Prozesse, Units, Container, PHP-FPM-Pools; jetzt und 24 h)
	Processes *ProcessDetails `json:"processes"`
	// HTTP: Antworten je Statusgruppe, je Host und Stunde sowie die häufigsten und letzten 4xx (24 h)
	HTTP *HTTPStats `json:"http"`
	// System: RAID, SMART, Kernel-Fehler, Zeitsync, Cron, Mail-Queue, SSH/fail2ban (system.go)
	System    *SystemHealth `json:"system"`
	Truncated bool          `json:"truncated"`
}

// DbLoadDetail: Last einer Datenbank-Instanz. Alle Abfragetexte sind normalisiert (Werte durch „?“ ersetzt,
// höchstens 300 Zeichen).
type DbLoadDetail struct {
	Instance string `json:"instance"`
	Engine   string `json:"engine"`
	// Statements: Statistik je Abfrageform aus performance_schema bzw. pg_stat_statements (nil = noch nicht gelesen)
	Statements *DbStatementStats `json:"statements"`
	// Running: Stichproben der laufenden Abfragen (≥ thresholdSeconds), zusammengefasst über windowHours
	Running *DbRunningStats `json:"running"`
}

// DbStatementStats: Quelle, Zustand (ok | off | no_digests | not_loaded | no_extension | no_access | error) und die
// teuersten Abfrageformen seit since (Start der Datenbank bzw. letzter Reset).
type DbStatementStats struct {
	Source    string        `json:"source"` // performance_schema | pg_stat_statements
	Status    string        `json:"status"`
	Since     *time.Time    `json:"since"`
	CheckedAt time.Time     `json:"checkedAt"`
	Top       []DbStatement `json:"top"`
}

// DbStatement: eine Abfrageform (Summen seit since).
type DbStatement struct {
	Text         string   `json:"text"`
	DB           string   `json:"db"`
	User         string   `json:"user"`
	Calls        int64    `json:"calls"`
	TotalSeconds float64  `json:"totalSeconds"`
	MeanSeconds  float64  `json:"meanSeconds"`
	MaxSeconds   *float64 `json:"maxSeconds"`
	Rows         *int64   `json:"rows"`
}

// DbRunningStats: Stichprobe der laufenden Abfragen alle intervalSeconds.
type DbRunningStats struct {
	IntervalSeconds  int                  `json:"intervalSeconds"`
	ThresholdSeconds int                  `json:"thresholdSeconds"`
	WindowHours      int                  `json:"windowHours"`
	Samples          int                  `json:"samples"`
	SampledAt        *time.Time           `json:"sampledAt"`
	Top              []DbRunningStatement `json:"top"`
}

// DbRunningStatement: eine lange laufende Abfrageform; count = beobachtete Ausführungen, Zeiten = beobachtete
// Laufzeit (Untergrenze), state = MySQL-Zustand bzw. PostgreSQL wait_event_type der letzten Beobachtung.
type DbRunningStatement struct {
	Text         string    `json:"text"`
	DB           string    `json:"db"`
	User         string    `json:"user"`
	State        string    `json:"state"`
	Count        int       `json:"count"`
	TotalSeconds float64   `json:"totalSeconds"`
	MaxSeconds   float64   `json:"maxSeconds"`
	LastAt       time.Time `json:"lastAt"`
	RunningNow   bool      `json:"runningNow"`
}

// ProcessDetails: Verursacher der Auslastung aus /proc (jede Minute). cpuPercent wie top: 100 = ein Kern.
type ProcessDetails struct {
	SampledAt       time.Time      `json:"sampledAt"`
	IntervalSeconds int            `json:"intervalSeconds"`
	Cores           int            `json:"cores"`
	WindowHours     int            `json:"windowHours"`
	Top             []ProcessEntry `json:"top"`
	Groups          []ProcessGroup `json:"groups"`
	Peaks           []ProcessPeak  `json:"peaks"`
	Hourly          []ProcessHour  `json:"hourly"`
}

// ProcessEntry: ein Prozess (nur Programmname, keine Befehlszeile).
type ProcessEntry struct {
	PID        int     `json:"pid"`
	Comm       string  `json:"comm"`
	User       string  `json:"user"`
	Kind       string  `json:"kind"` // pool | container | unit | user | kernel | other
	Group      string  `json:"group"`
	CPUPercent float64 `json:"cpuPercent"`
	RSSBytes   uint64  `json:"rssBytes"`
}

// ProcessGroup: Prozesse einer systemd-Unit, eines Containers, PHP-FPM-Pools (bei Plesk die Domain) usw.
type ProcessGroup struct {
	Kind       string   `json:"kind"`
	Name       string   `json:"name"`
	User       string   `json:"user"`
	Processes  int      `json:"processes"`
	CPUPercent float64  `json:"cpuPercent"`
	RSSBytes   uint64   `json:"rssBytes"`
	Comms      []string `json:"comms"`
}

// ProcessPeak: Höchstwerte einer Gruppe über windowHours.
type ProcessPeak struct {
	Kind          string    `json:"kind"`
	Name          string    `json:"name"`
	MaxCPUPercent float64   `json:"maxCpuPercent"`
	MaxCPUAt      time.Time `json:"maxCpuAt"`
	AvgCPUPercent float64   `json:"avgCpuPercent"`
	MaxRSSBytes   uint64    `json:"maxRssBytes"`
	MaxRSSAt      time.Time `json:"maxRssAt"`
}

// ProcessHour: die Gruppen mit der höchsten CPU-Last einer Stunde.
type ProcessHour struct {
	Hour time.Time        `json:"hour"`
	Top  []ProcessHourTop `json:"top"`
}

// ProcessHourTop: Gruppe und ihr Höchstwert (Minutenmittel) in der Stunde.
type ProcessHourTop struct {
	Kind          string  `json:"kind"`
	Name          string  `json:"name"`
	MaxCPUPercent float64 `json:"maxCpuPercent"`
}

// TLSCertDetail: ein lokal verwendetes Zertifikat (nur öffentliche Angaben; Schlüssel werden nie gelesen).
type TLSCertDetail struct {
	Names       []string  `json:"names"`
	NotAfter    time.Time `json:"notAfter"`
	NotBefore   time.Time `json:"notBefore"`
	Issuer      string    `json:"issuer"`
	SelfSigned  bool      `json:"selfSigned"`
	Files       []string  `json:"files"`
	CertbotName *string   `json:"certbotName"`
	UsedBy      []string  `json:"usedBy"`
	// UsedIn: Konfigurationen, die Zertifikats- oder Schlüsseldatei eintragen (auch inaktive, höchstens 50).
	UsedIn      []TLSUsage `json:"usedIn"`
	Fingerprint string     `json:"fingerprint"`
}

// TLSUsage: ein Block einer Webserver-Konfiguration, der ein Zertifikat verwendet (active = wird geladen).
type TLSUsage struct {
	Server      string   `json:"server"` // nginx | apache2
	Config      string   `json:"config"`
	ServerNames []string `json:"serverNames"`
	Active      bool     `json:"active"`
}

// UpdateDetail: ein ausstehendes Paket-Update (apt list --upgradable).
type UpdateDetail struct {
	Package   string `json:"package"`
	Installed string `json:"installed"`
	Candidate string `json:"candidate"`
	Security  bool   `json:"security"`
	Origin    string `json:"origin"`
}

// FailedUnit: eine fehlgeschlagene systemd-Unit mit dem Paket ihrer Unit-Datei.
type FailedUnit struct {
	Unit           string     `json:"unit"`
	Description    string     `json:"description"`
	Result         string     `json:"result"`
	Since          *time.Time `json:"since"`
	ExecMainStatus *int       `json:"execMainStatus"`
	Packages       []string   `json:"packages"`
	UnitFile       *string    `json:"unitFile"`
	// Log: die letzten Zeilen des Journals der Unit (bereinigt wie die Fehlerprotokolle), älteste zuerst
	Log []string `json:"log,omitempty"`
}

// HTTP5xxDetails: 5xx-Antworten der letzten windowHours Stunden aus den Zugriffsprotokollen (Pfade ohne
// Query-String, keine Client-IP, kein User-Agent).
type HTTP5xxDetails struct {
	Source      string         `json:"source"` // nginx | apache
	WindowHours int            `json:"windowHours"`
	Top         []HTTP5xxTop   `json:"top"`
	Recent      []HTTP5xxEvent `json:"recent"`
}

// HTTP5xxTop: Anzahl je Host, Methode, Pfad und Status.
type HTTP5xxTop struct {
	Host   string    `json:"host"`
	Method string    `json:"method"`
	Path   string    `json:"path"`
	Status int       `json:"status"`
	Count  int       `json:"count"`
	LastAt time.Time `json:"lastAt"`
}

// HTTP5xxEvent: eine einzelne 5xx-Antwort.
type HTTP5xxEvent struct {
	At              time.Time `json:"at"`
	Host            string    `json:"host"`
	Method          string    `json:"method"`
	Path            string    `json:"path"`
	Status          int       `json:"status"`
	UpstreamSeconds *float64  `json:"upstreamSeconds"`
}

// ErrorLogEntry: ein bereinigter Eintrag eines Fehlerprotokolls (Ebene error und schwerer).
type ErrorLogEntry struct {
	At      time.Time `json:"at"`
	Source  string    `json:"source"` // nginx | apache2 | php-fpm
	Level   string    `json:"level"`
	Message string    `json:"message"`
}

// ServicesReport: erkannte wichtige systemd-Dienste und fehlgeschlagene Units insgesamt.
type ServicesReport struct {
	Units       []ServiceUnit `json:"units"`
	FailedCount int           `json:"failedCount"`
	FailedUnits []string      `json:"failedUnits"`
}

// ServiceUnit: Name aus der festen Liste (nginx, apache2, php-fpm, …), Unit-Name, ActiveState.
type ServiceUnit struct {
	Name  string `json:"name"`
	Unit  string `json:"unit"`
	State string `json:"state"`
}

// TLSReport: lokal konfigurierte Zertifikate und das früheste Ablaufdatum.
type TLSReport struct {
	Certificates   int        `json:"certificates"`
	EarliestExpiry *time.Time `json:"earliestExpiry,omitempty"`
	Domain         string     `json:"domain,omitempty"`
}

// UpdatesReport: ausstehende Paket-Updates (apt), davon Sicherheitsupdates.
type UpdatesReport struct {
	Pending   int       `json:"pending"`
	Security  int       `json:"security"`
	CheckedAt time.Time `json:"checkedAt"`
}

// CPUMetrics: Auslastung in Prozent (0…100).
type CPUMetrics struct {
	Percent float64 `json:"percent"`
	Max     float64 `json:"max"`
	Cores   int     `json:"cores,omitempty"`
}

// MemoryMetrics: Arbeitsspeicher und Auslagerung in Bytes.
type MemoryMetrics struct {
	TotalBytes     uint64  `json:"totalBytes"`
	UsedBytes      uint64  `json:"usedBytes"`
	MaxUsedBytes   uint64  `json:"maxUsedBytes"`
	SwapTotalBytes *uint64 `json:"swapTotalBytes,omitempty"`
	SwapUsedBytes  *uint64 `json:"swapUsedBytes,omitempty"`
}

// NetworkMetrics: Durchsatz in Bytes pro Sekunde (ohne lo/veth/docker/br-).
type NetworkMetrics struct {
	RxBps    float64 `json:"rxBps"`
	TxBps    float64 `json:"txBps"`
	MaxRxBps float64 `json:"maxRxBps"`
	MaxTxBps float64 `json:"maxTxBps"`
}

// DiskMetrics: Lesen/Schreiben der Datenträger in Bytes pro Sekunde.
type DiskMetrics struct {
	ReadBps  float64 `json:"readBps"`
	WriteBps float64 `json:"writeBps"`
}

// Filesystem ist ein Datenträger oder Netzlaufwerk.
type Filesystem struct {
	Mount       string           `json:"mount"`
	FsType      string           `json:"fsType"`
	Source      string           `json:"source"`
	TotalBytes  uint64           `json:"totalBytes"`
	UsedBytes   uint64           `json:"usedBytes"`
	InodesTotal *uint64          `json:"inodesTotal,omitempty"`
	InodesUsed  *uint64          `json:"inodesUsed,omitempty"`
	StorageBox  *StorageBoxIdent `json:"storageBox"`
}

// StorageBoxIdent ist die Kennung einer Hetzner Storage Box.
type StorageBoxIdent struct {
	Host       string  `json:"host"`
	Account    string  `json:"account"`
	SubAccount *string `json:"subAccount"`
}

// Command ist ein offener Befehl an den Agent.
type Command struct {
	ID   string `json:"id"`
	Type string `json:"type"` // backup_now | sync_now | cancel | db_scan
}

// HeartbeatResponse ist die Antwort auf den Heartbeat.
type HeartbeatResponse struct {
	// Modules: aktive Module der Instanz (nil = ältere Server). Ändert sich die Auswahl, lädt der Agent die Konfiguration neu.
	Modules         []string  `json:"modules"`
	SettingsVersion int       `json:"settingsVersion"`
	SecretVersion   int       `json:"secretVersion"`
	Commands        []Command `json:"commands"`
	ServerTime      time.Time `json:"serverTime"`
	// NextHeartbeatSeconds: gewünschter Abstand bis zum nächsten Heartbeat (1…300; 0 = nicht gesendet).
	NextHeartbeatSeconds int `json:"nextHeartbeatSeconds"`
	// BrowseRequests: offene Anfragen der Ordnerauswahl im Web.
	BrowseRequests []BrowseRequest `json:"browseRequests"`
}

// BrowseRequest ist eine Anfrage der Ordnerauswahl (Path "" = Wurzeln).
type BrowseRequest struct {
	ID   string `json:"id"`
	Path string `json:"path"`
}

// BrowseEntry ist ein Ordner in der Antwort der Ordnerauswahl.
type BrowseEntry struct {
	Name            string  `json:"name"`
	Path            string  `json:"path"`
	Type            string  `json:"type"` // dir | drive | mount
	HasChildren     bool    `json:"hasChildren"`
	DefaultExcluded bool    `json:"defaultExcluded"`
	ExcludeReason   *string `json:"excludeReason"` // system | cache | temp | database | mount | other
}

// BrowseResult ist die Antwort des Agents auf eine Anfrage der Ordnerauswahl.
type BrowseResult struct {
	Entries   []BrowseEntry `json:"entries"`
	Truncated bool          `json:"truncated"`
	Error     *string       `json:"error"`
}

// RunUpdate meldet das Ende eines Laufs.
type RunUpdate struct {
	Status     string         `json:"status"` // running | success | warning | error | cancelled
	SnapshotID string         `json:"snapshotId,omitempty"`
	Summary    map[string]any `json:"summary,omitempty"`
	Error      string         `json:"error,omitempty"`
}

// PairRequest startet eine Kopplung.
type PairRequest struct {
	Name           string `json:"name"`
	Platform       string `json:"platform"`
	Kind           string `json:"kind"`
	Hostname       string `json:"hostname"`
	OSVersion      string `json:"osVersion"`
	AgentVersion   string `json:"agentVersion"`
	InstallationID string `json:"installationId"`
}

// PairStart ist die Antwort auf POST /devices/pair.
type PairStart struct {
	PairingID string    `json:"pairingId"`
	Code      string    `json:"code"`
	PollToken string    `json:"pollToken"`
	ExpiresAt time.Time `json:"expiresAt"`
	URL       string    `json:"url"`
}

// PairPoll ist die Antwort auf POST /devices/pair/poll.
type PairPoll struct {
	State    string `json:"state"` // pending | approved | expired
	Token    string `json:"token"`
	DeviceID string `json:"deviceId"`
	User     *User  `json:"user"`
}

// --- Kopplung ------------------------------------------------------------------------

// Pair startet die Kopplung (ohne Anmeldung).
func (c *Client) Pair(ctx context.Context, r PairRequest) (*PairStart, error) {
	var out PairStart
	_, err := c.do(ctx, http.MethodPost, "/devices/pair", r, &out)
	return &out, err
}

// PairPoll fragt den Stand der Kopplung ab. Abgelaufen → State „expired“ (kein Fehler).
func (c *Client) PairPoll(ctx context.Context, pairingID, pollToken string) (*PairPoll, error) {
	var out PairPoll
	_, err := c.do(ctx, http.MethodPost, "/devices/pair/poll",
		map[string]string{"pairingId": pairingID, "pollToken": pollToken}, &out)
	if e, ok := AsError(err); ok && (e.Status == http.StatusGone || e.State == "expired") {
		return &PairPoll{State: "expired"}, nil
	}
	return &out, err
}

// --- Agent ---------------------------------------------------------------------------

// AgentConfig holt Gerät, Einstellungen, Repo und restic-Passwort. Die Repo-Adresse wird auf den
// gekoppelten Server festgelegt (pinRepo).
func (c *Client) AgentConfig(ctx context.Context) (*AgentConfig, error) {
	var out AgentConfig
	_, err := c.do(ctx, http.MethodGet, "/agent/config", nil, &out)
	out.Repo = c.pinRepo(out.Repo)
	return &out, err
}

// EnsureRepo legt das Repo des Geräts an (falls nicht vorhanden).
func (c *Client) EnsureRepo(ctx context.Context) (*Repo, error) {
	var out Repo
	if _, err := c.do(ctx, http.MethodPost, "/agent/repo", map[string]any{}, &out); err != nil {
		return &out, err
	}
	r := c.pinRepo(&out)
	if r == nil {
		return &out, errors.New("Server lieferte eine ungültige Repository-ID")
	}
	return r, nil
}

// repoIDRe: Repo-IDs sind UUIDs; erlaubt sind nur Zeichen, die in einem URL-Pfadsegment nichts bedeuten.
var repoIDRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)

// pinRepo baut die restic-Adresse selbst aus der gekoppelten Server-URL und der Repo-ID: Die Angabe url
// des Servers wird nicht übernommen. So gehen Geräte-Token und Backup-Daten nur an den Server, mit dem
// gekoppelt wurde (ein übernommener Server kann restic nicht zu einem anderen Host oder Pfad schicken).
func (c *Client) pinRepo(r *Repo) *Repo {
	if r == nil {
		return nil
	}
	u := c.RepoURL(r.ID)
	if u == "" {
		return nil
	}
	cp := *r
	cp.URL = u
	return &cp
}

// RepoInitialized meldet ein erfolgreiches „restic init“.
func (c *Client) RepoInitialized(ctx context.Context) error {
	_, err := c.do(ctx, http.MethodPost, "/agent/repo/initialized", map[string]any{}, nil)
	return err
}

// Heartbeat meldet den Zustand und holt Befehle.
func (c *Client) Heartbeat(ctx context.Context, hb Heartbeat) (*HeartbeatResponse, error) {
	var out HeartbeatResponse
	_, err := c.do(ctx, http.MethodPost, "/agent/heartbeat", hb, &out)
	return &out, err
}

// CommandDone quittiert einen Befehl.
func (c *Client) CommandDone(ctx context.Context, id string) error {
	_, err := c.do(ctx, http.MethodPost, "/agent/commands/"+pathEscape(id)+"/done", map[string]any{}, nil)
	return err
}

// BrowseAnswer liefert das Ergebnis einer Anfrage der Ordnerauswahl.
func (c *Client) BrowseAnswer(ctx context.Context, id string, res BrowseResult) error {
	if res.Entries == nil {
		res.Entries = []BrowseEntry{}
	}
	_, err := c.do(ctx, http.MethodPost, "/agent/browse/"+pathEscape(id), res, nil)
	return err
}

// Auslöser eines Laufs (POST /agent/runs, Feld trigger).
const (
	TriggerManual   = "manual"   // polder-agent backup, „Jetzt sichern“, Oberfläche
	TriggerSchedule = "schedule" // Zeitplan, Wiederholung nach Fehlern
)

// StartRun meldet einen neuen Lauf an. Solange die Einstellungen im Web nicht bestätigt sind, nimmt der Server nur
// manuelle Läufe an (sonst 409 backup_not_confirmed).
func (c *Client) StartRun(ctx context.Context, kind, trigger string) (string, error) {
	var out struct {
		ID string `json:"id"`
	}
	body := map[string]string{"kind": kind}
	if trigger != "" {
		body["trigger"] = trigger
	}
	_, err := c.do(ctx, http.MethodPost, "/agent/runs", body, &out)
	return out.ID, err
}

// FinishRun meldet das Ergebnis eines Laufs.
func (c *Client) FinishRun(ctx context.Context, id string, u RunUpdate) error {
	_, err := c.do(ctx, http.MethodPatch, "/agent/runs/"+pathEscape(id), u, nil)
	return err
}

// PutDatabases meldet den Datenbank-Bestand.
func (c *Client) PutDatabases(ctx context.Context, inv DbInventory) error {
	if inv.Instances == nil {
		inv.Instances = []DbInstance{}
	}
	for i := range inv.Instances {
		if inv.Instances[i].Databases == nil {
			inv.Instances[i].Databases = []DbDatabase{}
		}
		for j := range inv.Instances[i].Databases {
			if inv.Instances[i].Databases[j].Tables == nil {
				inv.Instances[i].Databases[j].Tables = []DbTable{}
			}
		}
	}
	_, err := c.do(ctx, http.MethodPut, "/agent/databases", inv, nil)
	return err
}

// --- Geräte --------------------------------------------------------------------------

// Devices listet alle Geräte des Nutzers.
func (c *Client) Devices(ctx context.Context) ([]Device, error) {
	var out struct {
		Devices []Device `json:"devices"`
	}
	_, err := c.do(ctx, http.MethodGet, "/devices", nil, &out)
	return out.Devices, err
}

// Device holt ein Gerät.
func (c *Client) Device(ctx context.Context, id string) (*Device, error) {
	var out Device
	_, err := c.do(ctx, http.MethodGet, "/devices/"+pathEscape(id), nil, &out)
	return &out, err
}

// PatchSyncFolders schreibt die Sync-Paare des eigenen Geräts. Mit Agent-Token wertet der
// Server nur settings.syncFolders aus (Pflichtfeld); deshalb wird nur dieses Feld gesendet.
func (c *Client) PatchSyncFolders(ctx context.Context, id string, folders []SyncFolder) (*Device, error) {
	if folders == nil {
		folders = []SyncFolder{}
	}
	var out Device
	_, err := c.do(ctx, http.MethodPatch, "/devices/"+pathEscape(id),
		map[string]any{"settings": map[string]any{"syncFolders": folders}}, &out)
	return &out, err
}

// FindAgentDevice sucht ein Agent-Gerät über ID oder Name (ohne Groß-/Kleinschreibung).
func FindAgentDevice(devices []Device, ref string) (*Device, error) {
	var byName []Device
	for i := range devices {
		d := devices[i]
		if d.Type != "" && d.Type != "agent" {
			continue
		}
		if d.ID == ref {
			return &d, nil
		}
		if strings.EqualFold(d.Name, ref) || strings.EqualFold(d.Hostname, ref) {
			byName = append(byName, d)
		}
	}
	switch len(byName) {
	case 0:
		return nil, &Error{Status: http.StatusNotFound, Code: "not_found", Message: "Gerät „" + ref + "“ nicht gefunden"}
	case 1:
		return &byName[0], nil
	default:
		return nil, &Error{Status: http.StatusConflict, Code: "conflict",
			Message: "Mehrere Geräte heißen „" + ref + "“ – bitte die Geräte-ID angeben"}
	}
}

// RepoURL baut die restic-URL eines Repos auf diesem Server ("" = ungültige Repo-ID).
func (c *Client) RepoURL(repoID string) string {
	if !repoIDRe.MatchString(repoID) {
		return ""
	}
	return c.ServerURL + "/restic/" + repoID + "/"
}
