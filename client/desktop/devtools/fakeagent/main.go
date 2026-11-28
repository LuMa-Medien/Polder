// fakeagent ist ein Nachbau der lokalen Schnittstelle des Dienstes (docs/AGENT-LOCAL-API.md) mit
// Beispieldaten – zum Entwickeln und Ausprobieren der Oberfläche ohne laufenden Dienst und Server:
//
//	export POLDER_AGENT_HOME=/tmp/polder-demo
//	go run ./devtools/fakeagent -scenario paired      # in einem Terminal
//	./build/bin/Polder\ Cloud                           # in einem zweiten (vorher: wails build -skipbindings)
//
// Szenarien: paired (Standard), backup (Sicherung läuft), unpaired (Kopplung durchspielen),
// nopassword (kein Backup-Passwort), offline (Server nicht erreichbar), error.
// Backup-Passwort im Demo: „demo1234“. Es werden keine echten Daten gelesen oder gesichert.
package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"log"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

type demo struct {
	mu       sync.Mutex
	platform string
	scenario string
	started  time.Time

	paired        bool
	pairStarted   time.Time
	pairing       bool
	unlockedUntil time.Time
	backupStart   time.Time // gesetzt = Sicherung läuft (simuliert)
	restores      []map[string]any
	restoreStart  map[string]time.Time
	syncFolders   []map[string]any
	locked        bool
}

func main() {
	addr := flag.String("addr", "127.0.0.1:47613", "Adresse")
	scenario := flag.String("scenario", "paired", "paired | backup | unpaired | nopassword | offline | error")
	plat := flag.String("platform", "windows", "windows | macos | linux")
	flag.Parse()

	home := os.Getenv("POLDER_AGENT_HOME")
	if home == "" {
		log.Fatal("POLDER_AGENT_HOME setzen (z. B. /tmp/polder-demo) – dort liegen Token und config.json der Demo")
	}
	cfg := filepath.Join(home, "config")
	if err := os.MkdirAll(cfg, 0o755); err != nil {
		log.Fatal(err)
	}
	token := "demo" + strings.Repeat("0123456789abcdef", 3) + "demo"
	_ = os.WriteFile(filepath.Join(cfg, "localapi.token"), []byte(token+"\n"), 0o600)
	_ = os.WriteFile(filepath.Join(cfg, "config.json"), []byte(fmt.Sprintf(`{"serverUrl":"https://cloud.example.org","localApi":{"addr":%q}}`, *addr)), 0o644)

	d := &demo{platform: *plat, scenario: *scenario, started: time.Now(), paired: *scenario != "unpaired", restoreStart: map[string]time.Time{}, locked: true}
	if *scenario == "backup" {
		d.backupStart = time.Now().Add(-40 * time.Second)
	}
	d.syncFolders = []map[string]any{{"id": "11111111-1111-4111-8111-111111111111", "localPath": d.path("Projekte"), "remoteFolderId": "aaaaaaaa-0000-4000-8000-000000000001", "paused": false}}

	mux := http.NewServeMux()
	d.routes(mux)
	ln, err := net.Listen("tcp", *addr)
	if err != nil {
		log.Fatal(err)
	}
	log.Printf("fakeagent (%s, %s) auf http://%s – Token-Datei %s", *scenario, *plat, *addr, filepath.Join(cfg, "localapi.token"))
	log.Fatal(http.Serve(ln, auth(token, mux)))
}

func auth(token string, next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer "+token {
			writeErr(w, 401, "unauthorized", "Token missing or wrong")
			return
		}
		if r.Header.Get("Origin") != "" {
			writeErr(w, 403, "forbidden", "Calls from a web page are not allowed")
			return
		}
		log.Printf("%s %s", r.Method, r.URL.RequestURI())
		next.ServeHTTP(w, r)
	})
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func writeErr(w http.ResponseWriter, status int, code, msg string) {
	writeJSON(w, status, map[string]any{"error": map[string]string{"code": code, "message": msg}})
}

func iso(t time.Time) string { return t.UTC().Format(time.RFC3339) }

func (d *demo) path(name string) string {
	switch d.platform {
	case "windows":
		return `C:\Users\Max\` + name
	case "macos":
		return "/Users/max/" + name
	}
	return "/home/max/" + name
}

func (d *demo) backupRunning() bool { return !d.backupStart.IsZero() }

func (d *demo) status() map[string]any {
	now := time.Now()
	pairing := d.pairStatus() // zuerst: kann „gekoppelt“ setzen
	state := "idle"
	var progress any
	running := d.backupRunning()
	if running {
		state = "backing_up"
		el := now.Sub(d.backupStart).Seconds()
		pct := min(99.0, el/90*100)
		progress = map[string]any{"percent": pct, "filesDone": int(pct * 50), "totalFiles": 5000, "bytesDone": int(pct * 4e7), "totalBytes": 4e9, "currentFile": d.path(`Dokumente\Steuer 2025\Belege\scan-0042.pdf`), "etaSeconds": 90 - el}
		if el >= 90 {
			d.backupStart = time.Time{}
			running = false
			state = "idle"
			progress = nil
		}
	}
	if d.scenario == "offline" {
		state = "idle"
	}
	for _, r := range d.restores {
		if r["state"] == "running" {
			state = "restoring"
		}
	}
	if d.scenario == "error" {
		state = "error"
	}
	d.advanceRestores()
	syncs := []map[string]any{}
	for _, f := range d.syncFolders {
		syncs = append(syncs, map[string]any{"id": f["id"], "localPath": f["localPath"], "remoteFolderId": f["remoteFolderId"], "state": "idle", "lastSyncAt": iso(now.Add(-4 * time.Minute)), "lastError": "", "currentFile": "", "trackedItems": 812, "pending": 0, "conflicts": 1,
			"lastStats": map[string]any{"uploaded": 2, "downloaded": 1, "deletedRemote": 0, "trashedLocal": 0, "foldersCreated": 0, "conflicts": 1, "deferred": 0, "warnings": []string{}}})
	}
	b := map[string]any{"running": running, "manual": false, "startedAt": nil, "progress": progress, "lastSuccessAt": iso(now.Add(-3 * time.Hour)), "lastRunAt": iso(now.Add(-3 * time.Hour)),
		"lastRunStatus": "success", "lastError": "", "lastSnapshotId": strings.Repeat("ab", 32), "failures": 0, "nextDueAt": iso(now.Add(21 * time.Hour)), "nextDueReason": "", "paused": false, "passwordMissing": d.scenario == "nopassword"}
	msg := any(nil)
	if d.scenario == "error" {
		msg = "Repository locked - please try again later"
	}
	st := map[string]any{
		"agentVersion": "v1.0.0-demo", "platform": d.platform, "paired": d.paired, "revoked": false,
		"serverUrl": "https://cloud.example.org", "deviceId": "dev-me", "deviceName": "Arbeits-PC", "userEmail": "max@example.org",
		"online": d.scenario != "offline", "lastContactAt": iso(now.Add(-20 * time.Second)), "state": state, "message": msg, "error": "",
		"backup": b, "sync": syncs, "restores": d.restoreList(),
		"restic":          map[string]any{"path": "restic", "version": "0.18.1", "error": ""},
		"pairing":         pairing,
		"settingsVersion": 3, "backupUnlocked": d.unlocked(), "backupUnlockedUntil": nil,
	}
	if !d.paired {
		st["deviceName"], st["userEmail"], st["deviceId"] = "", "", ""
	}
	if d.unlocked() {
		st["backupUnlockedUntil"] = iso(d.unlockedUntil)
	}
	if d.scenario == "offline" {
		st["error"] = "keine Verbindung zu cloud.example.org"
	}
	return st
}

func (d *demo) unlocked() bool { return !d.locked && time.Now().Before(d.unlockedUntil) }

func (d *demo) pairStatus() map[string]any {
	if !d.pairing {
		return map[string]any{"state": "none", "code": "", "url": "", "expiresAt": nil, "error": ""}
	}
	st := "pending"
	if time.Since(d.pairStarted) > 10*time.Second {
		st = "approved"
		d.paired, d.pairing = true, false
	}
	return map[string]any{"state": st, "code": "ABCD-2345", "url": "https://cloud.example.org/#/geraet-koppeln?code=ABCD-2345", "expiresAt": iso(d.pairStarted.Add(15 * time.Minute)), "error": ""}
}

func (d *demo) advanceRestores() {
	for _, r := range d.restores {
		if r["state"] != "running" {
			continue
		}
		id := r["id"].(string)
		el := time.Since(d.restoreStart[id]).Seconds()
		pct := min(100.0, el/12*100)
		r["progress"] = map[string]any{"percent": pct, "secondsElapsed": int(el), "totalFiles": 120, "filesRestored": int(pct * 1.2), "filesSkipped": 0, "totalBytes": 5e8, "bytesRestored": int(pct * 5e6), "bytesSkipped": 0}
		if el >= 12 {
			r["state"], r["finishedAt"] = "success", iso(time.Now())
		}
	}
}

func (d *demo) restoreList() []map[string]any {
	if d.restores == nil {
		return []map[string]any{}
	}
	return d.restores
}

var tree = map[string][]map[string]any{
	"/":                      {{"name": "C", "type": "dir"}, {"name": "D", "type": "dir"}},
	"/C":                     {{"name": "Users", "type": "dir"}, {"name": "Daten", "type": "dir"}},
	"/C/Users":               {{"name": "Max", "type": "dir"}},
	"/C/Users/Max":           {{"name": "Dokumente", "type": "dir"}, {"name": "Bilder", "type": "dir"}, {"name": "Projekte", "type": "dir"}, {"name": "notizen.txt", "type": "file", "size": 4096}},
	"/C/Users/Max/Dokumente": {{"name": "Steuer 2025", "type": "dir"}, {"name": "Lebenslauf.docx", "type": "file", "size": 183422}, {"name": "Vertrag.pdf", "type": "file", "size": 2481923}},
}

func (d *demo) routes(mux *http.ServeMux) {
	m := func(p string, fn func(w http.ResponseWriter, r *http.Request)) {
		mux.HandleFunc(p, func(w http.ResponseWriter, r *http.Request) {
			d.mu.Lock()
			defer d.mu.Unlock()
			fn(w, r)
		})
	}
	needUnlock := func(w http.ResponseWriter) bool {
		if !d.unlocked() {
			writeErr(w, 403, "backup_locked", "Backups are locked - please unlock them with the backup password")
			return false
		}
		d.unlockedUntil = time.Now().Add(15 * time.Minute)
		return true
	}
	m("GET /v1/status", func(w http.ResponseWriter, r *http.Request) { writeJSON(w, 200, d.status()) })
	m("GET /v1/logs", func(w http.ResponseWriter, r *http.Request) {
		lines := []string{}
		for i := 0; i < 30; i++ {
			lines = append(lines, fmt.Sprintf("time=%s level=INFO msg=\"Heartbeat\" settingsVersion=3 n=%d", iso(time.Now().Add(-time.Duration(30-i)*time.Minute)), i))
		}
		writeJSON(w, 200, map[string]any{"lines": lines})
	})
	m("GET /v1/pair", func(w http.ResponseWriter, r *http.Request) { writeJSON(w, 200, d.pairStatus()) })
	m("POST /v1/pair", func(w http.ResponseWriter, r *http.Request) {
		if d.paired {
			var b struct{ Force bool }
			_ = json.NewDecoder(r.Body).Decode(&b)
			if !b.Force {
				writeErr(w, 409, "already_paired", "This device is already paired")
				return
			}
		}
		d.pairing, d.pairStarted = true, time.Now()
		writeJSON(w, 201, d.pairStatus())
	})
	m("DELETE /v1/pair", func(w http.ResponseWriter, r *http.Request) { d.pairing = false; w.WriteHeader(204) })
	m("POST /v1/backup/now", func(w http.ResponseWriter, r *http.Request) {
		if d.backupRunning() {
			writeErr(w, 409, "backup_running", "A backup is already running")
			return
		}
		d.backupStart = time.Now()
		writeJSON(w, 202, map[string]bool{"accepted": true})
	})
	m("POST /v1/backup/cancel", func(w http.ResponseWriter, r *http.Request) {
		if !d.backupRunning() {
			writeErr(w, 409, "not_running", "No backup is running")
			return
		}
		d.backupStart = time.Time{}
		writeJSON(w, 202, map[string]bool{"accepted": true})
	})
	m("POST /v1/sync/now", func(w http.ResponseWriter, r *http.Request) { writeJSON(w, 202, map[string]bool{"accepted": true}) })
	m("GET /v1/settings", func(w http.ResponseWriter, r *http.Request) {
		writeJSON(w, 200, map[string]any{"device": map[string]any{"id": "dev-me", "name": "Arbeits-PC", "kind": "desktop", "platform": d.platform},
			"settings": map[string]any{"paused": false, "intervalHours": 24, "window": map[string]string{"from": "01:00", "to": "06:00"}, "uploadLimitKBps": 2048, "downloadLimitKBps": 0, "onlyOnAC": true, "scope": "computer",
				"includePaths": []string{}, "excludePatterns": []string{"*.iso", d.path("Downloads")}, "excludeLargerThanMB": 0, "databaseDumps": false,
				"retention": map[string]int{"keepWithinDays": 14, "dailyDays": 90, "weeklyDays": 365, "monthlyDays": 1825}, "syncFolders": d.syncFolders},
			"settingsVersion": 3, "passwordSet": d.scenario != "nopassword", "webUrl": "https://cloud.example.org/#/geraete/dev-me"})
	})
	// 360°-Videos vorbereiten: Demo mit laufendem Auftrag (Fortschritt aus der Uhrzeit)
	proxyLocal := map[string]any{}
	proxyView := func() map[string]any {
		on := proxyLocal["enabled"] != false
		st := map[string]any{"state": "off", "reason": "Auf diesem PC ausgeschaltet", "job": nil, "doneCount": 2,
			"lastDone": map[string]any{"name": "VID_20260501_093000_00_004.insv", "at": iso(time.Now().Add(-2 * time.Hour))},
			"ffmpeg":   map[string]any{"version": "8.1.2-essentials_build-www.gyan.dev", "source": "download", "encoder": "h264_nvenc"},
			"settings": map[string]any{"enabled": on, "window": map[string]string{"from": "22:00", "to": "07:00"}, "onlyOnAC": true}}
		if on {
			st["state"], st["reason"] = "working", ""
			st["job"] = map[string]any{"jobId": "j1", "name": "VID_20260501_100000_00_001.insv", "size": 27 << 30, "phase": "encode",
				"percent": float64(time.Now().Unix()%100) + 0.5, "encoder": "h264_nvenc", "startedAt": iso(time.Now().Add(-20 * time.Minute))}
		}
		return map[string]any{"available": true, "local": proxyLocal, "status": st,
			"server": map[string]any{"enabled": true, "window": map[string]string{"from": "22:00", "to": "07:00"}, "onlyOnAC": true}}
	}
	m("GET /v1/proxy-jobs", func(w http.ResponseWriter, r *http.Request) { writeJSON(w, 200, proxyView()) })
	m("POST /v1/proxy-jobs/settings", func(w http.ResponseWriter, r *http.Request) {
		var b map[string]any
		_ = json.NewDecoder(r.Body).Decode(&b)
		for k, v := range b {
			if v == nil {
				delete(proxyLocal, k)
			} else {
				proxyLocal[k] = v
			}
		}
		writeJSON(w, 200, proxyView())
	})
	m("GET /v1/sync/folders", func(w http.ResponseWriter, r *http.Request) {
		writeJSON(w, 200, map[string]any{"folders": d.syncFolders, "status": d.status()["sync"]})
	})
	m("POST /v1/sync/folders", func(w http.ResponseWriter, r *http.Request) {
		var b struct{ LocalPath, RemoteFolderID, RemotePath string }
		_ = json.NewDecoder(r.Body).Decode(&b)
		if b.LocalPath == "" {
			writeErr(w, 422, "validation_failed", "localPath fehlt")
			return
		}
		for _, f := range d.syncFolders {
			if f["localPath"] == b.LocalPath {
				writeErr(w, 422, "failed", "This folder is already being synced")
				return
			}
		}
		f := map[string]any{"id": fmt.Sprintf("22222222-2222-4222-8222-%012d", len(d.syncFolders)), "localPath": b.LocalPath, "remoteFolderId": "aaaaaaaa-0000-4000-8000-000000000002", "paused": false}
		d.syncFolders = append(d.syncFolders, f)
		writeJSON(w, 201, f)
	})
	m("DELETE /v1/sync/folders/{id}", func(w http.ResponseWriter, r *http.Request) {
		keep := d.syncFolders[:0]
		for _, f := range d.syncFolders {
			if f["id"] != r.PathValue("id") {
				keep = append(keep, f)
			}
		}
		d.syncFolders = keep
		w.WriteHeader(204)
	})
	m("GET /v1/remote/folders/{id}", func(w http.ResponseWriter, r *http.Request) {
		id := r.PathValue("id")
		node := func(id, name string) map[string]any { return map[string]any{"id": id, "name": name, "kind": "folder"} }
		switch id {
		case "root":
			writeJSON(w, 200, map[string]any{"folder": nil, "path": []any{}, "items": []any{node("aaaaaaaa-0000-4000-8000-000000000001", "Laptop"), node("aaaaaaaa-0000-4000-8000-000000000003", "Fotos")}})
		case "aaaaaaaa-0000-4000-8000-000000000001":
			writeJSON(w, 200, map[string]any{"folder": node(id, "Laptop"), "path": []any{map[string]string{"id": id, "name": "Laptop"}}, "items": []any{node("aaaaaaaa-0000-4000-8000-000000000002", "Projekte")}})
		case "aaaaaaaa-0000-4000-8000-000000000002":
			writeJSON(w, 200, map[string]any{"folder": node(id, "Projekte"), "path": []any{map[string]string{"id": "aaaaaaaa-0000-4000-8000-000000000001", "name": "Laptop"}, map[string]string{"id": id, "name": "Projekte"}}, "items": []any{}})
		default:
			writeErr(w, 404, "not_found", "Folder not found")
		}
	})

	m("GET /v1/backup/unlock", func(w http.ResponseWriter, r *http.Request) {
		writeJSON(w, 200, map[string]any{"unlocked": d.unlocked(), "unlockedUntil": nil})
	})
	m("POST /v1/backup/unlock", func(w http.ResponseWriter, r *http.Request) {
		var b struct{ Password string }
		_ = json.NewDecoder(r.Body).Decode(&b)
		switch {
		case d.scenario == "nopassword":
			writeErr(w, 422, "failed", "Backup password not set yet")
		case b.Password == "":
			writeErr(w, 422, "validation_failed", "Passwort fehlt")
		case b.Password != "demo1234":
			writeErr(w, 403, "wrong_password", "Das Backup-Passwort ist falsch")
		default:
			d.locked, d.unlockedUntil = false, time.Now().Add(15*time.Minute)
			writeJSON(w, 200, map[string]any{"unlocked": true, "unlockedUntil": iso(d.unlockedUntil)})
		}
	})
	m("POST /v1/backup/lock", func(w http.ResponseWriter, r *http.Request) { d.locked = true; w.WriteHeader(204) })

	m("GET /v1/devices", func(w http.ResponseWriter, r *http.Request) {
		if !needUnlock(w) {
			return
		}
		dev := func(id, name, kind, plat string, revoked bool) map[string]any {
			x := map[string]any{"id": id, "type": "agent", "name": name, "kind": kind, "platform": plat, "online": true, "revokedAt": nil,
				"backup": map[string]any{"repoId": "repo-" + id, "lastSuccessAt": iso(time.Now().Add(-5 * time.Hour)), "lastRunStatus": "success", "snapshotCount": 24}}
			if revoked {
				x["revokedAt"] = iso(time.Now().Add(-90 * 24 * time.Hour))
			}
			return x
		}
		writeJSON(w, 200, map[string]any{"currentDeviceId": "dev-me", "devices": []any{dev("dev-me", "Arbeits-PC", "desktop", d.platform, false), dev("dev-old", "Alter Laptop", "desktop", "windows", true), dev("dev-srv", "Webserver", "server", "linux", false)}})
	})
	m("GET /v1/devices/{id}/snapshots", func(w http.ResponseWriter, r *http.Request) {
		if !needUnlock(w) {
			return
		}
		snaps := []any{}
		for i := 0; i < 24; i++ {
			t := time.Now().Add(-time.Duration(i*17+2) * time.Hour)
			id := fmt.Sprintf("%02x", i+10)
			snaps = append(snaps, map[string]any{"id": strings.Repeat(id, 32), "shortId": strings.Repeat(id, 4), "time": iso(t), "hostname": "Arbeits-PC", "paths": []string{"C:\\"}, "tags": []string{"luma"},
				"summary": map[string]any{"filesNew": 3, "filesChanged": 10, "dataAdded": 123456, "totalFilesProcessed": 241000 + i*13, "totalBytesProcessed": 3.2e11}})
		}
		writeJSON(w, 200, map[string]any{"device": "Arbeits-PC", "snapshots": snaps})
	})
	m("GET /v1/devices/{id}/snapshots/{sid}/ls", func(w http.ResponseWriter, r *http.Request) {
		if !needUnlock(w) {
			return
		}
		p := strings.TrimSuffix(r.URL.Query().Get("path"), "/")
		if p == "" {
			p = "/"
		}
		src := tree[p]
		out := []map[string]any{}
		for _, e := range src {
			c := map[string]any{"name": e["name"], "type": e["type"], "size": 0, "mtime": iso(time.Now().Add(-72 * time.Hour)), "path": strings.TrimSuffix(p, "/") + "/" + e["name"].(string)}
			if s, ok := e["size"]; ok {
				c["size"] = s
			}
			out = append(out, c)
		}
		writeJSON(w, 200, map[string]any{"path": p, "entries": out})
	})
	// Versionen einer Datei: drei Stände über die 24 Zeitpunkte von oben (neueste zuerst)
	m("GET /v1/devices/{id}/versions", func(w http.ResponseWriter, r *http.Request) {
		if !needUnlock(w) {
			return
		}
		snap := func(i int) (string, string) {
			return strings.Repeat(fmt.Sprintf("%02x", i+10), 32), iso(time.Now().Add(-time.Duration(i*17+2) * time.Hour))
		}
		version := func(newest, oldest int, size int, current bool) map[string]any {
			id, t := snap(newest)
			first, from := snap(oldest)
			return map[string]any{"snapshotId": id, "time": t, "firstSnapshotId": first, "from": from, "until": t,
				"snapshotCount": oldest - newest + 1, "mtime": from, "size": size, "current": current}
		}
		latest, latestTime := snap(0)
		writeJSON(w, 200, map[string]any{"path": r.URL.Query().Get("path"), "latestSnapshotId": latest, "latestSnapshotTime": latestTime,
			"snapshotsSearched": 24, "deletedInLatest": false, "deletedSince": nil, "truncated": false,
			"versions": []any{version(0, 2, 48213, true), version(3, 9, 47110, false), version(10, 23, 12034, false)}})
	})
	m("POST /v1/restores", func(w http.ResponseWriter, r *http.Request) {
		if !needUnlock(w) {
			return
		}
		var req map[string]any
		_ = json.NewDecoder(r.Body).Decode(&req)
		id := fmt.Sprintf("33333333-3333-4333-8333-%012d", len(d.restores))
		job := map[string]any{"id": id, "state": "running", "request": req, "snapshotId": req["snapshotId"], "progress": nil, "startedAt": iso(time.Now()), "finishedAt": nil, "error": "", "errors": []string{}}
		d.restores = append(d.restores, job)
		d.restoreStart[id] = time.Now()
		writeJSON(w, 202, job)
	})
	m("GET /v1/restores", func(w http.ResponseWriter, r *http.Request) {
		if needUnlock(w) {
			writeJSON(w, 200, map[string]any{"restores": d.restoreList()})
		}
	})
	m("POST /v1/restores/{id}/cancel", func(w http.ResponseWriter, r *http.Request) {
		if !needUnlock(w) {
			return
		}
		for _, j := range d.restores {
			if j["id"] == r.PathValue("id") && j["state"] == "running" {
				j["state"], j["finishedAt"] = "cancelled", iso(time.Now())
			}
		}
		writeJSON(w, 202, map[string]bool{"accepted": true})
	})
}
