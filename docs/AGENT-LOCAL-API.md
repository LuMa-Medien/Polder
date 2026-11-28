# polder-agent – lokale Schnittstelle (für die Desktop-Oberfläche)

Stand: 2026-10-16 · gehört zu `client/` (Paket G) · Grundlage für die Desktop-Oberfläche „Polder“ (Wails, Paket H).

Der Dienst `polder-agent run` stellt auf dem Rechner eine kleine HTTP-Schnittstelle bereit. Die Oberfläche
zeigt darüber den Zustand an, stößt Aktionen an, verwaltet Sync-Ordner und stellt Backups wieder her.
Alles Weitere (Zeitplan, Ausschlüsse, Limits, Aufbewahrung) wird **im Web** bearbeitet; die Oberfläche
zeigt die Einstellungen nur an und verlinkt ins Web (`webUrl`).

## Grundlagen

- Adresse: `http://127.0.0.1:47613` (nur Loopback; einstellbar in `config.json` → `localApi.addr`, abschaltbar mit `localApi.disabled: true`).
- Pfade beginnen mit `/v1/`. JSON in `camelCase`, UTF-8, Zeitpunkte ISO 8601 in UTC (`…Z`).
- Jede Anfrage braucht `Authorization: Bearer <Token>`. Das Token (64 Hex-Zeichen) steht in der Datei
  `localapi.token` im Konfigurationsverzeichnis (siehe unten). Es ändert sich nicht bei Neustarts; wird die
  Datei gelöscht, erzeugt der Dienst beim nächsten Start ein neues.
- Schutz vor Webseiten: Der `Host`-Header muss `127.0.0.1`, `localhost` oder `::1` sein (DNS-Rebinding),
  und Anfragen mit einem `Origin`- oder `Sec-Fetch-Site`/`Sec-Fetch-Mode`-Header werden abgelehnt (Browser
  schicken sie bei Aufrufen aus einer Seite, auch `Origin: null` aus Sandbox-iframes). Die Wails-Oberfläche ruft
  die Schnittstelle aus Go auf, nicht aus der Webansicht, und schickt diese Header nie.
- Body höchstens 1 MiB. Läuft kein Dienst, ist der Port zu → Oberfläche zeigt „Dienst läuft nicht“.
- Empfohlene Abfrage: `GET /v1/status` alle 2 s, solange etwas läuft (`state` ≠ `idle`), sonst alle 10 s.

### Token-Datei und Rechte

| System | Datei | Rechte |
|---|---|---|
| Linux | `/etc/polder-agent/localapi.token` | `0600 root`; mit `--gui-group G`: `root:G 0640`; mit `--gui-user U`: Besitzer `U`, `0400` (mit Gruppe `0440`) |
| macOS | `/Library/Application Support/Polder Agent/localapi.token` | wie Linux; der Installer übergibt den installierenden Benutzer (`--gui-user`) |
| Windows | `%ProgramData%\Polder Agent\localapi.token` | geschützte DACL ohne Vererbung: SYSTEM + Administratoren Vollzugriff, `--gui-user` (Kontoname `PC\Max` oder SID) nur Lesen |

Die Leser legt der Installer der Oberfläche fest: `polder-agent install-service --gui-user <Benutzer> [--gui-group <Gruppe>]`
(gespeichert in `config.json` → `localApi.allowUser`/`allowGroup`, Rechte werden bei jedem Dienststart neu gesetzt).
Unter Windows reicht „Administratoren“ allein nicht: Eine nicht erhöhte Oberfläche eines Admin-Kontos hat die
Administratoren-Gruppe wegen UAC nur als „deny only“ – deshalb immer `--gui-user`.

**Sicherheit:** Wer das Token hat, steuert den Dienst, der als root/LocalSystem läuft – insbesondere kann er
Dateien aus Backups in beliebige Ordner wiederherstellen. Deshalb bekommt nur der installierende Benutzer
Lesezugriff, und alles rund um Backups (Geräte, Snapshots, Inhalte, Wiederherstellung) ist zusätzlich erst nach
Eingabe des **Backup-Passworts** freigeschaltet (siehe „Entsperren“).

## Fehler

Format wie die Polder-API: HTTP-Status + `{ "error": { "code": "…", "message": "…" } }` (`message` ist deutsch und anzeigbar).

| Status | `code` | Bedeutung |
|---|---|---|
| 400 | `bad_request` | JSON ungültig |
| 401 | `unauthorized` | Token fehlt/falsch |
| 403 | `forbidden` | falscher Host / Aufruf aus einer Webseite |
| 403 | `backup_locked` | Backups nicht entsperrt → Passwort abfragen, `POST /v1/backup/unlock` |
| 403 | `wrong_password` | Backup-Passwort falsch |
| 404 | `not_found` | Gerät, Snapshot, Pfad, Sync-Ordner oder Wiederherstellung unbekannt |
| 409 | `not_paired` | Gerät nicht (mehr) gekoppelt → Kopplung anbieten |
| 409 | `already_paired` | Kopplung gestartet, obwohl gekoppelt (mit `force: true` neu koppeln) |
| 409 | `backup_running` / `not_running` | Backup läuft schon / es läuft keins (Abbrechen) |
| 409/422 | Code des Servers | vom Polder-Server durchgereicht, z. B. `name_exists`, `validation_failed` |
| 422 | `validation_failed` | Feld fehlt/ungültig |
| 422 | `failed` | Aktion nicht möglich, Grund in `message` (z. B. „Lokaler Ordner existiert nicht“, „Sync-Ordner dürfen nicht ineinander liegen“, „Backup-Passwort noch nicht festgelegt“) |
| 429 | `rate_limited` | zu viele falsche Passwörter; `Retry-After` (Sekunden) beachten |
| 502 | `server_error` | Fehler des Polder-Servers (Details in `message`) |
| 502 | `restic_error` | restic meldet einen Fehler (z. B. Repository gesperrt) |
| 503 | `offline` | Polder-Server nicht erreichbar |

Unbekannte Pfade/Methoden beantwortet der Go-Router mit `404`/`405` als Klartext.

## Zustand

### `GET /v1/status`
```json
{
  "agentVersion": "v1.0.0", "platform": "windows",            // windows | macos | linux
  "paired": true, "revoked": false,                            // revoked: Gerät im Web entfernt → neu koppeln
  "serverUrl": "https://polder.example.org", "deviceId": "uuid", "deviceName": "Arbeits-PC", "deviceKind": "desktop", "userEmail": "max@…",
  "online": true, "lastContactAt": "…",                        // Server erreichbar (letzter erfolgreicher Kontakt)
  "state": "idle",                                             // idle | backing_up | syncing | restoring | error
  "message": null,                                             // Hinweis zum Zustand (bei error immer gesetzt)
  "error": "",                                                 // letzter Verbindungs-/Kopplungsfehler
  "backup": {
    "running": false, "manual": false, "startedAt": null,
    "progress": { "percent": 42.5, "filesDone": 1200, "totalFiles": 5000, "bytesDone": 123, "totalBytes": 456,
                  "currentFile": "C:\\Users\\Max\\…", "etaSeconds": 300 } | null,
    "lastSuccessAt": "…", "lastRunAt": "…", "lastRunStatus": "success",  // success | warning | error | cancelled
    "lastError": "", "lastSnapshotId": "64 hex", "failures": 0,
    "nextDueAt": "…", "nextDueReason": "wartet auf Netzteil",            // Grund, warum (noch) nicht gesichert wird
    "paused": false, "passwordMissing": false                            // passwordMissing → Hinweis „im Web festlegen“
  },
  "sync": [ SyncStatus ],
  "restores": [ RestoreJob ],
  "restic": { "path": "C:\\Program Files\\Polder\\restic.exe", "version": "0.18.0", "error": "" },
  "pairing": PairingStatus,
  "settingsVersion": 3,
  "modules": ["backup", "dashboard", "photos", "drive"],               // aktive Module laut Server; ohne Angabe des Servers alle
  "backupUnlocked": false, "backupUnlockedUntil": null
}
```
`modules`: Ist `backup` nicht aktiv, plant der Agent keine Sicherungen (`backup.nextDueReason` nennt das Modul), `POST /v1/backup/now` und
Wiederherstellungen antworten `409 module_disabled`; ohne `drive` gibt es keinen Datei-Sync und keine neuen Sync-Ordner, ohne `dashboard`
sendet der Agent keine Messwerte und Betriebsdaten. Daten und Einstellungen bleiben unverändert (docs/API.md „Module“).
`SyncStatus`:
```json
{ "id": "uuid", "localPath": "C:\\Users\\Max\\Projekte", "remoteFolderId": "uuid",
  "state": "idle",                     // starting | idle | syncing | paused | error
  "lastSyncAt": "…", "lastError": "", "currentFile": "Bericht.docx",
  "trackedItems": 812, "pending": 0,   // pending: wartet (Datei in Bearbeitung, gesperrt …)
  "conflicts": 1,                      // Konfliktkopien seit Start des Dienstes
  "lastStats": { "uploaded": 1, "downloaded": 0, "deletedRemote": 0, "trashedLocal": 0, "foldersCreated": 0,
                 "conflicts": 0, "deferred": 0, "blocked": 0, "warnings": ["…"] } }
```
`blocked`: Einträge aus der Cloud, die an geschützten Orten nicht angelegt bzw. nicht überschrieben wurden
(Git-/Mercurial-Ordner, `.vscode`, `.idea`, `.envrc`/`.direnv`, PowerShell-Profile und -Module, unter Windows
`desktop.ini`, `autorun.inf`, Verknüpfungen `*.lnk`/`*.url`/`*.scf`/`*.library-ms`/`*.searchConnector-ms` und
8.3-Kurznamen; Liste und Gründe: Konzept 5.10). Je übersprungenem Eintrag (bei Ordnern nur der Ordner) steht ein
Hinweis mit Pfad in `warnings`; vorhandene lokale Dateien dort werden weiter hochgeladen.
`error`-Zustände eines Paars: „Lokaler Ordner fehlt oder ist nicht erreichbar“ (z. B. USB-Platte ab) bzw.
„Ordner in Polder fehlt oder liegt im Papierkorb“ – in beiden Fällen wird **nichts** gelöscht.

### `GET /v1/logs?lines=200` → `{ "lines": ["time=… level=INFO msg=…", …] }`
Letzte Zeilen des Protokolls (höchstens 5000; inkl. rotierter Dateien).

## Kopplung

### `POST /v1/pair` `{ "serverUrl"?: "https://…", "name"?: "Arbeits-PC", "force"?: false }` → `201 PairingStatus`
Startet die Kopplung im Hintergrund (Agent fragt alle 3 s beim Server nach). Die Oberfläche zeigt `code` an und
öffnet `url` im Browser. Ohne `serverUrl` gilt der konfigurierte Server, ohne `name` der Rechnername.
Bereits gekoppelt → `409 already_paired` (mit `force: true` neu koppeln).

### `GET /v1/pair` → `PairingStatus`
```json
{ "state": "pending", "code": "ABCD-2345", "url": "https://cloud…/#/devices/pair?code=ABCD-2345",
  "expiresAt": "…", "error": "" }
```
`state`: `none` | `pending` | `approved` (Token gespeichert, Dienst arbeitet sofort los) | `expired` (neu starten) | `error`.

### `DELETE /v1/pair` → `204` (laufende Kopplung abbrechen)

## Aktionen

| Aufruf | Antwort |
|---|---|
| `POST /v1/backup/now` | `202 { "accepted": true }` – Backup sofort (auch wenn pausiert/außerhalb des Fensters); `409 backup_running`, `409 not_paired` |
| `POST /v1/backup/cancel` | `202` – laufendes Backup abbrechen (Lauf wird als `cancelled` gemeldet); `409 not_running` |
| `POST /v1/sync/now` | `202` – alle Sync-Paare sofort abgleichen (mit Vollscan) |

## Einstellungen (nur lesen) und Sync-Ordner

### `GET /v1/settings`
```json
{ "device": Device, "settings": Settings, "settingsVersion": 3, "passwordSet": true,
  "webUrl": "https://polder.example.org/#/devices/<deviceId>" }
```
`Device`/`Settings` wie in `docs/API.md` („Geräte und Backups“). Bearbeiten im Web (`webUrl` öffnen).

### `GET /v1/sync/folders` → `{ "folders": [ { "id", "localPath", "remoteFolderId", "paused", "approved" } ], "status": [SyncStatus] }`
`approved`: lokal freigegeben. Nur freigegebene Paare gleicht der Agent ab (siehe unten); ein Paar, das allein der
Server liefert, erscheint mit `approved: false` und wird ignoriert.

### `POST /v1/sync/folders` `{ "localPath": "C:\\Users\\Max\\Projekte", "remoteFolderId"?: "uuid", "remotePath"?: "/Laptop/Projekte" }` → `201 { "id", "localPath", "remoteFolderId", "paused": false }`
Legt ein Sync-Paar an. Ziel ist ein vorhandener Ordner (`remoteFolderId`, Rolle nicht `viewer`) oder ein Pfad
relativ zur eigenen Wurzel in „Dateien“ (`remotePath`, fehlende Ordner werden angelegt). Prüfungen: lokaler Pfad
absolut und vorhanden, kein ganzes Laufwerk, nicht doppelt, nicht in/über einem anderen Sync-Ordner, kein
Systemordner (z. B. `/etc`, `/usr`, `/root`, `/var/lib`, `C:\Windows`, `C:\Program Files`, `C:\ProgramData`), nicht
in/über einem Verzeichnis des Agents, keine Verknüpfung eines Benutzers im Pfad; ist die Oberfläche einem Benutzer
bzw. einer Gruppe freigegeben (`--gui-user`/`--gui-group`), muss der Ordner diesem Benutzer bzw. einem Mitglied der
Gruppe gehören. Gesperrt sind außerdem Benutzerordner als Ganzes (`/home/max`, `C:\Users\Max`) und darin
Einstellungs- und Autostart-Ordner (alles, was mit `.` beginnt, `~/Library`, `AppData`).
**Lokale Freigabe:** Der Agent merkt sich das Paar (ID, lokaler Ordner, Zielordner) in `sync-approved.json` im
Konfigurationsverzeichnis (nur root/SYSTEM/Administratoren). Vom Server gelieferte Paare (`settings.syncFolders`)
wendet er nur an, wenn sie dort mit gleichem lokalen Ordner und Zielordner stehen – der Server (bzw. das Web)
kann Paare pausieren und entfernen, aber keine anlegen oder umlenken. Entfernt der Server ein Paar oder ändert
er es, verfällt die Freigabe. Bestandsinstallationen übernehmen beim ersten Start einmalig die Paare, die auf
diesem Gerät schon liefen und die Regeln erfüllen. Kommandozeile: `polder-agent sync add|remove`.
Auf Servern gibt es keine Sync-Ordner: `POST` → `422`, Paare vom Server werden ignoriert; die Oberfläche blendet den
Bereich aus. Maßgeblich ist die **lokal** festgelegte Geräteart (`deviceKind` im Status, gespeichert bei der
Kopplung; Bestandsinstallationen: Windows/macOS = desktop, Linux mit `--gui-user`/`--gui-group` oder mit Zustandsdateien
schon gelaufener Sync-Paare = desktop – Letzteres protokolliert der Agent als Warnung –, sonst server; ändern mit
`polder-agent kind desktop|server`), nicht die Angabe des Servers. Der Agent meldet sie im Heartbeat (`deviceKind`); der
Server übernimmt davon nur „server“. Führt der Server das Gerät als Server, lehnt `POST` mit dem Hinweis ab, das Gerät
neu als PC zu koppeln (`polder-agent pair --force --kind desktop`; Gerät, Einstellungen, Backups und lokale Freigaben
bleiben erhalten).
Der Agent schreibt die Liste per `PATCH /devices/{id}` (nur `settings.syncFolders`, mit seinem Agent-Token) zum
Server; der Abgleich beginnt sofort. Beim ersten Abgleich gehen Dateien beider Seiten zusammen; gleichnamige
Dateien mit unterschiedlichem Inhalt werden zur Konfliktkopie, gelöscht wird dabei nichts.

### `DELETE /v1/sync/folders/{id}` → `204`
Entfernt das Paar (Dateien bleiben lokal und in der Cloud; der lokale Abgleichzustand wird verworfen).

### `GET /v1/remote/folders/{id|root}` → `{ "folder": FileNode|null, "path": [ { "id", "name" } ], "items": [FileNode] }`
Unterordner eines Cloud-Ordners für die Ordnerauswahl (nur Ordner; `FileNode` wie `docs/API.md`, „Dateien“).

## 360°-Videos vorbereiten (nur PCs)

### `GET /v1/proxy-jobs` → `{ "available": true, "local": { "enabled"?, "window"?, "onlyOnAC"?, "hardwareEncoder"? }, "server": { "enabled", "window", "onlyOnAC" } | null, "status": ProxyJobsStatus }`
`available` = Geräteart `desktop`. `local` sind die Werte aus `config.json` (fehlend = wie im Web; `enabled: false` schaltet immer aus), `server` ist `settings.proxyJobs` aus dem Web. `ProxyJobsStatus` (auch als `proxyJobs` in `GET /v1/status`):
```json
{ "settings": { "enabled": true, "reason": "", "window": { "from": "22:00", "to": "07:00" } | null, "onlyOnAC": true, "windowLocal": false, "onlyOnACLocal": false },
  "state": "working",                  // off | waiting | idle | preparing (ffmpeg wird geladen) | working | error
  "reason": "",                        // Grund bei off/waiting/error („wartet auf das Netzteil“, „ffmpeg fehlt …“)
  "job": { "jobId", "name": "VID_….insv", "size": 26843545600, "phase": "encode", "percent": 42.5, "note": "", "encoder": "h264_nvenc", "startedAt": "…" } | null,
  "lastError": "", "lastErrorAt": null, "lastDone": { "name", "at" } | null, "doneCount": 2,
  "ffmpeg": { "path", "version", "source": "configured|path|download", "encoder", "error" } }
```
`phase`: `download` | `encode` | `upload`.

### `POST /v1/proxy-jobs/settings` `{ "enabled"?: bool, "window"?: { "from": "22:00", "to": "07:00" } | null, "onlyOnAC"?: bool | null, "hardwareEncoder"?: bool | null }` → `200` wie `GET /v1/proxy-jobs`
Feld fehlt = unverändert, `null` = wieder wie im Web, `window` mit leerem `from`/`to` = jederzeit. Wirkt sofort (Ausschalten bricht einen laufenden Auftrag ab und gibt ihn frei). Unbekannte Felder (auch `ffmpegPath` – der Dienst würde das Programm mit seinen Rechten starten) und ungültige Uhrzeiten → `422 validation_failed`; Server-Gerät → `409 not_desktop`.

## Entsperren der Backups

Geräte, Snapshots, Inhalte und Wiederherstellungen sind erst nach Eingabe des Backup-Passworts erreichbar
(sonst `403 backup_locked`). Der Agent vergleicht das Passwort in konstanter Zeit mit dem `resticPassword`, das
er vom Server bekommt. Die Freischaltung gilt **15 Minuten** und verlängert sich bei jeder Nutzung eines
gesperrten Endpunkts; sie gilt für alle Aufrufer mit gültigem Token und endet mit einem Neustart des Dienstes.
Nach **5 Fehlversuchen in 5 Minuten** antwortet der Agent `429 rate_limited` mit `Retry-After`.

| Aufruf | Antwort |
|---|---|
| `POST /v1/backup/unlock` `{ "password": "…" }` | `200 { "unlocked": true, "unlockedUntil": "…" }` · `403 wrong_password` · `429 rate_limited` · `422 validation_failed` (leer) · `422 failed` (kein Passwort festgelegt) |
| `GET /v1/backup/unlock` | `200 { "unlocked": bool, "unlockedUntil": "…"|null }` |
| `POST /v1/backup/lock` | `204` – sofort wieder sperren |

## Wiederherstellen (nur entsperrt)

### `GET /v1/devices` → `{ "devices": [Device], "currentDeviceId": "uuid" }`
Alle Agent-Geräte des Kontos (auch entfernte mit noch vorhandenem Repository, `revokedAt` gesetzt) ohne
`settings`, nur Quellen, die dieses Gerät lesen darf: auf einem PC das eigene Gerät und die anderen PCs, auf einem
Server nur er selbst. Wiederherstellen geht vom eigenen Gerät und – von PC zu PC – von jedem anderen PC mit `backup.repoId` (z. B. vom alten PC); die Backups von Servern liest nur der Server selbst (restic-Auth → 403, der Agent lehnt vorher ab).

### `GET /v1/devices/{id}/snapshots`
```json
{ "device": "Arbeits-PC",
  "snapshots": [ { "id": "64 hex", "shortId": "8 hex", "time": "…", "hostname": "Arbeits-PC", "paths": ["C:\\"],
                   "tags": ["polder"], "summary": { "filesNew", "filesChanged", "dataAdded", "totalFilesProcessed", "totalBytesProcessed" } | null } ] }
```
Neueste zuerst; direkt aus dem Repository gelesen (restic).

### `GET /v1/devices/{id}/snapshots/{snapshotId}/ls?path=/C/Users/Max`
```json
{ "path": "/C/Users/Max", "entries": [ { "name": "Dokumente", "type": "dir", "size": 0, "mtime": "…", "path": "/C/Users/Max/Dokumente" } ] }
```
Nicht rekursiv, Ordner zuerst. Windows-Snapshots haben Pfade wie `/C/Users/…`. `snapshotId` darf gekürzt sein.

### `GET /v1/devices/{id}/versions?path=/C/Users/Max/Plan.xlsx`
Alle Stände einer Datei über die Datei-Snapshots des Geräts (ohne Datenbank-Dumps) – Antwort, Zusammenfassung und
Fehler wie beim Server (`docs/API.md` „Versionen einer Datei“): `versions` neueste zuerst mit `snapshotId`, `time`,
`firstSnapshotId`, `from`, `until`, `snapshotCount`, `mtime`, `size`, `current`; dazu `deletedInLatest`/`deletedSince`.
Der Dienst ruft einmal `restic find --json --no-lock <Muster>` auf (Pfad mit Platzhaltern als Zeichenklasse, Zeitlimit
5 min) und liest die Snapshots direkt aus dem Repository. Ungültiger Pfad → `400 bad_request`, Datei in keinem Stand
→ `404 not_found`. Wiederherstellen einer Version: `POST /v1/restores` mit ihrer `snapshotId` und dem Pfad.

### `POST /v1/restores` → `202 RestoreJob`
```json
{ "deviceId": "uuid",                   // leer = dieses Gerät
  "snapshotId": "…",                    // oder:
  "time": "2026-10-01T10:00:00Z",       // letzter Snapshot ≤ Zeitpunkt
  "paths": ["/C/Users/Max/Dokumente"],  // Pfade im Snapshot; leer = alles
  "target": "D:\\Wiederhergestellt",    // Zielordner (die Ordnerstruktur ab / bleibt erhalten: D:\Wiederhergestellt\C\Users\Max\Dokumente)
  "toOriginal": false,                  // true: an den ursprünglichen Ort (target wird ignoriert, paths Pflicht)
  "overwrite": "if-newer" }             // never | always | if-newer | if-changed (Standard if-changed)
```
Am Originalort stellt der Dienst unter Linux/macOS als root Besitzer und Rechte wieder her; unter Windows wird je
Pfad der Elternordner wiederhergestellt (`/C/Users/Max/Dokumente` → `C:\Users\Max\Dokumente`). „Umbenennen“
vorhandener Dateien bietet restic nicht – dafür einen anderen Zielordner wählen.
Ist die Oberfläche einem Benutzer bzw. einer Gruppe freigegeben (`--gui-user`/`--gui-group`), kann ihr Benutzer
damit nicht mehr als er selbst: unter Linux/macOS läuft restic mit den Rechten des Benutzers der Oberfläche (bei
nur einer Gruppe: des Besitzers des Zielordners; Originalort dann nicht möglich), Besitzer werden nicht
wiederhergestellt. Unter Windows müssen Zielordner bzw. Originalorte dem Benutzer gehören (kein Systemordner,
keine Junction), am Originalort nur aus Snapshots dieses Geräts. `target` muss ein absoluter Pfad sein.

### `GET /v1/restores` → `{ "restores": [RestoreJob] }` · `GET /v1/restores/{id}` → `RestoreJob` · `POST /v1/restores/{id}/cancel` → `202`
```json
{ "id": "uuid", "state": "running",     // running | success | warning | error | cancelled
  "request": { "device", "snapshotId", "time", "paths", "target", "toOriginal", "overwrite" },
  "snapshotId": "64 hex",
  "progress": { "percent": 42.0, "secondsElapsed": 12, "totalFiles": 100, "filesRestored": 40, "filesSkipped": 2,
                "totalBytes": 1000, "bytesRestored": 400, "bytesSkipped": 20 } | null,
  "startedAt": "…", "finishedAt": null, "error": "", "errors": ["/pfad: Meldung"] }
```
`percent` 0…100. `warning` = einzelne Dateien nicht wiederhergestellt (`errors`). Der Dienst behält die letzten
20 beendeten Jobs bis zum Neustart. Während einer Wiederherstellung meldet der Heartbeat `state: "restoring"`.

## Ablauf in der Oberfläche (Empfehlung)

1. `GET /v1/status` → nicht gekoppelt: Kopplungsseite (`POST /v1/pair`, Code anzeigen, `url` öffnen, `GET /v1/pair` pollen).
2. Übersicht: `online`, `backup.lastSuccessAt`, `backup.nextDueAt`/`nextDueReason`, „Jetzt sichern“ (`POST /v1/backup/now`), Fortschritt aus `backup.progress`, Hinweise `passwordMissing`, `restic.error`, `revoked`.
3. Sync-Ordner: Liste aus `GET /v1/sync/folders`, Hinzufügen mit Ordnerauswahl lokal + `GET /v1/remote/folders/…`.
4. Wiederherstellen: Passwort abfragen (`POST /v1/backup/unlock`) → Gerät → Snapshot (Kalender/Liste) → Baum (`ls`) → Ziel → `POST /v1/restores` → Fortschritt über `GET /v1/restores/{id}`.
5. Einstellungen: `GET /v1/settings` anzeigen, Bearbeiten über `webUrl`.
