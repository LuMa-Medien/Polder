package agent

import (
	"errors"
	"os"
	"path/filepath"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/filesync"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/restic"
	"github.com/LuMa-Medien/polder/client/internal/restore"
)

// restoreGuard begrenzt Wiederherstellungen über die lokale Schnittstelle. Ist die Oberfläche einem
// Benutzer (bzw. einer Gruppe) freigegeben, soll ihr Benutzer damit nicht mehr können als er selbst –
// sonst könnte er als root z. B. /etc aus einem Snapshot (auch eines anderen eigenen Geräts) überschreiben.
//   - Unix: restic läuft mit den Rechten des Benutzers der Oberfläche (bzw. des Besitzers des Zielordners,
//     wenn nur eine Gruppe freigegeben ist); Originalort nur mit --gui-user.
//   - Windows (kein Start als Benutzer): Ziel bzw. Originalorte müssen dem Benutzer gehören, kein
//     Systemordner, keine Junction; Originalort nur aus Snapshots dieses Geräts.
//
// Ohne Freigabe kann nur root/Administratoren die Schnittstelle nutzen – dann gibt es keine Grenze.
func (a *Agent) restoreGuard(req restore.Request) (*restic.RunAs, error) {
	a.mu.Lock()
	var readers platform.Readers
	var devID, devName string
	if a.cfg != nil {
		readers = platform.Readers{User: a.cfg.LocalAPI.AllowUser, Group: a.cfg.LocalAPI.AllowGroup}
		devID, devName = a.cfg.DeviceID, a.cfg.DeviceName
	}
	a.mu.Unlock()
	if !platform.IsElevated() || (readers.User == "" && readers.Group == "") {
		return nil, nil
	}
	if platformGOOS() == "windows" {
		return nil, a.checkRestoreTargets(req, readers, devID, devName)
	}
	name := readers.User
	if name == "" {
		if req.ToOriginal {
			return nil, errors.New("restoring to the original location from the app is only possible with \"polder-agent install-service --gui-user\"")
		}
		anc := existingAncestor(req.Target)
		if err := platform.CheckFolderOwner(anc, readers); err != nil {
			return nil, err
		}
		if name = platform.OwnerName(anc); name == "" {
			return nil, errors.New("Besitzer des Zielordners unbekannt")
		}
	}
	uid, gid, groups, err := platform.LookupUserIDs(name)
	if err != nil {
		return nil, err
	}
	if uid == 0 {
		return nil, errors.New("restoring from the app is not allowed as root")
	}
	return &restic.RunAs{UID: uid, GID: gid, Groups: groups}, nil
}

func (a *Agent) checkRestoreTargets(req restore.Request, readers platform.Readers, devID, devName string) error {
	var targets []string
	if req.ToOriginal {
		if req.Device != "" && req.Device != devID && !strings.EqualFold(req.Device, devName) {
			return errors.New("only snapshots of this device can be restored to the original location from the app")
		}
		for _, p := range req.Paths {
			t := restore.WindowsPath(strings.ReplaceAll(strings.TrimSpace(p), `\`, "/"))
			if t == "" {
				return errors.New("path " + p + " cannot be assigned to a drive")
			}
			targets = append(targets, t)
		}
	} else {
		targets = []string{req.Target}
	}
	for _, t := range targets {
		if err := filesync.CheckLocalPath(t, a.protectedDirs()...); err != nil {
			return err
		}
		anc := existingAncestor(t)
		if err := platform.CheckTrustedDir(anc); err != nil {
			return err
		}
		if err := platform.CheckFolderOwner(anc, readers); err != nil {
			return err
		}
	}
	return nil
}

// existingAncestor liefert p oder den nächsten vorhandenen Elternordner.
func existingAncestor(p string) string {
	p = filepath.Clean(p)
	for {
		if fi, err := os.Stat(p); err == nil && fi.IsDir() {
			return p
		}
		parent := filepath.Dir(p)
		if parent == p {
			return p
		}
		p = parent
	}
}
