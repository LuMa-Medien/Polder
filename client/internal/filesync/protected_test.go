package filesync

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestBlockedReason(t *testing.T) {
	cases := []struct {
		goos, root, key string
		blocked         bool
	}{
		// Windows: „Dokumente“ als Sync-Ordner
		{"windows", `C:\Users\Max\Documents`, "WindowsPowerShell/Microsoft.PowerShell_profile.ps1", true},
		{"windows", `C:\Users\Max\Documents`, "windowspowershell/PROFILE.PS1", true},
		{"windows", `C:\Users\Max\Documents`, "PowerShell/Microsoft.VSCode_profile.ps1", true},
		{"windows", `C:\Users\Max\Documents`, "PowerShell/Modules/Evil/Evil.psm1", true},
		{"windows", `C:\Users\Max\Documents`, "WindowsPowerShell/Notizen.txt", false},
		{"windows", `C:\Users\Max\Documents`, "WindowsPowerShell", false},
		// Sync-Ordner liegt selbst im Profil-Ordner
		{"windows", `C:\Users\Max\Documents\WindowsPowerShell`, "profile.ps1", true},
		{"windows", `C:\Users\Max\Documents`, "Projekt/.git/hooks/pre-commit", true},
		{"windows", `C:\Users\Max\Documents`, "Projekt/.GIT/config", true},
		{"windows", `C:\Users\Max\Documents`, "Projekt/.git", true},
		{"windows", `C:\Users\Max\Documents`, "Projekt/GIT~1/hooks/pre-commit", true},
		{"windows", `C:\Users\Max\Documents`, "Projekt/.vscode/tasks.json", true},
		{"windows", `C:\Users\Max\Documents`, "Projekt/.VSCode/Settings.json", true},
		{"windows", `C:\Users\Max\Documents`, "Projekt/.idea/runConfigurations/x.xml", true},
		{"windows", `C:\Users\Max\Documents`, "Bilder/Desktop.ini", true},
		{"windows", `C:\Users\Max\Documents`, "autorun.inf", true},
		{"windows", `C:\Users\Max\Documents`, "Ordner/Start.LNK", true},
		{"windows", `C:\Users\Max\Documents`, "Ordner/Seite.url", true},
		{"windows", `C:\Users\Max\Documents`, "Ordner/x.scf", true},
		{"windows", `C:\Users\Max\Documents`, "Ordner/Bib.library-ms", true},
		{"windows", `C:\Users\Max\Documents`, "Ordner/Suche.searchConnector-ms", true},
		{"windows", `C:\Users\Max\Documents`, "Ordner/Bericht.docx", false},
		{"windows", `C:\Users\Max\Documents`, "Ordner/gitignore.txt", false},
		// Linux/macOS
		{"linux", "/home/max/Projekte", "app/.git/hooks/post-checkout", true},
		{"linux", "/home/max/Projekte", "app/.hg/hgrc", true},
		{"linux", "/home/max/Projekte", "app/.envrc", true},
		{"linux", "/home/max/Projekte", "app/.direnv/x", true},
		{"linux", "/home/max/Projekte", "app/.vscode/settings.json", true},
		{"linux", "/home/max/Projekte", ".bashrc", true},
		{"linux", "/home/max/Projekte", ".config/autostart/x.desktop", true},
		{"linux", "/home/max/Projekte", ".ssh/authorized_keys", true},
		{"linux", "/home/max/Projekte", "app/.bashrc", false}, // nur direkt im Sync-Ordner
		{"linux", "/home/max/Projekte", "app/.gitignore", false},
		{"linux", "/home/max/Projekte", "Start.lnk", false},    // Explorer-Dateien nur unter Windows
		{"linux", "/home/max/Projekte", "backup~1.txt", false}, // Kurznamen nur unter Windows
		{"linux", "/home/max/repo/.git", "hooks/pre-commit", true},
		{"darwin", "/Users/max/Documents", "app/.g\u200cit/hooks/pre-commit", true},
		{"darwin", "/Users/max/Documents", "Library/LaunchAgents/x.plist", true},
	}
	for _, c := range cases {
		got := blockedReason(c.goos, c.root, c.key) != ""
		if got != c.blocked {
			t.Errorf("%s %s %s: gesperrt=%v, erwartet %v", c.goos, c.root, c.key, got, c.blocked)
		}
	}
}

// Downloads an geschützte Orte unterbleiben (als Hinweis gemeldet); vorhandene lokale Dateien werden weiter
// hochgeladen und bei beidseitiger Änderung nicht überschrieben.
func TestProtectedPathsNotDownloaded(t *testing.T) {
	h := newHarness(t)
	h.write("app/.vscode/settings.json", "lokal v1")
	h.write("app/main.go", "package main")
	h.srv.PutFile(h.rootID, "app/.git/hooks/pre-commit", []byte("#!/bin/sh\nboese"), time.Now())
	h.srv.PutFile(h.rootID, "app/.envrc", []byte("boese"), time.Now())
	h.srv.PutFile(h.rootID, "app/.IDEA/workspace.xml", []byte("<x/>"), time.Now())
	h.srv.PutFile(h.rootID, "app/readme.md", []byte("harmlos"), time.Now())

	st := h.pass()
	if st.Blocked != 3 || st.Downloaded != 1 || st.Uploaded != 2 {
		t.Fatalf("Stats: %+v", st)
	}
	for _, p := range []string{"app/.git", "app/.envrc", "app/.IDEA", "app/.idea"} {
		if _, err := os.Lstat(filepath.Join(h.root, filepath.FromSlash(p))); err == nil {
			t.Fatalf("%s lokal angelegt: %v", p, h.localTree())
		}
	}
	if c, _ := h.read("app/readme.md"); c != "harmlos" {
		t.Fatalf("readme %q", c)
	}
	if c, ok := h.remoteContent("app/.vscode/settings.json"); !ok || c != "lokal v1" {
		t.Fatalf("lokale Datei nicht hochgeladen: %q %v", c, ok)
	}
	// je übersprungenem Ordner ein Hinweis (nicht für jede Datei darin)
	joined := strings.Join(st.Warnings, "\n")
	if !strings.Contains(joined, "app/.git") || !strings.Contains(joined, "app/.envrc") || strings.Contains(joined, "app/.git/hooks") {
		t.Fatalf("Hinweise: %v", st.Warnings)
	}

	// Fernänderung an einer geschützten, lokal vorhandenen Datei: nicht überschreiben
	h.srv.PutFile(h.rootID, "app/.vscode/settings.json", []byte("fern boese"), time.Now())
	st = h.pass()
	if st.Downloaded != 0 || st.Blocked != 4 {
		t.Fatalf("Stats: %+v", st)
	}
	if c, _ := h.read("app/.vscode/settings.json"); c != "lokal v1" {
		t.Fatalf("überschrieben: %q", c)
	}
	// beide Seiten geändert: lokale Fassung wird neue Version, keine Konfliktkopie, kein Download
	h.write("app/.vscode/settings.json", "lokal version 2")
	st = h.pass()
	if st.Conflicts != 0 || st.Downloaded != 0 || st.Uploaded != 1 {
		t.Fatalf("Stats: %+v", st)
	}
	if c, _ := h.read("app/.vscode/settings.json"); c != "lokal version 2" {
		t.Fatalf("lokal %q", c)
	}
	if c, _ := h.remoteContent("app/.vscode/settings.json"); c != "lokal version 2" {
		t.Fatalf("fern %q", c)
	}
	for _, p := range h.localTree() {
		if strings.Contains(p, "Konflikt") {
			t.Fatalf("Konfliktkopie angelegt: %v", h.localTree())
		}
	}
}
