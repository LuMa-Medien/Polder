// Package config verwaltet Konfiguration und Zugangsdaten des Agents:
//
//	config.json      Server-URL, Installations-ID, Geräte-ID, restic-Pfad, lokale Schnittstelle
//	token            Agent-Token (lmc_…), nur root/SYSTEM/Administratoren
//	localapi.token   Zufalls-Token der lokalen Schnittstelle (zusätzlich lesbar für die Oberfläche)
//	sync-approved.json  lokal freigegebene Sync-Paare (nur root/SYSTEM/Administratoren)
package config

import (
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"net"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/platform"
)

// Eine Standard-Server-Adresse gibt es nicht: Jede Installation hat ihren eigenen Server. Die Adresse kommt
// beim Koppeln (polder-agent pair --server, Desktop-Oberfläche) bzw. vom Linux-Installer des eigenen Servers.

// ErrNoServer: Es ist noch keine Server-Adresse bekannt.
var ErrNoServer = errors.New("server address missing - specify it when pairing (e.g. polder-agent pair --server https://polder.example.org)")

// DefaultLocalAPIAddr ist die Adresse der lokalen Schnittstelle.
const DefaultLocalAPIAddr = "127.0.0.1:47613"

// Gerätearten (wie device.kind der API).
const (
	KindDesktop = "desktop"
	KindServer  = "server"
)

// DeriveKind leitet die Geräteart einer Bestandsinstallation ohne gespeicherte Angabe ab: Windows und
// macOS sind PCs (dort gibt es den Agent nur mit Installer und Oberfläche); Linux, wenn die Desktop-Oberfläche
// eingerichtet ist (install-service --gui-user/--gui-group) oder schon Sync-Paare auf diesem Gerät liefen
// (hasSyncState: Zustandsdateien im Datenverzeichnis – die gibt es nur bei Geräten, die beim Server als PC
// gekoppelt sind). Sonst „server“ – das ist die sichere Seite (keine Sync-Ordner); umstellen lässt es sich mit
// „polder-agent kind desktop“.
func DeriveKind(goos string, c *Config, hasSyncState bool) string {
	switch goos {
	case "windows", "darwin":
		return KindDesktop
	}
	if c != nil && (c.LocalAPI.AllowUser != "" || c.LocalAPI.AllowGroup != "") {
		return KindDesktop
	}
	if hasSyncState {
		return KindDesktop
	}
	return KindServer
}

// Config ist der Inhalt von config.json (keine Geheimnisse).
type Config struct {
	ServerURL      string     `json:"serverUrl"`
	InstallationID string     `json:"installationId"`
	DeviceID       string     `json:"deviceId,omitempty"`
	DeviceName     string     `json:"deviceName,omitempty"`
	UserEmail      string     `json:"userEmail,omitempty"`
	PairedAt       *time.Time `json:"pairedAt,omitempty"`
	// DeviceKind: desktop | server – bei Kopplung bzw. (Bestandsinstallationen) beim ersten Start lokal
	// festgelegt. Die Angabe des Servers (device.kind) zählt für den Agent nicht: Server haben keine
	// Sync-Ordner, und das darf ein übernommener Polder-Server nicht umstellen können.
	DeviceKind string `json:"deviceKind,omitempty"`
	// ResticPath: leer = Standard (Linux: restic aus PATH; Windows/macOS: neben der Agent-Programmdatei).
	ResticPath string   `json:"resticPath,omitempty"`
	LocalAPI   LocalAPI `json:"localApi"`
	// Limits schonen den laufenden Betrieb (nur lokal einstellbar, siehe limits.go).
	Limits *Limits `json:"limits,omitempty"`
	// ProxyJobs: lokale Einstellungen für 360°-Abspielversionen (Desktop-App, siehe proxyjobs.go).
	ProxyJobs *ProxyJobs `json:"proxyJobs,omitempty"`
	// Language: Sprache der Ausgaben der Kommandozeile (en | de); leer = Systemsprache, sonst Englisch.
	Language string `json:"language,omitempty"`
	// Debug schaltet ausführliche Logs ein.
	Debug bool `json:"debug,omitempty"`
}

// LocalAPI konfiguriert die lokale Schnittstelle für die Desktop-Oberfläche.
type LocalAPI struct {
	Addr string `json:"addr,omitempty"` // Standard 127.0.0.1:47613
	// Wer localapi.token zusätzlich lesen darf (neben root/SYSTEM/Administratoren).
	// Setzt der Installer der Oberfläche über „polder-agent install-service --gui-user/--gui-group“.
	AllowUser  string `json:"allowUser,omitempty"`
	AllowGroup string `json:"allowGroup,omitempty"`
	Disabled   bool   `json:"disabled,omitempty"`
}

// Store liest und schreibt die Dateien im Konfigurationsverzeichnis.
type Store struct {
	Dirs platform.Dirs
	mu   sync.Mutex

	qmu         sync.Mutex
	quarantined []string

	amu sync.Mutex // sync-approved.json
}

// NewStore für die angegebenen Verzeichnisse.
func NewStore(d platform.Dirs) *Store { return &Store{Dirs: d} }

func (s *Store) configPath() string   { return filepath.Join(s.Dirs.Config, "config.json") }
func (s *Store) tokenPath() string    { return filepath.Join(s.Dirs.Config, "token") }
func (s *Store) localAPIPath() string { return filepath.Join(s.Dirs.Config, "localapi.token") }

// LocalAPITokenPath ist der Pfad der Token-Datei der lokalen Schnittstelle.
func (s *Store) LocalAPITokenPath() string { return s.localAPIPath() }

// Load liest config.json. Fehlt sie, gibt es eine Standardkonfiguration mit neuer
// Installations-ID (noch nicht gespeichert).
func (s *Store) Load() (*Config, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.loadLocked()
}

// readProtected liest eine Datei des Konfigurationsverzeichnisses. Ist sie nicht geschützt (fremder
// Besitzer, für andere schreibbar, Verknüpfung), wird sie beiseitegelegt (*.unsicher) und gilt als
// nicht vorhanden – ihr Inhalt kann von einem unprivilegierten Benutzer stammen.
func (s *Store) readProtected(path string, readers platform.Readers) ([]byte, error) {
	if _, err := os.Lstat(path); err != nil {
		return nil, err
	}
	if perr := platform.CheckProtectedFile(path, readers); perr != nil {
		aside := path + ".unsicher"
		if err := os.Rename(path, aside); err != nil {
			if err := os.Remove(path); err != nil {
				return nil, fmt.Errorf("%w (nicht entfernbar: %v)", perr, err)
			}
			aside = "(gelöscht)"
		}
		s.qmu.Lock()
		s.quarantined = append(s.quarantined, perr.Error()+" → "+aside)
		s.qmu.Unlock()
		return nil, fs.ErrNotExist
	}
	return os.ReadFile(path)
}

// Quarantined liefert die beiseitegelegten, ungeschützten Dateien (für das Protokoll).
func (s *Store) Quarantined() []string {
	s.qmu.Lock()
	defer s.qmu.Unlock()
	return append([]string(nil), s.quarantined...)
}

func (s *Store) loadLocked() (*Config, error) {
	c := &Config{}
	b, err := s.readProtected(s.configPath(), platform.Readers{})
	switch {
	case errors.Is(err, fs.ErrNotExist):
	case err != nil:
		return nil, err
	default:
		if err := json.Unmarshal(b, c); err != nil {
			return nil, fmt.Errorf("%s is invalid: %w", s.configPath(), err)
		}
	}
	if c.InstallationID == "" {
		c.InstallationID = NewUUID()
	}
	if c.LocalAPI.Addr == "" {
		c.LocalAPI.Addr = DefaultLocalAPIAddr
	}
	return c, nil
}

// Save schreibt config.json atomar.
func (s *Store) Save(c *Config) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.saveLocked(c)
}

func (s *Store) saveLocked(c *Config) error {
	if err := os.MkdirAll(s.Dirs.Config, 0o755); err != nil {
		return err
	}
	b, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	// zufälliger Temp-Name mit O_EXCL, Rechte vor dem Inhalt (nur root/Administratoren schreiben)
	return platform.WriteSecretFile(s.configPath(), append(b, '\n'), platform.Readers{AllUsers: true})
}

// Update lädt, ändert und speichert die Konfiguration unter einer Sperre.
func (s *Store) Update(fn func(*Config) error) (*Config, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	c, err := s.loadLocked()
	if err != nil {
		return nil, err
	}
	if err := fn(c); err != nil {
		return nil, err
	}
	return c, s.saveLocked(c)
}

// EnsureSaved speichert die Konfiguration, falls es sie noch nicht gibt (stabile Installations-ID).
func (s *Store) EnsureSaved() (*Config, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	c, err := s.loadLocked()
	if err != nil {
		return nil, err
	}
	if _, err := os.Stat(s.configPath()); errors.Is(err, fs.ErrNotExist) {
		if err := s.saveLocked(c); err != nil {
			return nil, err
		}
	}
	return c, nil
}

// Token liefert das Agent-Token ("" = nicht gekoppelt).
func (s *Store) Token() (string, error) {
	b, err := s.readProtected(s.tokenPath(), platform.Readers{})
	if errors.Is(err, fs.ErrNotExist) {
		return "", nil
	}
	if err != nil {
		return "", err
	}
	return strings.TrimSpace(string(b)), nil
}

// SaveToken speichert das Agent-Token (Unix 0600 root, Windows nur SYSTEM/Administratoren).
func (s *Store) SaveToken(token string) error {
	if err := os.MkdirAll(s.Dirs.Config, 0o755); err != nil {
		return err
	}
	return platform.WriteSecretFile(s.tokenPath(), []byte(token+"\n"), platform.Readers{})
}

// DeleteToken entfernt das Agent-Token (Gerät gilt dann als nicht gekoppelt).
func (s *Store) DeleteToken() error {
	err := os.Remove(s.tokenPath())
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	return err
}

// EnsureLocalAPIToken liefert das Token der lokalen Schnittstelle; fehlt es, wird ein neues
// erzeugt. Die Rechte werden bei jedem Aufruf neu gesetzt (Leser können sich ändern).
func (s *Store) EnsureLocalAPIToken(c *Config) (string, error) {
	readers := platform.Readers{User: c.LocalAPI.AllowUser, Group: c.LocalAPI.AllowGroup}
	if b, err := s.readProtected(s.localAPIPath(), readers); err == nil {
		tok := strings.TrimSpace(string(b))
		if len(tok) >= 32 {
			if err := platform.SecureFile(s.localAPIPath(), readers); err != nil {
				return "", err
			}
			return tok, nil
		}
	}
	tok := RandomToken(32)
	if err := os.MkdirAll(s.Dirs.Config, 0o755); err != nil {
		return "", err
	}
	if err := platform.WriteSecretFile(s.localAPIPath(), []byte(tok+"\n"), readers); err != nil {
		return "", err
	}
	return tok, nil
}

// ReadLocalAPIToken liest das Token der lokalen Schnittstelle (für die CLI).
func (s *Store) ReadLocalAPIToken() (string, error) {
	b, err := os.ReadFile(s.localAPIPath())
	if err != nil {
		return "", err
	}
	return strings.TrimSpace(string(b)), nil
}

// APIBase liefert die Basis-URL der API (…/api/v1) zu einer Server-URL.
func APIBase(serverURL string) string {
	return strings.TrimRight(serverURL, "/") + "/api/v1"
}

// NormalizeServerURL prüft und vereinheitlicht eine Server-URL (https, ohne Pfad am Ende). http nur für
// einen Server auf diesem Rechner (Entwicklung, Tests) – Token und Backup-Passwort laufen über diese
// Verbindung.
func NormalizeServerURL(raw string) (string, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return "", ErrNoServer
	}
	if !strings.Contains(raw, "://") {
		raw = "https://" + raw
	}
	u, err := url.Parse(raw)
	if err != nil || u.Host == "" {
		return "", fmt.Errorf("invalid server URL %q", raw)
	}
	if u.Scheme != "https" && (u.Scheme != "http" || !IsLoopbackHost(u.Hostname())) {
		return "", fmt.Errorf("invalid server URL %q (https only)", raw)
	}
	if u.User != nil {
		return "", fmt.Errorf("invalid server URL %q (without user info)", raw)
	}
	u.Path = strings.TrimSuffix(strings.TrimSuffix(u.Path, "/"), "/api/v1")
	u.RawQuery, u.Fragment = "", ""
	return strings.TrimRight(u.String(), "/"), nil
}

// IsLoopbackHost meldet, ob h dieser Rechner ist (localhost, 127.0.0.0/8, ::1).
func IsLoopbackHost(h string) bool {
	if strings.EqualFold(h, "localhost") {
		return true
	}
	ip := net.ParseIP(h)
	return ip != nil && ip.IsLoopback()
}

// NewUUID erzeugt eine zufällige UUID (Version 4).
func NewUUID() string {
	var b [16]byte
	_, _ = rand.Read(b[:])
	b[6] = b[6]&0x0f | 0x40
	b[8] = b[8]&0x3f | 0x80
	h := hex.EncodeToString(b[:])
	return h[0:8] + "-" + h[8:12] + "-" + h[12:16] + "-" + h[16:20] + "-" + h[20:32]
}

// RandomToken liefert n Zufallsbytes als Hex.
func RandomToken(n int) string {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}
