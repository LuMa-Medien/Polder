package config

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/platform"
)

// SyncApproval ist ein lokal freigegebenes Sync-Paar. Nur solche Paare wendet der Agent an: Der Server
// (settings.syncFolders) kann Paare pausieren oder entfernen, aber keine hinzufügen und weder den lokalen
// Ordner noch den Zielordner ändern. Angelegt werden Freigaben nur über die lokale Schnittstelle
// (Desktop-Oberfläche) bzw. die Kommandozeile als root/Administrator.
type SyncApproval struct {
	ID             string    `json:"id"`
	LocalPath      string    `json:"localPath"`
	RemoteFolderID string    `json:"remoteFolderId"`
	ApprovedAt     time.Time `json:"approvedAt"`
	// Source: local (Oberfläche/Kommandozeile) | migrated (einmalig übernommenes Bestandspaar)
	Source string `json:"source"`
	// Confirmed: der Server hat das Paar mindestens einmal geliefert. Erst danach heißt „fehlt in der Liste
	// des Servers“ entfernt – vorher kann das Speichern beim Server noch laufen.
	Confirmed bool `json:"confirmed,omitempty"`
}

// SyncApprovals ist der Inhalt von sync-approved.json (nur root/SYSTEM/Administratoren lesen und schreiben;
// die Pfade gehen andere Benutzer nichts an).
type SyncApprovals struct {
	// DeviceID: Freigaben gelten nur für dieses Gerät (nach neuer Kopplung verfallen sie).
	DeviceID string `json:"deviceId"`
	// Migrated: Bestandspaare wurden geprüft (einmalig nach dem Update, siehe agent.approvedFolders).
	Migrated bool           `json:"migrated"`
	Pairs    []SyncApproval `json:"pairs"`
}

// Find liefert die Freigabe mit der ID (nil = keine).
func (s *SyncApprovals) Find(id string) *SyncApproval {
	for i := range s.Pairs {
		if s.Pairs[i].ID == id {
			return &s.Pairs[i]
		}
	}
	return nil
}

// Remove entfernt die Freigabe mit der ID; false = gab es nicht.
func (s *SyncApprovals) Remove(id string) bool {
	for i := range s.Pairs {
		if s.Pairs[i].ID == id {
			s.Pairs = append(s.Pairs[:i], s.Pairs[i+1:]...)
			return true
		}
	}
	return false
}

func (s *Store) syncApprovalsPath() string { return filepath.Join(s.Dirs.Config, "sync-approved.json") }

// LoadSyncApprovals liest die Freigaben. exists = false: es gibt die Datei nicht (Installation vor dieser
// Version, noch nie gekoppelt) – dann ist das Ergebnis leer.
func (s *Store) LoadSyncApprovals() (a *SyncApprovals, exists bool, err error) {
	s.amu.Lock()
	defer s.amu.Unlock()
	return s.loadSyncApprovalsLocked()
}

func (s *Store) loadSyncApprovalsLocked() (*SyncApprovals, bool, error) {
	a := &SyncApprovals{}
	b, err := s.readProtected(s.syncApprovalsPath(), platform.Readers{})
	if errors.Is(err, fs.ErrNotExist) {
		return a, false, nil
	}
	if err != nil {
		return nil, false, err
	}
	if err := json.Unmarshal(b, a); err != nil {
		// Unlesbar: lieber keine Freigaben als irgendwelche (der Nutzer legt Sync-Ordner neu an)
		return &SyncApprovals{Migrated: true}, true, nil
	}
	return a, true, nil
}

// UpdateSyncApprovals lädt, ändert und speichert die Freigaben unter einer Sperre. fn bekommt exists wie
// LoadSyncApprovals; liefert fn errNoChange, wird nichts geschrieben.
func (s *Store) UpdateSyncApprovals(fn func(a *SyncApprovals, exists bool) error) (*SyncApprovals, error) {
	s.amu.Lock()
	defer s.amu.Unlock()
	a, exists, err := s.loadSyncApprovalsLocked()
	if err != nil {
		return nil, err
	}
	if err := fn(a, exists); err != nil {
		if errors.Is(err, ErrNoChange) {
			return a, nil
		}
		return nil, err
	}
	return a, s.saveSyncApprovalsLocked(a)
}

// ResetSyncApprovals beginnt nach einer Kopplung neu: keine Freigaben, keine Übernahme von Bestandspaaren
// (ein neues Gerät hat keine).
func (s *Store) ResetSyncApprovals(deviceID string) error {
	s.amu.Lock()
	defer s.amu.Unlock()
	return s.saveSyncApprovalsLocked(&SyncApprovals{DeviceID: deviceID, Migrated: true})
}

func (s *Store) saveSyncApprovalsLocked(a *SyncApprovals) error {
	if err := os.MkdirAll(s.Dirs.Config, 0o755); err != nil {
		return err
	}
	if a.Pairs == nil {
		a.Pairs = []SyncApproval{}
	}
	b, err := json.MarshalIndent(a, "", "  ")
	if err != nil {
		return err
	}
	if err := platform.WriteSecretFile(s.syncApprovalsPath(), append(b, '\n'), platform.Readers{}); err != nil {
		return fmt.Errorf("Freigaben der Sync-Ordner speichern: %w", err)
	}
	return nil
}

// ErrNoChange: UpdateSyncApprovals soll nichts schreiben.
var ErrNoChange = errors.New("keine Änderung")
