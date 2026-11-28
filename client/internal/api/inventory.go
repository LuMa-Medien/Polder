package api

import "time"

// Typen für Software-Bestand, laufende Dienste, HTTP-Statistik und Erreichbarkeit (docs/API.md „Dashboard:
// Software, Dienste und HTTP-Statistik“ und „Dashboard: Verfügbarkeit der Server“).

// ConnectivityReport: Startzeiten (für die Ursache einer Lücke: Neustart des Rechners bzw. des Agents) und die
// Zusammenfassung der fehlgeschlagenen Versuche, die Cloud zu erreichen (nur im Speicher des Agents, 24 h).
type ConnectivityReport struct {
	BootTime       *time.Time    `json:"bootTime,omitempty"`
	AgentStartedAt time.Time     `json:"agentStartedAt"`
	Failures       *ConnFailures `json:"failures,omitempty"`
}

// ConnFailureKinds: Arten fehlgeschlagener Verbindungsversuche.
var ConnFailureKinds = []string{"timeout", "dns", "refused", "reset", "tls", "http5xx", "other"}

// ConnFailures: fehlgeschlagene Verbindungsversuche der letzten windowHours Stunden je Art (ConnFailureKinds).
type ConnFailures struct {
	WindowHours int            `json:"windowHours"`
	Total       int            `json:"total"`
	ByKind      map[string]int `json:"byKind"`
	LastAt      *time.Time     `json:"lastAt"`
	LastKind    string         `json:"lastKind"`
	// LastStreak: letzte abgeschlossene Folge fehlgeschlagener Versuche (bis zum nächsten erfolgreichen)
	LastStreak *ConnStreak `json:"lastStreak"`
}

// ConnStreak: eine Folge fehlgeschlagener Versuche (erster und letzter Fehlschlag, häufigste Art).
type ConnStreak struct {
	From     time.Time `json:"from"`
	To       time.Time `json:"to"`
	Attempts int       `json:"attempts"`
	Kind     string    `json:"kind"`
}

// SoftwareInventory: installierte Software eines Servers – nur aus Dateien gelesen (dpkg-Status,
// Konfigurationsverzeichnisse, Programmdateien) bzw. per SELECT aus den Datenbanken. Konfigurationsinhalte gehen
// nicht hinaus, nur Namen und Versionen.
type SoftwareInventory struct {
	CollectedAt    time.Time          `json:"collectedAt"`
	OS             *OSRelease         `json:"os"`
	Kernel         string             `json:"kernel"`
	RebootRequired bool               `json:"rebootRequired"`
	RebootPackages []string           `json:"rebootPackages"`
	Plesk          *string            `json:"plesk"`
	WebServers     []WebServerInfo    `json:"webServers"`
	PHP            []PHPInstall       `json:"php"`
	Databases      []DbSoftware       `json:"databases"`
	Containers     *ContainerRuntimes `json:"containers"`
	Runtimes       []RuntimeVersion   `json:"runtimes"`
	KeyPackages    []PackageVersion   `json:"keyPackages"`
	// Apps: weitere wichtige Software nach Kategorien (nur installierte), teils mit Erweiterungen
	Apps []SoftwareApp `json:"apps"`
	// Packages: alle installierten Pakete (dpkg), höchstens 5000; PackagesTotal = Anzahl insgesamt
	Packages      []PackageVersion `json:"packages"`
	PackagesTotal int              `json:"packagesTotal"`
	Truncated     bool             `json:"truncated"`
}

// SoftwareAppCategories: Kategorien der weiteren Software.
var SoftwareAppCategories = []string{"mail", "cache", "proxy", "security", "tls", "dns", "files", "backup", "panel", "search", "runtime", "monitoring"}

// SoftwareApp: weitere installierte Software (Version aus dpkg bzw. einer Versionsdatei; source = Paket oder Pfad) mit
// lokal lesbaren Erweiterungen (globale Node-Module, pip-Pakete, aktive fail2ban-Jails, Redis-Module, Plesk-Erweiterungen).
type SoftwareApp struct {
	Category   string   `json:"category"`
	Name       string   `json:"name"`
	Version    string   `json:"version"`
	Source     string   `json:"source"`
	Extensions []string `json:"extensions"`
	// ExtensionsLabel: was die Erweiterungen sind („globale Module“, „pip-Pakete“, „aktive Jails“ …)
	ExtensionsLabel string `json:"extensionsLabel"`
	ExtensionsTotal int    `json:"extensionsTotal"`
}

// OSRelease: Angaben aus /etc/os-release (nur diese Felder).
type OSRelease struct {
	Name      string `json:"name"`
	ID        string `json:"id"`
	VersionID string `json:"versionId"`
	Codename  string `json:"codename"`
}

// WebServerInfo: installierter Webserver mit Version und Modulen.
type WebServerInfo struct {
	Name    string      `json:"name"` // apache2 | nginx
	Version string      `json:"version"`
	Package string      `json:"package"`
	Running bool        `json:"running"`
	Modules []WebModule `json:"modules"`
}

// WebModule: ein Modul eines Webservers (source: enabled = Apache mods-enabled, builtin = nginx einkompiliert,
// dynamic = nginx modules-enabled).
type WebModule struct {
	Name   string `json:"name"`
	Source string `json:"source"`
}

// PHPInstall: eine installierte PHP-Version (flavor: debian | plesk | alt) mit den Erweiterungen je SAPI.
type PHPInstall struct {
	Version        string    `json:"version"`
	Flavor         string    `json:"flavor"`
	Path           string    `json:"path"`
	Package        string    `json:"package"`
	PackageVersion string    `json:"packageVersion"`
	SAPIs          []PHPSAPI `json:"sapis"`
}

// PHPSAPI: Erweiterungen, die die Konfiguration einer SAPI (cli, fpm, apache2, cgi, …) nachlädt.
type PHPSAPI struct {
	Name       string   `json:"name"`
	Extensions []string `json:"extensions"`
}

// DbSoftware: Version einer Datenbank-Instanz, aktive Plugins (MySQL/MariaDB) bzw. Erweiterungen je Datenbank
// (PostgreSQL).
type DbSoftware struct {
	Instance   string        `json:"instance"`
	Engine     string        `json:"engine"`
	Version    string        `json:"version"`
	Plugins    []DbPlugin    `json:"plugins"`
	Extensions []DbExtension `json:"extensions"`
	Error      string        `json:"error"`
}

// DbPlugin: ein aktives Plugin (information_schema.PLUGINS, ohne INFORMATION SCHEMA-Tabellen).
type DbPlugin struct {
	Name    string `json:"name"`
	Version string `json:"version"`
	Type    string `json:"type"`
}

// DbExtension: eine Erweiterung einer PostgreSQL-Datenbank (pg_extension).
type DbExtension struct {
	Database string `json:"database"`
	Name     string `json:"name"`
	Version  string `json:"version"`
}

// ContainerRuntimes: Versionen von Docker, containerd und Podman (aus dpkg).
type ContainerRuntimes struct {
	Docker     string `json:"docker"`
	Containerd string `json:"containerd"`
	Podman     string `json:"podman"`
}

// RuntimeVersion: weitere Laufzeitumgebung (node, python3, java, go) mit Version und Quelle (Paket bzw. Datei).
type RuntimeVersion struct {
	Name    string `json:"name"`
	Version string `json:"version"`
	Source  string `json:"source"`
}

// PackageVersion: ein installiertes Paket.
type PackageVersion struct {
	Name    string `json:"name"`
	Version string `json:"version"`
}

// RuntimeDetails: was auf dem Server läuft (alle 5 Minuten ermittelt).
type RuntimeDetails struct {
	CollectedAt time.Time        `json:"collectedAt"`
	Services    []RunningService `json:"services"`
	Timers      []TimerInfo      `json:"timers"`
	Ports       []ListenPort     `json:"ports"`
	Containers  []ContainerInfo  `json:"containers"`
	Truncated   bool             `json:"truncated"`
}

// RunningService: laufender systemd-Dienst.
type RunningService struct {
	Unit        string     `json:"unit"`
	Description string     `json:"description"`
	Sub         string     `json:"sub"`
	Since       *time.Time `json:"since"`
	MainPID     *int       `json:"mainPid"`
	MemoryBytes *uint64    `json:"memoryBytes"`
	Restarts    *int       `json:"restarts"`
	Enabled     string     `json:"enabled"`
}

// TimerInfo: systemd-Timer mit nächstem und letztem Lauf.
type TimerInfo struct {
	Unit        string     `json:"unit"`
	Description string     `json:"description"`
	Activates   string     `json:"activates"`
	Active      bool       `json:"active"`
	Next        *time.Time `json:"next"`
	Last        *time.Time `json:"last"`
}

// ListenPort: ein lauschender Socket (nur Bind-Adresse, nie Gegenstellen) mit Prozess und Gruppe.
type ListenPort struct {
	Proto   string `json:"proto"` // tcp | udp
	Address string `json:"address"`
	Port    int    `json:"port"`
	PID     *int   `json:"pid"`
	Process string `json:"process"`
	User    string `json:"user"`
	Kind    string `json:"kind"` // unit | container | pool | user | kernel | other | ""
	Group   string `json:"group"`
}

// ContainerInfo: ein Docker-Container (aus config.v2.json: nur Name, Abbild, Zustand, Zeiten, Neustarts).
type ContainerInfo struct {
	// Engine: docker | podman | lxc
	Engine       string     `json:"engine"`
	Name         string     `json:"name"`
	Image        string     `json:"image"`
	State        string     `json:"state"` // running | paused | restarting | exited | dead | created | stopped | unknown
	Health       string     `json:"health"`
	StartedAt    *time.Time `json:"startedAt"`
	FinishedAt   *time.Time `json:"finishedAt"`
	ExitCode     *int       `json:"exitCode"`
	RestartCount int        `json:"restartCount"`
	// Compose-Projekt und -Dienst (Docker-Labels com.docker.compose.project/service; andere Labels werden nicht gelesen)
	ComposeProject string `json:"composeProject"`
	ComposeService string `json:"composeService"`
	// Ports: veröffentlichte Ports (ohne Host-IP)
	Ports []ContainerPort `json:"ports"`
}

// ContainerPort: ein veröffentlichter Port (Port im Container, Port am Host, Protokoll).
type ContainerPort struct {
	ContainerPort int    `json:"containerPort"`
	HostPort      int    `json:"hostPort"`
	Proto         string `json:"proto"`
}

// HTTPStatusKeys: Statusgruppen der HTTP-Statistik („4xx“/„5xx“ = übrige 4xx bzw. 5xx).
var HTTPStatusKeys = []string{"2xx", "3xx", "404", "401_403", "429", "499", "4xx", "500", "502", "503", "504", "5xx"}

// HTTPStats: gelesene Anfragen der letzten windowHours Stunden aus den Zugriffsprotokollen (Pfade ohne
// Query-String, keine Client-IP, kein User-Agent); Counts je Statusgruppe (HTTPStatusKeys).
type HTTPStats struct {
	Source      string          `json:"source"`
	WindowHours int             `json:"windowHours"`
	Total       int             `json:"total"`
	Counts      map[string]int  `json:"counts"`
	Hosts       []HTTPHostStats `json:"hosts"`
	Hourly      []HTTPHour      `json:"hourly"`
	// Top/Recent: 4xx (einschließlich 499); 5xx stehen in http5xx. Recent ohne 404.
	Top    []HTTP5xxTop   `json:"top"`
	Recent []HTTP5xxEvent `json:"recent"`
}

// HTTPHostStats: Anfragen eines Hosts (Site) je Statusgruppe ("" = Host nicht ermittelbar).
type HTTPHostStats struct {
	Host   string         `json:"host"`
	Total  int            `json:"total"`
	Counts map[string]int `json:"counts"`
}

// HTTPHour: Anfragen, 4xx und 5xx einer Stunde.
type HTTPHour struct {
	Hour   time.Time `json:"hour"`
	Total  int       `json:"total"`
	Err4xx int       `json:"err4xx"`
	Err5xx int       `json:"err5xx"`
}
