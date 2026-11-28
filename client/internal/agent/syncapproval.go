package agent

import (
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/filesync"
)

// Sicherheitsmodell der Sync-Ordner (docs/KONZEPT-DATEIEN-BACKUP.md „Sicherheitsmodell Agent ↔ Cloud“):
// Der Agent läuft als root/SYSTEM und schreibt beim Sync in den lokalen Ordner. Ein Paar, das allein der
// Server (settings.syncFolders) vorgibt, könnte auf Autostart-, System- oder Konfigurationsordner zeigen
// – das wäre Codeausführung durch einen übernommenen Server oder eine gestohlene Web-Sitzung. Deshalb
// wendet der Agent nur Paare an, die lokal freigegeben sind (config.SyncApprovals): ID, lokaler Ordner
// und Zielordner müssen übereinstimmen. Der Server kann Paare pausieren und entfernen, aber keine
// hinzufügen und keine Pfade ändern.

// approvalPending: so lange darf eine neue Freigabe in der Liste des Servers fehlen (PATCH läuft noch).
const approvalPending = 15 * time.Minute

// DeviceKind liefert die lokal festgelegte Geräteart (desktop | server). Ohne Angabe (noch nicht
// gekoppelt) die abgeleitete – im Zweifel „server“.
func (a *Agent) DeviceKind() string {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.cfg != nil && (a.cfg.DeviceKind == config.KindDesktop || a.cfg.DeviceKind == config.KindServer) {
		return a.cfg.DeviceKind
	}
	return config.DeriveKind(platformGOOS(), a.cfg, filesync.HasState(a.Dirs.Data))
}

// ApprovedSyncFolders gleicht die Paare des Servers mit den lokalen Freigaben ab und liefert nur die
// freigegebenen – mit lokalem Ordner und Zielordner aus der Freigabe, „pausiert“ vom Server. Nebenbei:
//   - vom Server bestätigte Freigaben werden markiert; fehlt eine bestätigte später in der Liste des
//     Servers (im Web entfernt), verfällt sie;
//   - Bestandsinstallationen (vor dieser Version, ohne sync-approved.json) übernehmen einmalig die Paare,
//     die schon auf diesem Gerät liefen (Zustandsdatei mit gleichem Zielordner) und die lokalen Regeln
//     erfüllen (checkLocalSyncPath).
//
// Auf Servern (lokale Geräteart) gibt es keine Sync-Ordner. Bei Fehlern: keine Paare.
func (a *Agent) ApprovedSyncFolders(server []api.SyncFolder) []api.SyncFolder {
	if a.DeviceKind() != config.KindDesktop {
		return nil
	}
	a.mu.Lock()
	devID := ""
	if a.cfg != nil {
		devID = a.cfg.DeviceID
	}
	a.mu.Unlock()
	var out []api.SyncFolder
	var ignored []api.SyncFolder
	_, err := a.Store.UpdateSyncApprovals(func(ap *config.SyncApprovals, exists bool) error {
		out, ignored = nil, nil
		changed := false
		if ap.DeviceID != devID {
			if exists && ap.DeviceID != "" {
				// anderes Gerät (neu gekoppelt): alte Freigaben gelten nicht, keine Übernahme
				*ap = config.SyncApprovals{DeviceID: devID, Migrated: true}
			} else {
				ap.DeviceID = devID
			}
			changed = true
		}
		if !ap.Migrated {
			for _, f := range server {
				if ap.Find(f.ID) == nil && a.migratable(f) {
					ap.Pairs = append(ap.Pairs, config.SyncApproval{ID: f.ID, LocalPath: f.LocalPath, RemoteFolderID: f.RemoteFolderID,
						ApprovedAt: time.Now().UTC(), Source: "migrated", Confirmed: true})
					a.Log.Info("Bestehendes Sync-Paar lokal übernommen", "paar", f.ID, "lokal", f.LocalPath)
				}
			}
			ap.Migrated = true
			changed = true
		}
		seen := map[string]bool{}
		for _, f := range server {
			p := ap.Find(f.ID)
			if p == nil || !samePath(p.LocalPath, f.LocalPath) || p.RemoteFolderID != f.RemoteFolderID {
				ignored = append(ignored, f)
				continue
			}
			seen[p.ID] = true
			if !p.Confirmed {
				p.Confirmed = true
				changed = true
			}
			out = append(out, api.SyncFolder{ID: p.ID, LocalPath: p.LocalPath, RemoteFolderID: p.RemoteFolderID, Paused: f.Paused})
		}
		kept := ap.Pairs[:0]
		for _, p := range ap.Pairs {
			if !seen[p.ID] && (p.Confirmed || time.Since(p.ApprovedAt) > approvalPending) {
				a.Log.Info("Sync-Paar beim Server entfernt – lokale Freigabe verfällt", "paar", p.ID, "lokal", p.LocalPath)
				changed = true
				continue
			}
			kept = append(kept, p)
		}
		ap.Pairs = kept
		if !changed {
			return config.ErrNoChange
		}
		return nil
	})
	if err != nil {
		a.Log.Error("Freigaben der Sync-Ordner nicht lesbar – kein Sync", "err", err)
		return nil
	}
	a.noteIgnored(ignored)
	return out
}

// noteIgnored protokolliert Paare des Servers ohne lokale Freigabe (je Paar einmal).
func (a *Agent) noteIgnored(list []api.SyncFolder) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.ignoredSync == nil {
		a.ignoredSync = map[string]string{}
	}
	for _, f := range list {
		key := f.LocalPath + "\x00" + f.RemoteFolderID
		if a.ignoredSync[f.ID] == key {
			continue
		}
		a.ignoredSync[f.ID] = key
		a.Log.Warn("Sync-Paar vom Server ohne lokale Freigabe ignoriert (Sync-Ordner nur in der Desktop-App anlegen)",
			"paar", f.ID, "lokal", f.LocalPath)
	}
}

// migratable: Darf ein Paar des Servers bei der einmaligen Übernahme freigegeben werden? Es muss auf diesem
// Gerät schon gelaufen sein – Zustandsdatei im Datenverzeichnis des Agents (die kann nur der Agent selbst
// angelegt haben) mit demselben Zielordner und demselben lokalen Ordner (filesync.StateMatches) – und die
// lokalen Regeln erfüllen.
func (a *Agent) migratable(f api.SyncFolder) bool {
	if f.ID == "" || f.LocalPath == "" || f.RemoteFolderID == "" {
		return false
	}
	if !filesync.StateMatches(a.Dirs.Data, f.ID, f.RemoteFolderID, f.LocalPath) {
		return false
	}
	if err := a.checkLocalSyncPath(f.LocalPath); err != nil {
		a.Log.Warn("Bestehendes Sync-Paar nicht übernommen", "paar", f.ID, "lokal", f.LocalPath, "grund", err)
		return false
	}
	return true
}

// approveSyncFolder legt die lokale Freigabe eines neuen Paars an.
func (a *Agent) approveSyncFolder(f api.SyncFolder) error {
	a.mu.Lock()
	devID := ""
	if a.cfg != nil {
		devID = a.cfg.DeviceID
	}
	a.mu.Unlock()
	_, err := a.Store.UpdateSyncApprovals(func(ap *config.SyncApprovals, exists bool) error {
		if ap.DeviceID != devID {
			if exists && ap.DeviceID != "" {
				*ap = config.SyncApprovals{DeviceID: devID, Migrated: true}
			} else {
				ap.DeviceID = devID
			}
		}
		ap.Remove(f.ID)
		ap.Pairs = append(ap.Pairs, config.SyncApproval{ID: f.ID, LocalPath: f.LocalPath, RemoteFolderID: f.RemoteFolderID,
			ApprovedAt: time.Now().UTC(), Source: "local"})
		return nil
	})
	return err
}

// revokeSyncApproval entfernt eine lokale Freigabe; true = es gab sie.
func (a *Agent) revokeSyncApproval(id string) bool {
	found := false
	_, err := a.Store.UpdateSyncApprovals(func(ap *config.SyncApprovals, _ bool) error {
		if found = ap.Remove(id); !found {
			return config.ErrNoChange
		}
		return nil
	})
	if err != nil {
		a.Log.Warn("Freigabe des Sync-Ordners nicht entfernbar", "paar", id, "err", err)
	}
	return found
}

// applyApproved wendet die zuletzt geladenen Paare erneut an (nach Entfernen einer Freigabe ohne Server).
func (a *Agent) applyApproved() {
	a.fetchMu.Lock()
	defer a.fetchMu.Unlock()
	ac := a.AgentConfig()
	sm := a.syncManager()
	if ac == nil || sm == nil {
		return
	}
	s := ac.Settings.Normalized()
	sm.Apply(a.ApprovedSyncFolders(s.SyncFolders), s.UploadLimitKBps, s.DownloadLimitKBps)
}

func approvedPaths(ap *config.SyncApprovals) []string {
	if ap == nil {
		return nil
	}
	out := make([]string, 0, len(ap.Pairs))
	for _, p := range ap.Pairs {
		out = append(out, p.LocalPath)
	}
	return out
}
