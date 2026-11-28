# polder-agent (Go)

Ein Programm für Windows, macOS und Linux: Dienst + Kommandozeile für **Geräte-Backups** (restic),
**Wiederherstellung** und **Datei-Sync** mit Polder. Konzept: `docs/KONZEPT-DATEIEN-BACKUP.md`
(Abschnitte 5 und 6), API-Vertrag: `docs/API.md`, lokale Schnittstelle für die Desktop-Oberfläche:
`docs/AGENT-LOCAL-API.md`, Betrieb auf Linux-Servern: `docs/BETRIEB.md` (Abschnitt 15).

## Aufbau

```
cmd/polder-agent/        Kommandozeile (pair, run, status, backup, snapshots, ls, restore, sync, logs, …)
internal/api           HTTP-Client für /api/v1 (Kopplung, Agent, Geräte, Dateien, Uploads mit Wiederaufnahme)
internal/config        config.json, Token (0600 bzw. ACL), localapi.token, Installations-ID
internal/pairing       Kopplung (Code, Polling alle 3 s, Token speichern; auch im Hintergrund)
internal/agent         Dienst: Heartbeat, Einstellungen, Befehle, Zeitplan, Backups, Sync, Wiederherstellung
internal/scheduler     Fälligkeit (Intervall, Zeitfenster, Netzteil, Pause, Wiederholung 15 min/1 h/4 h, Versatz je Gerät)
internal/loadguard     Lastschutz: Backup wartet bei hoher Last, Abbruch bei knappem Speicherplatz, niedrige Priorität
internal/backup        Backup-Lauf: Repo sicherstellen, Datenbanken, Paketlisten, restic backup, Ergebnis an den Server
internal/restic        restic-Aufrufe (Zugangsdaten nur über die Umgebung), JSON-Fortschritt, Exit-Codes
internal/excludes      Ausschlüsse je Betriebssystem (Konzept 5.4), Auswertung wie restic, OneDrive-Platzhalter (Windows)
internal/browse        Ordnerauswahl im Web: Unterordner, Laufwerke, Mountpunkte, eingebaute Ausschlüsse
internal/databases     MySQL/MariaDB/PostgreSQL: Erkennung, Bestand, Regeln, Dump je Datenbank als Strom an restic (nur lesend)
internal/dumps         Paketlisten (Linux, dpkg/apt-mark)
internal/restore       Snapshots/Zeitpunkte auflösen, restic restore, Wiederherstellungs-Jobs
internal/filesync      beidseitiger Datei-Sync (SQLite-Zustand, Drei-Wege-Abgleich, fsnotify, Papierkorb)
internal/localapi      lokale HTTP-Schnittstelle 127.0.0.1:47613 (Desktop-Oberfläche)
internal/proxyjobs     360°-Abspielversionen auf PCs: Auftrag holen (Lease), Original fortsetzbar laden, ffmpeg (niedrige Priorität, Windows: geprüfter Download), Upload
internal/service       systemd-Unit, launchd-Daemon, Windows-Dienst
internal/platform      Pfade, OS-Version, Netzteil, Dateirechte/ACL, Papierkorb, Besitzer
internal/logging       Protokoll auf stdout + rotierende Datei (10 MB × 5)
internal/ratelimit     Bandbreitenlimit für den Sync
internal/fakeserver    In-Memory-Nachbau der API für Tests (inkl. Weiterleitung zu rest-server)
desktop/               Desktop-Oberfläche „Polder“ (Wails, eigenes Go-Modul) mit Installern für Windows/macOS – siehe desktop/README.md
```

Abhängigkeiten (bewusst wenige, alle ohne CGO): `golang.org/x/sys`, `golang.org/x/text` (NFC),
`github.com/fsnotify/fsnotify`, `modernc.org/sqlite`. Die Versionen sind so gewählt, dass **Go 1.24**
genügt (Debian 13 `golang-go`), damit der Polder-Server die Linux-Programme selbst bauen kann.

## Entwickeln

```
cd client
go build ./cmd/polder-agent
go vet ./... && GOOS=windows go vet ./... && GOOS=darwin go vet ./...
go test -race ./...
scripts/build-all.sh            # alle fünf Ziele nach dist/ (+ .sha256)
```

Integrationstests gegen echtes restic + rest-server laufen, wenn beide im `PATH` oder in `~/go/bin` liegen
(sonst übersprungen):

```
go install github.com/restic/restic/cmd/restic@v0.18.0
go install github.com/restic/rest-server/cmd/rest-server@v0.14.0
```

Ohne root und ohne die Systemverzeichnisse: `POLDER_AGENT_HOME=/tmp/polder` setzen – Konfiguration, Daten und
Logs liegen dann unter `/tmp/polder/{config,data,log}`. Beispiel gegen einen Testserver:

```
export POLDER_AGENT_HOME=/tmp/polder
go run ./cmd/polder-agent pair --server https://test.example.org
go run ./cmd/polder-agent run
go run ./cmd/polder-agent status
```

Version setzen: `-ldflags "-X github.com/LuMa-Medien/polder/client/internal/version.Version=v1.2.3"` (CI und
`deploy/bin/polder-build-agent` nehmen `git describe`).

## Verzeichnisse

| | Konfiguration (`config.json`, `token`, `localapi.token`) | Daten (`state.json`, `sync/*.db`, `restic-cache/`, `excludes.txt`) | Logs |
|---|---|---|---|
| Linux | `/etc/polder-agent/` | `/var/lib/polder-agent/` | `/var/log/polder-agent/agent.log` (+ Journal) |
| macOS | `/Library/Application Support/Polder Agent/` | `…/Polder Agent/Daten/` | `/Library/Logs/Polder Agent/agent.log` |
| Windows | `%ProgramData%\Polder Agent\` | `%ProgramData%\Polder Agent\Daten\` | `%ProgramData%\Polder Agent\Logs\agent.log` |

`config.json` enthält keine Geheimnisse (`serverUrl`, `installationId`, `deviceId`, `deviceName`,
`resticPath`, `localApi`, `debug`). `token` ist nur für root bzw. SYSTEM/Administratoren lesbar.

## Verhalten (Kurzfassung)

- **Heartbeat** im Takt, den der Server vorgibt (`nextHeartbeatSeconds`, 1…300 s; im Ruhezustand 20 s,
  während der Ordnerauswahl im Web 1 s; ohne Vorgabe 20 s), während Backup/Sync/Wiederherstellung höchstens
  alle 10 s (Fortschritt und schnelle Reaktion auf `cancel`). Neue `settingsVersion`/`secretVersion` → `/agent/config` neu laden. Befehle
  (`backup_now`, `sync_now`, `cancel`) werden ausgeführt und quittiert; Quittungen werden bei
  Verbindungsfehlern nachgeholt, doppelt gelieferte Befehle nur einmal ausgeführt.
- **Offline-tolerant:** Ohne Server läuft der Dienst weiter und versucht es erneut; ein ungültiges Token
  (Gerät im Web entfernt) stoppt Backups und Sync, bis neu gekoppelt wird. Wartet ohne Token auf eine
  Kopplung (auch durch einen anderen Prozess, z. B. `polder-agent pair`).
- **Backup:** `restic` (Linux aus dem PATH, Windows/macOS neben der Programmdatei, `resticPath` überschreibt;
  mindestens 0.17). Repository über `POST /agent/repo`, `restic cat config` → ggf. `restic init` →
  `POST /agent/repo/initialized`. Umfang `computer`: Windows alle festen Laufwerke (VSS mit
  `--use-fs-snapshot`, wenn als Dienst/Administrator), macOS `/Users`, `/Applications`, `/Library`,
  `/private/etc`, `/usr/local`, `/opt`, Linux `/` plus weitere lokale Dateisysteme mit
  `--one-file-system`. Ausschlüsse: Server-`defaults` der Plattform (sonst eingebaute Liste) + überall
  `*.tmp`, `~$*`, `.DS_Store`, `Thumbs.db` + eigener Cache + Nutzer-Muster; `--exclude-caches`,
  `--exclude-if-present .nobackup`, `--exclude-larger-than`. Host = Gerätename, Tag `luma`.
  Exit-Code 3 (einzelne Dateien nicht lesbar) und Dump-Fehler → `warning`. „wrong password“ →
  Konfiguration einmal neu laden und erneut versuchen. Nach Abbruch beim nächsten Lauf `restic unlock`.
- **Datenbanken** (Linux, `docs/API.md` „Datenbanken“; nur lesen, keine Wiederherstellung): Instanzen über
  Sockets (`/run/mysqld/*.sock`, `/var/lib/mysql/mysql.sock`, `/tmp/mysql.sock`; sonst `127.0.0.1:3306`) bzw.
  `pg_lsclusters` (sonst Sockets in `/var/run/postgresql`, `127.0.0.1:5432`). IDs `mysql-default`,
  `mysql-<socket>`, `mysql-3306`, `postgresql-<port>`. Zugangsdaten: im Web hinterlegte zuerst, dann root
  über den Socket, `/etc/mysql/debian.cnf`, Plesk (`/etc/psa/.psa.shadow`, Benutzer `admin`), `/root/.my.cnf`;
  PostgreSQL als `postgres` (peer, `runuser`). Passwörter nur in temporären Dateien (0600, `<data>/db-tmp`,
  sofort gelöscht: `--defaults-file`, `PGPASSFILE`), nie in Argumenten oder im Protokoll. Bestand per
  Information-Schema/`pg_catalog` in nur lesenden Sitzungen (beim Start, nach jedem Backup, Befehl `db_scan`
  → `PUT /agent/databases`). Je Datenbank ein Snapshot: `restic backup --stdin-from-command polder-agent db-dump
  <Auftrag>` (Unterbefehl gibt erst die Tabellen mit Inhalt, dann die nur-Struktur-Tabellen aus; MySQL
  `--single-transaction --quick --skip-lock-tables …`, bei mysqldump von MySQL zusätzlich `--set-gtid-purged=OFF`;
  PostgreSQL ein `pg_dump` mit `--exclude-table-data`), dazu `_globals.sql` je Instanz. Letzte Inhalts-Dumps lokal
  in `<data>/db-content.json` und vom Server (`lastContentDump`). restic 0.18.0 kann keine Ordner in
  `--stdin-filename` (Fehler #5324) → Ausweichname `/luma-db_<instance>_<db>.sql` und Warnung; besser ≥ 0.18.1.
  `polder-agent db-scan [--json]` zeigt den Bestand dieses Rechners.
- **Ordnerauswahl** (Web „Was wird gesichert?“): `browseRequests` aus dem Heartbeat werden sofort und
  parallel beantwortet (höchstens 4 gleichzeitig, blockiert weder Heartbeat noch Backup;
  `POST /agent/browse/{id}`). Wurzeln: Windows die festen Laufwerke (`type: drive`), sonst `/`. Nur
  Ordner, symbolische Links/Junctions werden weder gelistet noch verfolgt; `hasChildren` aus einem
  `ReadDir` mit Grenze (Netzlaufwerke werden nicht angefasst). `defaultExcluded`/`excludeReason`: eingebaute
  Ausschlüsse (dieselben Muster wie beim Backup, ausgewertet wie restic), Mountpunkte, die das Backup
  nicht umfasst (Linux: aus `/proc/self/mounts`, z. B. `/mnt/storagebox`, CIFS/NFS → `type: mount`),
  und Ordner außerhalb der Sicherungswurzeln (macOS). Höchstens 5000 Einträge (`truncated`); Namen mit
  Steuerzeichen oder ungültigem UTF-8 entfallen.
- **Auswahl beim Backup** (`includePaths`/`excludePaths`, Festlegungen in `docs/API.md` „Ordnerauswahl“):
  `excludePaths` werden exakt (Platzhalter maskiert, `$` vor restics Variablen-Ersetzung geschützt) samt
  Inhalt ausgeschlossen und schlagen jeden Einschluss; `includePaths` darin entfallen als Ziel. Trifft ein
  eingebauter Ausschluss einen `includePaths`-Eintrag (oder einen Ordner darüber), folgt in der
  Ausschlussdatei `!<Pfad>` und danach die übrigen eingebauten Muster erneut – gesichert wird also der
  gewählte Ordner, tiefere eingebaute Ausschlüsse (Temp, Caches) gelten darin weiter. Linux sichert immer
  mit `--one-file-system`; lokale Dateisysteme unter gewählten Ordnern werden eigene Ziele,
  Netzlaufwerke nur, wenn sie selbst gewählt sind.
- **Zeitplan:** `intervalHours` seit letztem Erfolg, Zeitfenster (auch über Mitternacht), `onlyOnAC`,
  `paused` (manuelles „Jetzt sichern“ geht trotzdem); nach Fehlern 15 min, 1 h, dann alle 4 h.
- **Datei-Sync:** je Paar SQLite-Zustand (`sync/<id>.db`), Fern-Feed alle 30 s, lokale Ereignisse
  (fsnotify; macOS: Scan jede Minute statt kqueue), Vollscan alle 10 min. Drei-Wege-Abgleich; Konflikt →
  Fernstand am Originalnamen, lokale Fassung als „Name (Konflikt <Gerät> <YYYY-MM-DD HH-MM>).ext“.
  Fern gelöscht → lokal in den Papierkorb (FreeDesktop-Trash, `~/.Trash`, Windows-Papierkorb bzw. als
  Dienst `.polder-papierkorb` im Sync-Ordner). Fehlt der lokale Ordner oder der Cloud-Ordner, wird nichts
  gelöscht; ebenso nicht, wenn der Sync-Ordner ein Einhängepunkt war und das Laufwerk gerade fehlt. Ein fern
  gelöschter Ordner geht nur als Ganzes in den Papierkorb, wenn er (unmittelbar vorher geprüft) nur abgeglichene,
  unveränderte Einträge enthält – Verknüpfungen, ausgeschlossene Dateien (außer `.DS_Store`, `Thumbs.db`,
  `desktop.ini`) und neue Dateien halten ihn fest. Dateien, die sich noch ändern (mtime jünger als 3 s), warten.
- **360°-Abspielversionen** (nur `kind: desktop`, `internal/proxyjobs`): läuft, wenn `settings.proxyJobs.enabled`
  im Web an und lokal nicht ausgeschaltet ist (`config.json` `proxyJobs.enabled: false` gewinnt immer), im
  Zeitfenster, bei Bedarf nur am Netzteil, ohne hohe Last und ohne laufendes Backup. Höchstens ein Auftrag
  (`GET /devices/self/proxy-jobs`, Lease-Heartbeat alle 10 min, `release` bei Abbruch/Beenden, `fail` mit
  Fehlertext); Original fortsetzbar nach `<Daten>/proxy-cache/` (Platzprüfung, SHA-256 gegen ETag), ffmpeg mit
  niedrigster Priorität (two_tracks → `hstack` zu `side_by_side` 2880 px, equirektangular ≤ 3840 × 1920, H.264
  ~12 Mbit/s, AAC 128k, `+faststart`; Hardware-Encoder nur nach Probelauf), Upload in Stücken (Retry-After).
  ffmpeg: `proxyJobs.ffmpegPath`, sonst `PATH`; Windows lädt sonst ein fest per SHA-256 geprüftes Build
  (gyan.dev 8.1.2, Details `docs/BETRIEB.md` 16.6). Integrationstest mit echtem ffmpeg nur, wenn es im `PATH` liegt.

## Plattform-Hinweise

- **Windows:** Dienst `PolderAgent` (LocalSystem, automatischer Start verzögert, Neustart nach 30 s/60 s/5 min).
  `restic.exe` gehört neben `polder-agent.exe` (Installer `desktop/installer/windows`). Ausschlüsse ohne Groß-/Kleinschreibung
  (`--iexclude-file`). OneDrive-Dateien „nur online verfügbar“ werden vor dem Backup ermittelt und
  ausgeschlossen (sonst lädt restic sie herunter).
- **macOS:** launchd-Daemon `com.lumamedien.polder.agent`; polder-agent braucht „Festplattenvollzugriff“.
- **Linux:** systemd-Unit `polder-agent.service`, gehärtet ohne Lese-/Schreibverbote (Backup braucht alles,
  Wiederherstellung an den Originalort schreibt überall). Schonung des laufenden Betriebs (Nice 15, `CPUWeight`/
  `IOWeight` 20, `CPUQuota` = Hälfte der Kerne, `MemoryHigh`/`MemoryMax` 25/40 %, `OOMScoreAdjust=500`) und lokale
  Grenzen in `config.json` → `limits`: docs/BETRIEB.md 15.5.
