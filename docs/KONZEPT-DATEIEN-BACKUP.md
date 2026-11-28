# Polder – Dateien, Freigaben, Geräte-Backups, mehrere Storage Boxen

Stand: 2026-10-16 · Status: **abgestimmt** · Ergänzt `KONZEPT.md` (Fotos/Videos bleiben unverändert).

Markierungen: **[E]** = vom Auftraggeber entschieden, **[V]** = technischer Vorschlag, übernommen.

---

## 1. Entscheidungen

| # | Thema | Entscheidung |
|---|---|---|
| 1 | Ordner-Sync am Rechner | **beidseitig** für Sync-Ordner (Konflikt → Kopie „… (Konflikt <Gerät> <Datum>)“), **einseitig** (nur hochladen, mit Versionen) für Backups [E] |
| 2 | Backup-Passwort | **ein Passwort pro Konto** für alle Backups (PCs, Server). Der Nutzer legt es im Web fest. Der Server speichert es mit dem Hauptschlüssel verschlüsselt (wie alle Daten), damit er aufräumen (prune), prüfen und Einzeldateien im Web ausliefern kann und neue Geräte es automatisch bekommen. Mit Storage-Box-Zugang + Passwort lassen sich die Backups im Notfall auch **ohne Polder-Server** mit `restic` lesen [E/V] |
| 3 | Zeitplan | PCs und Server **alle 24 h**, je Gerät einstellbar; **Upload-Limit** einstellbar (z. B. 2 MB/s); alle Geräte-Einstellungen im **Web** verwaltbar; **Online-/Offline-Status** im Web [E] |
| 4 | „Nur anhängen“ | **immer**: Geräte dürfen nur hinzufügen, nie löschen. Aufräumen ausschließlich durch den Polder-Server [E] |
| 5 | Übrige Google-Daten | **zusammengefasst und stark komprimiert** (`.tar.xz`, je Produkt) unter „Dateien/Google Takeout/“ [E] |
| 6 | Mehrere Storage Boxen | **nur auffüllen**, nicht spiegeln (Hetzner-RAID + Snapshots) [E] |
| 7 | Teilen | **optional**: Ordner per E-Mail-Einladung teilen (Lesen oder Bearbeiten). Annehmen per Link in der Mail (SMTP), im Web oder in der App [E] |
| 8 | Signatur | Desktop-Installer **unsigniert** [E] |
| 9 | Server-Backups | Debian, **alles außer Systemdateien** (also auch `/etc`, `/root`, `/home`, `/srv`, `/opt`, `/var/lib`, `/usr/local` …), Datenbanken vorher als Dump [E] |
| 10 | Android-Dateien | Ordner selbst wählen (SAF; mit „Zugriff auf alle Dateien“ eigener Wähler, damit auch `Download` u. ä.), Dokumente sofort, Archive/Programme erst ab **30 Tagen** Alter (einstellbar) [E] |
| 11 | Backups | **inkrementell** (nur Änderungen, Deduplizierung auf Blockebene); Wiederherstellung **jedes gespeicherten Zeitpunkts** [E] |
| 12 | Aufbewahrung (Standard, je Gerät änderbar) | alle Stände der letzten **14 Tage**, danach **täglich 3 Monate**, **wöchentlich 1 Jahr**, **monatlich 5 Jahre** [V] |
| 13 | Backup-Engine | **restic** (Open Source, Ende-zu-Ende-verschlüsselt, Deduplizierung, Snapshots) mit **rest-server** im Append-only-Modus [V] |
| 14 | Client | **Go**: ein Programm `polder-agent` (Dienst + Kommandozeile) für Windows, macOS, Linux; Desktop-Oberfläche „Polder“ mit **Wails** (Go + Web-Oberfläche) [V] |

---

## 2. Mehrere Storage Boxen („Speicherpool“)

### 2.1 Modell
- Tabelle `storage_boxes`: `id smallint`, `name` (`box1`, `box2` …), `data_dir`, `verify_dir`, `marker`, `state_file`, `verify_state_file`, `capacity_bytes`, `used_bytes`, `stats_at`, `accepts_new boolean`, `created_at`.
  Box 1 ist die bestehende Box: Migration legt die Zeile mit `data_dir = NULL` an; `NULL` heißt „Werte aus `STORAGE_DIR`/`STORAGE_VERIFY_DIR`/… der `polder.env`“. Weitere Boxen haben eigene Pfade.
- `blobs.box_id smallint NULL REFERENCES storage_boxes`: **NULL, solange der Blob nur im Spool liegt**; der Storage-Worker wählt die Box beim ersten Speicherversuch und trägt sie ein, bevor er die Datei schreibt (Wiederaufnahme nutzt dieselbe Box). Bestehende Blobs (alles außer reinem Spool) → Box 1. Alle Zugriffe auf eine Blob-Datei gehen über **ihre** Box (`StoragePool::box($id)` bzw. `boxFor($blob)`), nie mehr über eine globale `StorageBox`.
- `storage_key` bleibt relativ (`data/ab/…`); eindeutig wird er erst zusammen mit `box_id` (Unique-Index anpassen).

### 2.2 Platzierung
- Neue Blobs (Originale, Pakete, Dateien) und neue Backup-Repositories kommen auf die Box mit dem **meisten freien Platz** unter `accepts_new = true`. Frei = `capacity − used − Reserve (5 % oder mind. 50 GB)`.
- `capacity`/`used` liefert `statvfs` auf dem Mount (die Storage Box meldet ihre echte Größe), gecacht in `storage_boxes`, aktualisiert von `monitor.check` (Scheduler) alle 10 min. Reserve einstellbar (`STORAGE_RESERVE_PERCENT`, `STORAGE_RESERVE_MIN_GB`).
- Keine Box mit Platz → Uploads `507 insufficient_storage`, kritische Meldung (Mail + Push): „Speicher voll – weitere Storage Box anbinden“. Ab 85 % Belegung der Box mit dem meisten Platz (die Neues bekäme): Warnung.
- Vorhandene Blobs werden **nicht** umverteilt (nur auffüllen).

### 2.3 Einbinden einer neuen Box
1. Neuen Speicher vorbereiten (z. B. eine weitere Storage Box mit Sub-Account(s), Basisverzeichnis `polder`, SFTP bzw. SMB an, externe Erreichbarkeit aus).
2. Server (root): `polder-storage-add 2 u123456-sub1.your-storagebox.de u123456-sub1` → fragt das Passwort ab, schreibt `/etc/polder/storagebox-2.cred` (0600), erzeugt `mnt-storagebox\x2d2.mount/.automount` und `mnt-storagebox\x2dverify\x2d2.mount/.automount` (gleiche Optionen wie Box 1), `/etc/polder/storageboxes.d/box2.conf` für Watchdog/Healthcheck, legt Marker + `data/`, `restic/` an und ruft `polder storage:register` auf.
3. `polder storage:list` zeigt alle Boxen mit Belegung; `polder storage:set box2 --accepts-new=0` sperrt eine Box für Neues.

### 2.4 Überwachung
Watchdog, Healthcheck, Scrubbing, `recover:scan` und `storage:status` arbeiten **je Box**. Fällt eine Box aus, pausieren nur Jobs mit Blobs dieser Box; Uploads laufen auf andere Boxen weiter.

---

## 3. Dateien (wie Google Drive)

### 3.1 Datenmodell
| Tabelle | Inhalt |
|---|---|
| `file_nodes` | `id uuid`, `owner_id` (Speicher gehört immer dem Eigentümer, auch bei Uploads von Mitbearbeitern), `parent_id` (NULL = Wurzel des Eigentümers), `name`, `kind` (`folder`/`file`), `current_version_id`, `size`, `mime`, `modified_at` (Änderungszeit der Datei beim Client), `origin` (`upload`/`web`/`android_backup`/`sync`/`google_drive`/`google_takeout`), `trashed_at`, `trashed_root` (dieser Knoten wurde gelöscht; Kinder erben `trashed_at`), `created_by`, `created_at`, `updated_at`. Name je Ordner eindeutig, **ohne Groß-/Kleinschreibung** (NFC, Index `(owner_id, coalesce(parent_id,…), lower(name)) WHERE trashed_at IS NULL`). Verbotene Namen: leer, `.`, `..`, `/`, `\`, Steuerzeichen, > 255 Byte UTF-8. |
| `file_versions` | `id`, `node_id`, `blob_id`, `sha256`, `size`, `modified_at`, `created_at`, `created_by`, `session_id`, `device_name` |
| `file_contents` | Deduplizierung je Eigentümer: `(owner_id, sha256)` → `blob_id`, `size`. Gleicher Inhalt = ein Blob, egal wie oft und wo. |
| `shares` / `share_members` | Freigabe eines **Ordners**: Mitglieder mit `role` (`viewer`/`editor`), `state` (`invited`/`accepted`/`declined`/`revoked`), `email`, `user_id` (sobald bekannt), Einladungs-Token (nur Hash), `invited_by`, Zeitpunkte |

Blobs für Dateien: `blobs.kind = 'file'`, Format LMC1 (wie Originale, Metadatenblock mit Dateiname/MIME/SHA-256), gleiche Kette Spool → Box → Zurücklesen → `verified`.

### 3.2 Regeln
- **Versionen:** Jede neue Fassung = neue `file_versions`-Zeile. Alte Versionen bleiben **30 Tage, höchstens 100** je Datei; die aktuelle bleibt immer. Wiederherstellen einer Version = neue Version mit altem Inhalt.
- **Papierkorb:** 30 Tage, danach endgültig. Ordner landen samt Inhalt im Papierkorb (nur der Ordner erscheint dort). Endgültig gelöscht wird ein Blob erst, wenn keine Version mehr auf ihn zeigt.
- **Zugriff:** Eigentümer immer; sonst nur über ein **angenommenes** Mitglied einer Freigabe auf diesem Ordner oder einem Vorfahren. `viewer` = lesen/herunterladen, `editor` = zusätzlich hochladen, umbenennen, verschieben (innerhalb der Freigabe), löschen (Papierkorb des Eigentümers). Freigaben verschachteln sich nicht (ein Unterordner einer Freigabe kann nicht erneut geteilt werden, nur vom Eigentümer). Fremdzugriff → `404`.
- **Einladung:** Eigentümer gibt E-Mail + Rolle an → Mail über SMTP mit Link `https://polder.example.org/#/einladung/<token>` (Token 256 Bit, nur Hash in der DB, 30 Tage gültig). Annehmen: Link (Login nötig), oder Web/App unter „Einladungen“ (zugeordnet über die E-Mail-Adresse des Kontos, ohne Groß-/Kleinschreibung). Wer noch kein aktives Konto hat, meldet sich mit Google an und wird wie bisher erst freigeschaltet. Angenommene Freigaben erscheinen unter „Für mich freigegeben“.
- **Änderungsprotokoll:** `changes.entity` bekommt `file`; Änderungen eines Knotens werden für den Eigentümer **und** alle angenommenen Mitglieder der umgebenden Freigabe protokolliert (Sync-Clients sehen geteilte Ordner wie eigene).
- **Ordner-Download** als ZIP (gestreamt, ohne Zwischendatei, ZIP64).

### 3.3 Herkunftsordner (feste Namen in der Wurzel des Eigentümers)
- `Google Drive/` – Import aus Takeout („Meine Ablage“ und „Computer“ mit Originalstruktur)
- `Google Takeout/` – übrige Google-Produkte als `<Produkt>.tar.xz`
- `Geräte/<Gerätename>/<Ordnername>/` – Android-Ordnersicherung
- Sync-Ordner der PCs: frei wählbarer Zielordner

---

## 4. Google Takeout: Drive und übrige Produkte

Der bestehende Import (`polder import:takeout`) verarbeitet nur Google Fotos. Neu: Option `--products=photos,drive,other` (Standard: alle drei). Dieselben ZIP-Dateien werden nur einmal gelesen; Fortschritt und Wiederaufnahme wie bisher über `import_entries`.

- **Drive** (`Takeout/Drive/…`): jede Datei → `Dateien/Google Drive/<Pfad unterhalb von Drive/>` mit Änderungszeit aus dem ZIP-Eintrag, `origin = google_drive`. Google-Formate kommen als DOCX/XLSX/PPTX aus dem Export und werden unverändert übernommen. Die Ordner der Drive-Desktop-Sicherungen („Computer“) liegen im Export unterhalb von `Drive/` und bleiben damit erhalten. Gleicher Pfad doppelt (Wiederaufnahme) → keine neue Version, wenn der Inhalt gleich ist; sonst neue Version.
- **Übrige Produkte** (alles unter `Takeout/<Produkt>/` außer Fotos und Drive, z. B. Mail, Kalender, Kontakte, YouTube, Chrome, Maps …): Einträge werden je Produkt in ein TAR auf einer Arbeitsfläche **auf der Import-Freigabe** geschrieben (`/mnt/import/.luma-staging/<run>/<Produkt>.tar`, nicht auf die kleine Server-SSD). Wenn alle Quellen gelesen sind: `xz -9 -T2` (Teile mit überwiegend schon komprimierten Dateien wie Videos: `xz -0 -T2`) → `Dateien/Google Takeout/<Produkt>.tar.xz` (bei mehr als 20 GB unkomprimiert: `<Produkt> Teil N.tar.xz`; passt eine gepackte Datei nicht als Ganzes in den Spool: Byte-Stücke `<Datei>.001`, `.002` …), danach Arbeitsfläche löschen. Nicht-Medien im Google-Fotos-Ordner kommen in `Google Fotos.tar.xz`.
- Zuordnung: Dateien direkt in `Takeout/` (z. B. `archive_browser.html`) bilden das Produkt „Takeout“, unerwartete Einträge außerhalb von `Takeout/` das Produkt „Sonstiges“. In „Dateien“ ungültige Drive-Namen werden bereinigt, Namensgleichheit ohne Groß-/Kleinschreibung bzw. Datei/Ordner gleichen Namens ergibt „Name (2)“ (Hinweis im Bericht). Gleicher Pfad mehrfach im TAR mit anderem Inhalt → „Name (2).ext“ im Archiv. Arbeitsfläche, Teilgröße und Gruppen sind beim Anlegen des Laufs wählbar (`--staging-dir`, `--part-gb`, `--products`); Ablauf und Platzbedarf: `docs/BETRIEB.md` Abschnitt 6.1.
- Die ZIP-Dateien erst löschen, wenn alle drei Produktgruppen fertig, alle Quell-ZIPs gelesen und alle Dateien geprüft auf der Storage Box sind (`polder import:report` zeigt das).

---

## 5. Geräte-Backups (PCs und Server)

### 5.1 Architektur
```
 polder-agent (Windows-Dienst / launchd / systemd)
   └─ restic backup ──HTTPS (Basic: Geräte-ID + Geräte-Token)──► nginx /restic/<repo-id>/…
                                                                  │ auth_request → PHP: Token gültig? Repo gehört dem Nutzer?
                                                                  │   Schreiben nur ins eigene Repo des Geräts; Lesen alle Repos des Nutzers
                                                                  ▼
                                               rest-server@<box> (127.0.0.1:810<box>, --append-only, --no-auth)
                                                                  ▼
                                               /mnt/storagebox[-n]/restic/<repo-id>/   (normales restic-Repository)
 Polder-Server (Worker „backup“): restic mit lokalem Pfad + Passwort aus der DB
   → snapshots/stats (Anzeige), forget+prune (Aufbewahrung), check (wöchentlich), ls/dump (Web-Wiederherstellung)
```
- **Ein Repository je Gerät** (`backup_repos`, `id` = Repo-Name in der URL, `box_id`). Daten sind von restic Ende-zu-Ende verschlüsselt (AES-256 + Poly1305) – der Server-Hauptschlüssel wird dafür nicht gebraucht.
- **Append-only** erzwingt rest-server (nur Locks dürfen gelöscht werden). Aufräumen macht ausschließlich der Server über den lokalen Pfad.
- Inkrementell: restic überträgt nur neue Blöcke (inhaltsbasierte Zerlegung, Deduplizierung über alle Stände eines Geräts). Jeder Snapshot ist ein vollständiger Stand.
- Notfall ohne Polder-Server: `restic -r sftp:<sub-account>@<box>:restic/<repo-id> restore …` mit dem Backup-Passwort.

### 5.2 Tabellen
| Tabelle | Inhalt |
|---|---|
| `devices` | Rechner/Server mit Agent: `id`, `user_id`, `session_id` (Token des Agents), `name`, `platform` (`windows`/`macos`/`linux`), `kind` (`desktop`/`server`), `hostname`, `os_version`, `agent_version`, `settings jsonb`, `settings_version`, `last_seen_at`, `status jsonb` (zuletzt gemeldeter Zustand inkl. Fortschritt), `created_at`, `revoked_at` |
| `device_pairings` | Kopplungscodes: `id`, `code` (8 Zeichen, ohne verwechselbare), `poll_token_hash`, Gerätedaten, `user_id` (nach Bestätigung), `device_id`, `expires_at` (15 min) |
| `device_commands` | `id`, `device_id`, `type` (`backup_now`, `sync_now`, `cancel`), `created_at`, `delivered_at`, `done_at` |
| `backup_repos` | `id uuid`, `user_id`, `device_id`, `box_id`, `initialized_at`, `size_bytes`, `snapshot_count`, `last_snapshot_at`, `last_prune_at`, `last_check_at`, `last_error`, `state` (`active`/`deleting`/`deleted`) |
| `backup_runs` | Läufe laut Agent: `id`, `device_id`, `repo_id`, `started_at`, `finished_at`, `status` (`running`/`success`/`warning`/`error`/`cancelled`), `snapshot_id`, `summary jsonb` (restic-Zusammenfassung), `error` |
| `backup_snapshots` | Zwischenspeicher aus `restic snapshots --json`: `repo_id`, `snapshot_id`, `time`, `hostname`, `paths`, `tags`, `summary jsonb` |
| `user_backup_secrets` | `user_id`, Passwort mit KEK verschlüsselt (Envelope wie LMC1-DEK), `kek_version`, Zeitpunkte |

### 5.3 Geräte-Einstellungen (`devices.settings`, im Web bearbeitbar)
```json
{
  "paused": false,
  "intervalHours": 24,                 // 1 … 168
  "window": null,                      // optional {"from":"01:00","to":"06:00"} lokale Zeit des Geräts
  "uploadLimitKBps": 0,                // 0 = unbegrenzt; z. B. 2048 = 2 MB/s
  "downloadLimitKBps": 0,
  "onlyOnAC": false,                   // Laptops: nur am Netzteil
  "scope": "computer",                 // computer (alles außer Systemdateien) | folders
  "includePaths": [],                  // bei scope=folders; bei computer zusätzliche Pfade
  "excludePatterns": [],               // zusätzlich zu den eingebauten Ausschlüssen
  "excludePaths": [],                  // Ordner, die nie gesichert werden (Ordnerauswahl im Web)
  "excludeLargerThanMB": 0,            // 0 = keine Grenze
  "databases": { "enabled": true, "defaultMode": "full", "instances": {}, "rules": [] }, // MySQL/MariaDB/PostgreSQL: Auswahl je Datenbank/Tabelle, nur lesen (API: „Datenbanken“)
  "retention": { "keepWithinDays": 14, "dailyDays": 90, "weeklyDays": 365, "monthlyDays": 1825 },
  "syncFolders": [ { "id": "uuid", "localPath": "C:\\Users\\Max\\Documents\\Projekte", "remoteFolderId": "uuid", "paused": false } ]
}
```
**Ordnerauswahl im Web** [E]: Unter „Geräte & Backups“ → Gerät → „Was wird gesichert?“ blättert man live durch die Ordner des (online) Geräts und hakt an, was gesichert werden soll; Systemordner sind als „standardmäßig ausgeschlossen“ gekennzeichnet, lassen sich aber ausdrücklich einschließen. Ergebnis: `scope`, `includePaths`, `excludePaths` (API: „Ordnerauswahl“).

Der Agent holt die Einstellungen beim Start und immer, wenn der Heartbeat eine neue `settingsVersion` meldet.

### 5.4 Eingebaute Ausschlüsse („keine Systemdateien“)
- **Windows** (Laufwerke: alle lokalen festen Laufwerke): `C:\Windows`, `C:\Program Files`, `C:\Program Files (x86)`, `C:\ProgramData\Microsoft`, `$Recycle.Bin`, `System Volume Information`, `pagefile.sys`, `hiberfil.sys`, `swapfile.sys`, `C:\Recovery`, `C:\$WinREAgent`, `C:\Windows.old`, je Benutzer `AppData\Local\Temp`, `AppData\Local\Microsoft\Windows\INetCache`, Browser-Caches, `OneDrive`-Platzhalter (nur online). Offene Dateien über VSS (`restic --use-fs-snapshot`, Dienst läuft als LocalSystem).
- **macOS**: alles unter `/Users` und `/Applications`-fremde Daten-Volumes; ausgeschlossen `/System`, `/Library/Caches`, `~/Library/Caches`, `~/.Trash`, `/private/var/vm`, `/private/tmp`, `.Spotlight-V100`, `.fseventsd`, `.DocumentRevisions-V100`, Time-Machine-Volumes. Der Agent braucht „Festplattenvollzugriff“ (Hinweis in der App).
- **Linux**: Wurzel `/` mit `--one-file-system` je Dateisystem; ausgeschlossen `/proc`, `/sys`, `/dev`, `/run`, `/tmp`, `/var/tmp`, `/var/cache`, `/var/lib/apt/lists`, `/var/lib/docker/overlay2`, `/lost+found`, `/swapfile`, `/mnt`, `/media`, `/usr` außer `/usr/local`, `/bin`, `/sbin`, `/lib*`, `/boot`, `/snap`, Datenbank-Datenverzeichnisse (`/var/lib/postgresql`, `/var/lib/mysql` – werden stattdessen gedumpt). Zusätzlich gesichert: Paketliste (`dpkg --get-selections`, `apt-mark showmanual`) in `/var/backups/polder-agent/`.
- Überall: Dateien `*.tmp`, `~$*`, `.DS_Store`, `Thumbs.db`, Ordner mit `.nobackup`/`CACHEDIR.TAG`.

### 5.5 Kopplung eines Geräts
1. Agent: `POST /devices/pair` → Code `ABCD-2345` (15 min gültig) + Link `https://polder.example.org/#/devices/pair?code=ABCD-2345`. Desktop öffnet den Link im Browser; auf Servern steht der Code im Terminal.
2. Nutzer (eingeloggt im Web, oder in der App) bestätigt den Code.
3. Agent fragt alle 3 s nach (`/devices/pair/poll`) und erhält **ein eigenes Sitzungs-Token** (wie eine App-Sitzung, im Web sichtbar und widerrufbar).

### 5.6 Agent-Ablauf
- Heartbeat im vom Server vorgegebenen Takt (`nextHeartbeatSeconds`, Ruhezustand 20 s, während der Ordnerauswahl 1 s; `POST /agent/heartbeat`): Status, Fortschritt, Version → Antwort: `settingsVersion`, offene Befehle. **Online** = Heartbeat jünger als 3 min.
- Backup fällig (`intervalHours` seit letztem Erfolg, Fenster/Netzteil beachtet) oder Befehl `backup_now` → `POST /agent/runs` → `restic backup --json` (Fortschritt alle 2 s im Heartbeat) mit `--limit-upload`, Ausschlüssen, Tags `polder`, Host = Gerätename → `PATCH /agent/runs/{id}` mit Zusammenfassung → Server aktualisiert Snapshots.
- Fehlschlag → erneuter Versuch nach 15 min, 1 h, 4 h; nach 3 Tagen ohne Erfolg Mail an den Nutzer und Hinweis im Web.
- Server meldet sich, wenn ein Gerät mehr als `2 × intervalHours` kein erfolgreiches Backup hatte (Mail an den Nutzer, Push an Admins bei Servern).

### 5.7 Wiederherstellen
- **Desktop-App:** Gerät wählen (auch ein anderes eigenes, z. B. der alte PC), Zeitpunkt wählen (Kalender/Liste der Snapshots), Ordner/Dateien im Baum auswählen, Ziel: ursprünglicher Ort (vorhandene Dateien: überspringen/überschreiben/umbenennen) oder anderer Ordner.
- **Linux/CLI:** `polder-agent restore --device <name> --time "2026-10-01 12:00" --path /etc --target /root/restore` (nimmt den letzten Snapshot vor dem Zeitpunkt).
- **Neuer Rechner:** Agent installieren, koppeln, „Wiederherstellen“ → altes Gerät wählen. Optional „dieses Gerät ersetzt <altes Gerät>“: übernimmt dessen Repository (Deduplizierung weiter nutzbar).
- **Web und App:** nach Eingabe des Backup-Passworts (`POST /backup/unlock`, 15 min gültig) Gerät → Snapshot → Ordner durchblättern → Datei herunterladen bzw. Ordner als ZIP (Server: `restic ls`/`restic dump`). Die Desktop-App fragt das Passwort ebenfalls ab, bevor sie Backups anzeigt. [E]

### 5.8 Server-Jobs (Queue `backup`, eigener Worker)
- `backup.refresh` (nach jedem gemeldeten Lauf, sonst stündlich): Snapshots + Größe aktualisieren.
- `backup.prune` (täglich, je Repo gestaffelt, nachts): `restic forget --keep-within … --keep-within-daily … --keep-within-weekly … --keep-within-monthly … --prune --max-unused 5%`. Läuft ein Backup (Lock), später erneut.
- `backup.check` (wöchentlich je Repo): `restic check --read-data-subset=2%` → Fehler = kritische Meldung.
- `backup.delete_repo` (nur nach Bestätigung im Web, 7 Tage Wartezeit): Repo-Verzeichnis löschen.
- Speicherbedarf: prune lädt den Index in den RAM. Bei sehr großen Repos (> 2 TB) auf einem 4-GB-Server knapp → Hinweis in `BETRIEB.md` (Rescale auf mehr RAM).

### 5.9 Datei-Sync (Desktop, beidseitig)
- Paare „lokaler Ordner ↔ Ordner in Dateien“ (`settings.syncFolders`). Lokaler Zustand je Paar in einer SQLite-Datei (Pfad, Knoten-ID, Version, SHA-256, Größe, mtime).
- Fernänderungen über `GET /files/changes`, lokale über Dateisystem-Ereignisse + Vollscan alle 10 min.
- Drei-Wege-Abgleich: nur lokal geändert → hochladen (neue Version mit `baseVersionId`); nur fern geändert → herunterladen (atomar über Temp-Datei); beides → Fernstand gewinnt am Originalnamen, lokale Fassung wird als „Name (Konflikt <Gerät> <Datum>).ext“ hochgeladen. Löschen lokal → Papierkorb in der Cloud; Löschen fern → lokal in den Papierkorb des Betriebssystems (ein Ordner nur, wenn darin nichts liegt, was es nur lokal gibt – sonst bleibt er, und nur die abgeglichenen Dateien gehen in den Papierkorb; ist der Sync-Ordner ein Einhängepunkt und das Laufwerk nicht eingehängt, wird gar nicht abgeglichen). Umbenennen = Löschen + Neu (Deduplizierung macht das ohne erneute Übertragung).
- Ausgeschlossen: temporäre Office-Dateien (`~$*`, `*.tmp`, `.~lock.*`), `.DS_Store`, `Thumbs.db`, `desktop.ini`.
- Sync-Paare werden **nur am Gerät angelegt** (Desktop-App bzw. `polder-agent sync add`); im Web lassen sie sich anzeigen, pausieren und entfernen (siehe 5.10).

### 5.10 Sicherheitsmodell Agent ↔ Cloud
Der Agent läuft als root/SYSTEM. Grundsatz: **Keine Anweisung vom Polder-Server führt auf einem Gerät zu Schreibzugriffen außerhalb lokal bestätigter Ordner, zu Codeausführung oder zu Schreibzugriffen auf Datenbanken. Wiederherstellungen werden ausschließlich am Gerät ausgelöst.** Der Server wird dabei als möglicherweise übernommen betrachtet; was er für den Betrieb liefern muss (Einstellungen, Befehle, Passwort), prüft der Agent selbst.

**Wer darf was auslösen**

| Aktion | Server/Web (auch übernommen) | Nur am Gerät (lokale Schnittstelle mit `localapi.token`, Kommandozeile als root) |
|---|---|---|
| Backup starten/abbrechen, Sync anstoßen, Datenbanken neu einlesen | ja (Befehle `backup_now`, `cancel`, `sync_now`, `db_scan` – sonst keine) | ja |
| Was gesichert wird (`scope`, `includePaths`, Ausschlüsse, Datenbank-Auswahl), Zeitplan, Limits | ja – wirkt nur **lesend** (Backup) | – |
| Ordnernamen anzeigen (Ordnerauswahl) | ja: nur Namen/Ordnerart, keine Dateien, keine Inhalte; höchstens 120 Anfragen/min | – |
| Sync-Paar anlegen oder umlenken (lokaler Ordner, Zielordner) | **nein** | ja (lokale Freigabe in `sync-approved.json`) |
| Sync-Paar pausieren/entfernen | ja | ja |
| Geräteart (PC/Server, d. h. ob es Sync-Ordner gibt) | **nein** (lokal bei Kopplung festgelegt; `polder-agent kind`). Der Agent meldet sie im Heartbeat; der Server übernimmt nur PC → Server. Server → PC (erlaubt auch das Lesen der Backups anderer PCs) nur durch erneutes Koppeln mit Freischaltung | ja (root) |
| Wiederherstellen | **nein** (kein Befehl, kein Feld in Heartbeat/`/agent/config`) | ja (Oberfläche nach Backup-Passwort; Linux/macOS: restic mit den Rechten des Benutzers der Oberfläche) |
| Server-Adresse, restic-Programm, Token | **nein** (geschützte Konfiguration, nur root/Administratoren) | ja (Kopplung) |

**Was der Agent vom Server übernimmt – und wie er es begrenzt**
- *Sync-Ordner:* nur lokal freigegebene Paare (ID + lokaler Ordner + Zielordner müssen übereinstimmen); fehlt oder ändert sich ein Paar beim Server, verfällt die Freigabe. Zusätzlich Pfadregeln: keine Systemordner, kein Benutzerordner als Ganzes, keine Einstellungs-/Autostart-Ordner (`~/.*`, `~/Library`, `AppData`), keine Verknüpfung eines Benutzers im Pfad, über die Oberfläche nur Ordner ihres Benutzers. Geschrieben wird über `os.Root` (kein Pfad verlässt den Ordner), neue Dateien gehören dem Besitzer des Ordners, unter Unix nur in Ordnern dieses Besitzers. **Geschützte Orte** im Sync-Ordner legt ein Download aus der Cloud weder an noch überschreibt er sie (übersprungen, als Hinweis in `lastStats.warnings`/`blocked` der lokalen Schnittstelle und in der Desktop-App; Hochladen vorhandener lokaler Dateien bleibt erlaubt, bei beidseitiger Änderung wird die lokale Fassung neue Version statt Konfliktkopie, Löschungen aus der Cloud gehen weiter in den Papierkorb): Ordner `.git`, `.hg`, `.vscode`, `.idea`, `.direnv` an jeder Stelle des Pfads (auch oberhalb des Sync-Ordners) und alles darin, Dateien `.envrc`, in Ordnern `WindowsPowerShell`/`PowerShell` die Profile (`*profile.ps1`) und `Modules\`; direkt im Sync-Ordner Anmelde-Skripte der Shells (`.bashrc`, `.profile`, `.zshrc` …), `.ssh`, `.config/autostart`, `.config/systemd`, `Library/LaunchAgents` (ein Benutzerordner als Ganzes ist ohnehin gesperrt); nur unter Windows `desktop.ini`, `autorun.inf`, `*.lnk`, `*.url`, `*.scf`, `*.library-ms`, `*.searchConnector-ms` (wertet der Explorer schon beim Anzeigen aus) und 8.3-Kurznamen (`GIT~1`, sonst ein zweiter Name für `.git`). Groß-/Kleinschreibung zählt dabei nie (auch unter Linux), von HFS+ übergangene Unicode-Zeichen ebenfalls nicht. Bestandspaare wurden nach dem Update einmalig übernommen, wenn sie auf dem Gerät schon liefen (Zustandsdatei mit gleichem Zielordner und gleichem lokalen Ordner `local_root`; ältere Zustandsdateien ohne `local_root` nur, wenn der Ordner existiert und schon abgeglichene Dateien enthält) und die Regeln erfüllen. Ein überholter Abruf der Einstellungen (ältere `settingsVersion`) wird verworfen und entfernt keine Freigabe; erneutes Koppeln desselben Geräts behält die Freigaben.
- *Backup-Pfade:* nur lokale absolute Pfade (Windows: keine UNC-/Gerätepfade – der Dienst würde sich als Computerkonto bei einem fremden Rechner anmelden); restic-Argumente nach `--`.
- *Datenbanken:* Instanzen erkennt der Agent selbst (Sockets bzw. `127.0.0.1`, Besitzer root/Dienst geprüft); Datenbank- und Tabellennamen stammen aus der lokalen Erkennung, der Server wählt nur aus. Zugangsdaten vom Server (ohne Steuerzeichen, über 0600-Dateien, nie als Argument) gehen nur an die erkannte Instanz. Alle Abfragen und Dumps lesen nur (`START TRANSACTION READ ONLY`, `default_transaction_read_only=on`, `--single-transaction`, `--skip-lock-tables`, `--local-infile=0`).
- *Repository:* die restic-Adresse baut der Agent selbst aus der gekoppelten Server-URL und der Repo-ID (`https://<Server>/restic/<id>/`); die `url` des Servers wird nicht übernommen.
- *Kopplungslink:* wird nur geöffnet, wenn er auf den gekoppelten Server zeigt (https).

**Transport (Netzwerkangreifer):** nur https mit Zertifikatsprüfung (Systemzertifikate, kein Abschalten; http nur zu einem Server auf demselben Rechner), Weiterleitungen nur innerhalb des Servers – Token und Backup-Passwort gehen nie an einen anderen Host. restic nutzt dieselbe Adresse und prüft TLS ebenso.

**Lokale Benutzer:** Konfiguration, Token und Freigaben nur für root/SYSTEM/Administratoren schreibbar (ungeschützte Dateien werden beiseitegelegt); `localapi.token` zusätzlich nur für den Benutzer der Oberfläche lesbar. Wiederherstellung und Sync-Ordner über die Oberfläche bleiben auf die Rechte dieses Benutzers begrenzt.

**Bösartige Webseiten (127.0.0.1:47613):** Host muss `127.0.0.1`/`localhost`/`::1` sein (DNS-Rebinding), Anfragen mit `Origin` oder `Sec-Fetch-*` werden abgelehnt, jede Anfrage braucht das Token im `Authorization`-Header (kein Cookie → kein CSRF), keine CORS-Freigaben.

**Gestohlene Web-/App-Sitzung:** kann Einstellungen künftiger Backups ändern (auch pausieren), Befehle senden, Ordnernamen ansehen, Sync-Paare pausieren/entfernen, Geräte abmelden. **Nicht ohne Backup-Passwort** (Freischaltung `X-Backup-Unlock`): Backups durchsuchen/herunterladen, Aufbewahrung verkürzen, Backups löschen (`deleteBackups=true`), ein weiteres Gerät koppeln (es bekäme das Passwort). Passwort ändern nur mit dem alten. Sync-Paare anlegen oder umlenken gar nicht. Rest: Ist noch kein Backup-Passwort festgelegt, kann die Sitzung es festlegen.

**Was ein übernommener Server (oder seine Datenbank) trotzdem kann – Restrisiken**
- *Vertraulichkeit:* Der Server kennt das Backup-Passwort [E 2]; wer ihn übernimmt, kann alle Backups lesen, über die Einstellungen weitere lokale Pfade in künftige Backups aufnehmen und über die Ordnerauswahl die **Dateinamen** (Ordnernamen) des Geräts sehen. Gegen einen übernommenen Server gibt es keine Vertraulichkeit der Backup-Daten.
- *Inhalt in freigegebenen Sync-Ordnern:* Dateien in einem lokal freigegebenen Sync-Ordner kann der Server ersetzen oder neue anlegen (das ist der Sync); ferne Löschungen landen im Papierkorb des Betriebssystems. Neue Dateien bekommen unter Unix kein Ausführungsrecht, an geschützten Orten (siehe oben) entstehen keine; eine untergeschobene Datei selbst zu öffnen (z. B. `.exe`, `.bat`, ein Office-Dokument mit Makros) bleibt ein Risiko des Benutzers, ebenso Werkzeuge, die Einstellungen aus beliebig benannten Ordnern lesen (z. B. ein „nacktes“ Git-Repository mit `config` und `HEAD` in einem gewöhnlichen Ordner, wenn darin `git` aufgerufen wird; `safe.bareRepository=explicit` schließt das aus) oder Projektdateien beim Öffnen ausführen (z. B. Build-Aufgaben einer IDE nach Bestätigung).
- *Wiederherstellungsinhalt:* Mit dem Passwort könnte der Server manipulierte Snapshots unterschieben; wiederhergestellt wird aber nur, was der Nutzer am Gerät auswählt, an den Ort und mit den Rechten, die er dort wählt.
- *Verfügbarkeit:* Backups pausieren, Auswahl leeren, Geräte abmelden, Sync-Paare entfernen; alte Stände über `prune` löschen (die Aufbewahrung liest der Server selbst). Dagegen hilft nur „nur anhängen“ der Geräte und Hetzner-Snapshots der Storage Box.
- *Installation/Update:* `install.sh` und die Linux-Programme kommen vom Polder-Server – wer installiert oder aktualisiert, vertraut ihm in diesem Moment (Windows/macOS-Installer aus GitHub-Builds).
- Keine Zertifikatsbindung (Pinning): ein Angreifer mit einem gültigen Zertifikat einer vertrauten CA für die Server-Adresse wäre ein Netzwerkangreifer mit Server-Rechten (siehe oben).

---

## 6. Client `polder-agent` (Go, Verzeichnis `/client`)

- **Ein Programm** für alle Plattformen: `polder-agent run` (Dienst), `pair`, `status`, `backup`, `snapshots`, `restore`, `sync`, `install-service`, `uninstall-service`, `version`. Konfiguration: `/etc/polder-agent/` (Linux), `/Library/Application Support/Polder Agent/` (macOS), `%ProgramData%\Polder Agent\` (Windows), Token-Datei nur für root/Administratoren lesbar.
- **restic** als eigene Programmdatei: Linux über `apt install restic` (Debian 13: 0.18), Windows/macOS im Installer mitgeliefert (feste Version, Prüfsumme im Build).
- **Lokale Schnittstelle** für die Desktop-Oberfläche: HTTP auf `127.0.0.1:47613` mit Zufalls-Token aus einer Datei, die nur Administratoren und der installierende Benutzer lesen dürfen.
- **Desktop-Oberfläche „Polder“** (Wails): Übersicht (Online, letztes/nächstes Backup, „Jetzt sichern“, Fortschritt), Wiederherstellen (Assistent), Sync-Ordner, Einstellungen (Anzeige + Link ins Web), Kopplung. Symbol im Infobereich, Autostart.
- **Installer**: Windows NSIS (installiert Dienst + Oberfläche + restic), macOS `.pkg` (launchd-Daemon + App), Linux: `curl -fsSL https://polder.example.org/agent/install.sh | sudo bash` (Binary vom Polder-Server, systemd-Dienst, `apt install restic`, Kopplungscode im Terminal).
- **Builds**: GitHub Actions `client.yml` – Tests, Linux/Windows/macOS-Binaries, Windows-Installer, macOS-Paket als Artefakte. Der Polder-Server baut bei `polder-update` die Linux-Binaries selbst (Go aus Debian) und liefert sie unter `/agent/` aus.
- **Betriebsdaten fürs Dashboard** (nur Linux-Server, Paket `internal/serverops`, Vertrag: API.md „Dashboard: Betriebsdaten der Server“): Dienste, Webserver-Anfragen/s und 5xx, PHP-FPM, Datenbank-Verbindungen/Abfragen, TLS-Ablauf, Paket-Updates, Neustart nötig. Nur lesen, nichts am Server umkonfigurieren, feste Kommandos ohne Shell mit Zeitlimit; Datenbanken nur `SHOW`/`SELECT` in nur lesender Sitzung, höchstens minütlich [E: der Agent schreibt niemals in Datenbanken]; kein `apt update`. Schnelle Werte im `metrics` des Heartbeats, seltene als `ops` nur bei Änderung bzw. alle 5 min. Öffentliche Displays zeigen davon nur Zähler und Ampel.

---

## 7. Android

- Neuer Bereich **„Dateien“** (Menü): Ordner durchblättern, Suche, „Für mich freigegeben“, Herunterladen, Teilen, Öffnen mit installierter App, Hochladen (Dateiauswahl), Papierkorb, Einladungen annehmen/ablehnen, Code eines Geräts bestätigen (Kopplung), **Backups durchsuchen** (nach Passworteingabe: Geräte → Snapshots → Ordner → Datei herunterladen/teilen).
- **Ordner sichern** (Einstellungen → „Ordner sichern“): Ordner per SAF wählen (dauerhafte Berechtigung) bzw. – mit „Zugriff auf alle Dateien“ – über den eigenen Ordner-Wähler per Dateipfad (`file://`), der auch die per SAF gesperrten Ordner wie `Download` zulässt (`Android/data`/`obb` und die Speicherwurzel bleiben ausgeschlossen), Ziel `Geräte/<Gerätename>/<Ordnername>/`, einseitig mit Versionen (lokal gelöschte Dateien bleiben in der Cloud). Regeln: Dokumente sofort; Archive/Programme (`apk`, `apks`, `xapk`, `zip`, `rar`, `7z`, `tar`, `gz`, `bz2`, `xz`, `zst`, `iso`, `exe`, `msi`, `dmg`) erst ab **30 Tagen** Alter (einstellbar); alles andere sofort. Ausführung mit der vorhandenen Backup-Infrastruktur (WorkManager, nur WLAN-Regel wie Fotos).

## 8. Web

- **Dateien**: Ordnerbaum + Liste/Raster, Hochladen von Dateien **und Ordnern** (Drag & Drop), Herunterladen (Ordner als ZIP), neuer Ordner, Umbenennen, Verschieben, Papierkorb, Versionen, Suche, Teilen-Dialog, „Für mich freigegeben“, Einladungen (`#/einladung/<token>`).
- **Geräte & Backups**: alle Geräte (Handys, PCs, Server) mit Online-/Offline-Status, letztem Backup, Belegung; je Gerät Einstellungen (5.3), „Jetzt sichern“, Läufe, Snapshots durchblättern und herunterladen, Gerät entfernen; „Gerät hinzufügen“ (Code eingeben, Download-Links, Linux-Befehl).
- **Einstellungen**: Backup-Passwort festlegen/ändern (kein Anzeigen – durchsuchen nur nach Eingabe).
- **Admin**: Storage Boxen mit Belegung.

## 9. Arbeitspakete

| Paket | Inhalt | Abhängig von |
|---|---|---|
| A | Speicherpool (mehrere Boxen) Server + Deploy | – |
| B | Dateien + Freigaben + Einladungen (Server, API) | – (Migration nach A nummeriert) |
| C | Geräte + Backups (Server, API, rest-server, nginx, Jobs) | – |
| D | Takeout: Drive + übrige Produkte | B |
| E | Web: Dateien, Geräte & Backups, Einladungen, Passwort | API-Vertrag B/C |
| F | Android: Dateien, Ordnersicherung, Einladungen, Kopplung | API-Vertrag B/C |
| G | `polder-agent` (Go): Kern, Backup, Restore, Sync, Dienste, Linux-Installer | API-Vertrag B/C |
| H | Desktop-Oberfläche (Wails), Installer, `client.yml` | G |

Migrationen: `0007_storage_pool.sql` (A), `0008_files.sql` (B), `0009_devices_backups.sql` (C), `0010_import_products.sql` (D).
