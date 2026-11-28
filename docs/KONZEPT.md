# Polder – Gesamtkonzept

Architektur und Entwurfsentscheidungen von Polder. Markierungen: **[E]** = festgelegte Entscheidung,
**[V]** = technischer Vorschlag, übernommen. Betrieb und Installation: `docs/BETRIEB.md`.

Eckdaten:
- Eine Instanz je Server unter einer eigenen Domain (Beispiel: **`polder.example.org`**)
- App: **Polder**, Paketname **`com.lumamedien.polder`** (Debug: `com.lumamedien.polder.debug`), Verteilung als APK,
  von der Installation selbst gebaut und signiert
- Speicher: lokal auf dem Server oder auf einem Netzwerkspeicher (SMB/CIFS, SFTP; z. B. Hetzner Storage Box)

---

## 1. Ziel und Rahmen

Selbst betriebene Foto-/Video-Cloud für Familien und kleine Teams, mit eigener Android-App im Stil der Samsung-Galerie. Eigenentwicklung, kein Immich/Nextcloud. Dazu eine Web-Oberfläche für den Desktop-Browser (Abschnitt 12), die dieselbe API ohne Änderungen nutzt.

Nicht-Ziele (v1): Bildbearbeitung, Gesichtserkennung, öffentliche Freigabelinks, Teilen zwischen Nutzern, eigene Alben (später).

---

## 2. Gesamtarchitektur

```
 Android-App ──HTTPS (Bearer)──► nginx ──► PHP-FPM (API)
                                              │
                                   PostgreSQL (lokale SSD)
                                              │
                                   Spool (lokale SSD, Klartext, kurzlebig)
                                              │
                                   Worker (PHP-CLI, systemd)
                                     ├─ verschlüsseln + hochladen + verifizieren
                                     ├─ Vorschau-Pakete bauen
                                     ├─ Takeout-Import
                                     ├─ Papierkorb leeren (30 Tage)
                                     ├─ Integritätsprüfung (Scrubbing)
                                     └─ Benachrichtigungen (FCM-Push, SMTP-Mail)
                                              │
                                   SMB3-Mount (verschlüsselter Transport)
                                              │
                                   Hetzner Storage Box (nur Chiffrat, nur IDs)
```

Repository-Struktur (Monorepo):

```
/server    PHP 8.4 – API, Worker, CLI, Migrationen
/android   Kotlin – App
/deploy    nginx, systemd-Units, Watchdog, Backup-Skripte, Einrichtungsanleitung
/docs      Konzept, API-Spezifikation, Betriebshandbuch
```

---

## 3. Infrastruktur

### 3.1 Server
- Ein eigener Server (z. B. 2 vCPU, 4 GB RAM, 40 GB SSD genügen für wenige Nutzer). [E]
- Größe: Eine kleine SSD trägt System, Datenbank und Spool; der Takeout-Import läuft deshalb in kleinen Portionen (`--max-pending-gb`). Speicherplatz für Originale liegt im Daten-Speicher (lokal oder Netzwerkspeicher). Viel CPU braucht vor allem der Takeout-Import (Vorschauen).
- **Debian 13 (trixie)**: nginx, PHP 8.4-FPM, PostgreSQL 17, libvips (mit HEIF), ffmpeg (nur Standbilder aus Videos), exiftool, libraw.
- nginx statt Apache2: schlanker, gutes Verhalten bei großen Uploads und Range-Requests.

### 3.2 Datenbank [E]
PostgreSQL auf der Server-SSD, **niemals** auf der Storage Box. Gründe für Postgres: robuste Transaktionen, Jobqueue mit `SKIP LOCKED`, `LISTEN/NOTIFY`, WAL-Archivierung für Wiederherstellung auf einen beliebigen Zeitpunkt.

### 3.3 Storage Box
- Daten-Speicher lokal (Verzeichnis mit Markerdatei) oder auf einem Netzwerkspeicher. Beim Netzwerkspeicher Snapshots des Anbieters nutzen (z. B. täglich, 14 Stück).
- Netzwerkspeicher: Zugriff möglichst über **zwei getrennte Zugänge** (bei der Storage Box Sub-Accounts; der Haupt-Account liegt nie auf dem Server): einer für die Daten (Basisverzeichnis `polder`), einer für die Backups (Basisverzeichnis `backup`), je auf ein Verzeichnis beschränkt. Passwörter nur alphanumerisch.
- Zugriff auf den Netzwerkspeicher nur vom Server aus (beim Anbieter externe Erreichbarkeit abschalten, wo möglich).
- Anbindung: **SMB 3.1.1 mit Transportverschlüsselung (`seal`)**, eingebunden über systemd-`.mount` + `.automount`, und zwar dreimal: Daten-Mount (schreibend, `polder`), Verifikations-Mount (derselbe Daten-Sub-Account, nur lesbar, `cache=none`, für das Zurücklesen und Scrubbing) und Backup-Mount (Backup-Sub-Account, `postgres`). **Standard für neue Installationen ist SFTP über `rclone mount` (FUSE)** statt Kernel-SMB – gleiche drei Mounts, Pfade und Rechte; ein hängender Mount lässt sich im laufenden Betrieb lösen (Auslöser und Umstellung: `docs/BETRIEB.md`, Abschnitt 7, „Storage Box per SFTP“). SMB bleibt als Alternative.
- Ablage [E]: nur unter zufälliger ID, keine sprechenden Namen, keine inhaltliche Ordnerstruktur.
- Verteilung auf Verzeichnisse: 256 technische Unterordner nach den ersten zwei Hex-Zeichen der ID (`data/3f/3f9c…e1`). Sie verraten nichts über den Inhalt und halten die Verzeichnisse klein (sehr große Einzelverzeichnisse sind auf der Storage Box langsam).
- **Mehrere Storage Boxen:** Die hier beschriebene Box ist Box 1 eines Speicherpools. Weitere Boxen (eigener Daten- und Prüf-Mount `/mnt/storagebox-<n>`, `/mnt/storagebox-verify-<n>`, gleiche Optionen) werden nur aufgefüllt, nicht gespiegelt; jede Datei liegt auf genau einer Box (`blobs.box_id`), Neues kommt auf die Box mit dem meisten freien Platz. Datenbank- und Konfigurations-Backups bleiben auf Box 1. Details: `KONZEPT-DATEIEN-BACKUP.md` Abschnitt 2, Betrieb: `BETRIEB.md` „Weitere Storage Box anbinden“.

### 3.4 Ausfallsicherheit der Storage-Box-Verbindung [E]
Grundsatz: **Ein Upload gilt erst als gesichert, wenn die verschlüsselte Datei auf der Storage Box liegt und dort zurückgelesen und erfolgreich geprüft wurde.** Bis dahin bleibt die Datei auf der Server-SSD (Spool) *und* auf dem Handy.

1. **Spool zuerst:** Uploads landen immer zuerst auf der lokalen SSD (`fsync`). Die API funktioniert dadurch auch, wenn die Storage Box gerade weg ist. Ausnahme: sehr große Dateien (ab 4 GB bzw. wenn sie nicht in den Spool passen) gehen segmentweise direkt auf die Box und brauchen sie während der Übertragung (Abschnitt 15); auch für sie gilt: `verified` erst nach vollständigem Zurücklesen.
2. **Watchdog** (eigener systemd-Dienst, alle 10 s): `stat` einer Markerdatei mit Timeout. Bei Fehler: `umount -l`, sofort neu einbinden, Wartezeit zwischen Versuchen steigend bis max. 60 s. Nach 3 Fehlversuchen kritischer Alarm (Mail + Push).
3. **Worker** schreibt atomar: `<id>.part` → `fsync` → `rename` → vollständig zurücklesen und entschlüsseln (prüft jeden Authentifizierungs-Tag) → erst dann Status `verified` und Spool-Datei löschen.
4. Storage Box nicht erreichbar → Worker pausiert, Spool wächst. Lesezugriffe der App bekommen `503 + Retry-After`, die App versucht es automatisch erneut. Es geht nichts verloren, es dauert nur länger.
5. **Spool-Schutz:** Bei < 15 % freiem Platz nimmt die API keine neuen Uploads an (`507`). Das Handy behält die Dateien und versucht es später. Ab < 25 %: Warnung per Push.
6. **Scrubbing:** Ein wöchentlicher Job prüft rotierend einen Teil aller Dateien (Entschlüsseln + Hash-Vergleich), sodass jede Datei regelmäßig vollständig geprüft wird.

### 3.5 Backups
| Was | Wie | Wohin |
|---|---|---|
| Originale, Vorschau-Pakete | liegen bereits verschlüsselt auf der Box | Storage-Box-Snapshots [E] |
| PostgreSQL | pgBackRest: täglich Voll-/Differenzbackup + laufendes WAL-Archiv, verschlüsseltes Repository | Storage Box (eigenes Verzeichnis) |
| Konfiguration | verschlüsseltes Archiv, täglich | Storage Box |
| Hauptschlüssel | **offline**: Papier (Base64 + QR) + USB-Stick, an zwei Orten | nie auf der Box [E] |

Jede verschlüsselte Datei enthält zusätzlich ihre eigenen Metadaten (verschlüsselt, s. 4.2). Damit lässt sich die komplette Bibliothek **auch ohne Datenbank** allein aus Storage Box + Hauptschlüssel wiederherstellen (`polder recover:scan`).

Ein zweites, räumlich getrenntes Backup gibt es vorerst nicht, eventuell später. [E]

### 3.6 Härtung
SSH nur per Schlüssel, Firewall (nftables, ggf. zusätzlich die des Hosters; nur 22/80/443), unattended-upgrades, fail2ban, TLS über Let's Encrypt, HSTS. Getrennte Systembenutzer für PHP-FPM und Worker. Medien liegen nie unter dem Web-Root.

### 3.7 Benachrichtigungen [E]
- **Firebase Cloud Messaging (FCM)** für Push-Nachrichten an die App. Empfänger sind die Geräte aller Konten mit `is_admin = true` (Verwaltung → Konten bzw. `polder user:set --admin=1`).
- **Kritische Meldungen zusätzlich per Mail** über SMTP an `ALERT_MAIL_TO` (Betreiber-Adresse aus der Installation).
- Kritisch: Storage Box dauerhaft nicht erreichbar, Verifizierung oder Scrubbing fehlgeschlagen, Backup fehlgeschlagen, Spool fast voll, Hauptschlüssel nicht lesbar.
- Nur Push: neues wartendes Konto, Takeout-Import fertig, Warnungen (z. B. Spool > 75 %).
- Push-Nachrichten enthalten keine Inhalte wie Dateinamen oder Bilder, nur Status und Hinweis.

---

## 4. Verschlüsselung [E]

### 4.1 Schlüsselhierarchie
- **Hauptschlüssel (KEK)**, 256 Bit, versioniert, Datei auf der Server-SSD (`/etc/polder/keys/kek-<version>`, Rechte `0640 root:polder-keys`; nur `polder` und `polder-api` sind in der Gruppe). Nie auf der Storage Box.
- **Pro Datei ein zufälliger Datenschlüssel (DEK)**, mit dem KEK verschlüsselt („Envelope Encryption“). Beim Schlüsselwechsel werden nur die DEKs neu verschlüsselt, nicht die Daten.
- Bibliothek: **libsodium** (in PHP 8 enthalten).

### 4.2 Dateiformat „LMC1“ (Originale)
```
Header:  Magic "LMC1" | Version | KEK-Version | verschlüsselter DEK | Nonce-Präfix
         | verschlüsselter Metadatenblock (Nutzer, SHA-256, Dateiname, MIME, Aufnahmedatum, Herkunft)
Body:    Chunk 0 … Chunk n   (je 1 MiB Klartext → XChaCha20-Poly1305, 16 Byte Tag)
```
- Nonce pro Chunk = Präfix + Chunk-Index. Associated Data = Datei-ID + Chunk-Index + „letzter Chunk“-Flag. Das schützt gegen Vertauschen, Abschneiden und Austausch zwischen Dateien.
- **Chunks erlauben wahlfreien Zugriff:** Bei HTTP-Range-Anfragen (z. B. Spulen im Video) entschlüsselt der Server nur die betroffenen Chunks.

### 4.3 Vorschau-Pakete „LMP1“
- Pro Nutzer, Monat (nach Aufnahmedatum) und Variante ein Paket. [E] Varianten: `thumb` (Rastervorschau) und `large` (2048 px, nur RAW/HEIC, s. 8.4).
- Paket = Header (wie oben) + Einträge, **jede Vorschau einzeln verschlüsselt** + verschlüsselter Index am Ende.
- Pakete werden nie verändert. Kommen später Bilder für einen Monat dazu, entsteht ein weiteres **Segment**. Ein nächtlicher Job fasst Segmente zusammen und löscht alte erst nach Prüfung.
- Die DB speichert pro Vorschau Paket-ID, Offset und Länge → Einzelabruf ohne ganzes Paket.
- Neue Vorschauen liegen bis zum nächsten Paketbau im Spool und werden von dort ausgeliefert.

---

## 5. Login und Zugriff [E]

### 5.1 Ablauf
1. App: Google-Login über **Credential Manager** („Sign in with Google“), `serverClientId` = Web-Client-ID des eigenen Google-Cloud-Projekts der Instanz (die App holt sie vom Server, GET /auth/config). Ohne Google: Anmeldung mit E-Mail und Passwort (`POST /api/v1/auth/password`).
2. App → `POST /api/v1/auth/google { idToken, deviceName }`.
3. Server prüft **einmalig**: Signatur (Google-JWKS, gecacht), `iss`, `aud` = eigene Client-ID, `azp` = Android-Client-ID, `exp`, `email_verified`.
4. Konto wird über Googles stabile `sub`-ID gefunden (nicht über die E-Mail).
5. **Unbekannter Login → neues Konto mit Status `pending`.** Der Server antwortet mit `403 account_pending`, die App zeigt „Konto wartet auf Freischaltung“. Push an Admin-Geräte.
6. **Freischaltung direkt in der Datenbank** (keine CLI): `UPDATE users SET status = 'active' WHERE id = …;` (Id vorher per `SELECT` ermitteln; die E-Mail ist nicht eindeutig) Sperre: `status = 'blocked'`.
7. Bei aktivem Konto erzeugt der Server ein **eigenes Sitzungs-Token**: 256 Bit Zufall, Präfix `lmc_`. In der DB steht nur der SHA-256-Hash. Ein Token pro Gerät, einzeln widerrufbar.
8. **Laufzeit: 180 Tage, bei Nutzung verlängert.**

### 5.2 Jede Anfrage
- `Authorization: Bearer lmc_…` – **niemals in URLs**.
- Pro Anfrage **eine** indizierte Abfrage: Token-Hash → Sitzung gültig? → Nutzer `active`? Eine Sperre wirkt also sofort.
- Alle Datenabfragen sind fest an die `user_id` gebunden (zentrale Repository-Schicht, kein Abfragepfad ohne Nutzerfilter). Automatisierte Tests prüfen, dass Fremdzugriffe scheitern.
- Keine öffentlichen Links. Bilder (Coil) und Videos (Media3/ExoPlayer) werden mit Header geladen.
- Rate-Limiting für Login und Uploads (nginx `limit_req`).

### 5.3 Admin-Werkzeuge (CLI auf dem Server)
`polder session:list|revoke`, `polder storage:status|verify|list|register|set`, `polder key:rotate`, `polder import:takeout`, `polder import:report`, `polder recover:scan`. Konten werden ausschließlich über die Datenbank verwaltet. [E]

---

## 6. Datenmodell (PostgreSQL)

| Tabelle | Zweck / wichtigste Felder |
|---|---|
| `users` | `id`, `google_sub` (unique), `email`, `display_name`, `status` (`pending`/`active`/`blocked`), `is_admin`, `created_at`, `activated_at` |
| `sessions` | `id`, `user_id`, `token_hash` (unique), `device_name`, `fcm_token`, `created_at`, `last_used_at`, `expires_at`, `revoked_at` |
| `blobs` | eine verschlüsselte Datei auf der Box: `id`, `user_id`, `storage_key`, `kind` (`original`/`pack`), `size_plain`, `size_enc`, `kek_version`, `state` (`spooled`→`stored`→`verified`/`failed`/`deleting`/`deleted`), `spool_path`, `verified_at`, `last_scrubbed_at` (der verschlüsselte Datenschlüssel steht nur im Dateikopf, nicht in der DB) |
| `media` | ein Foto/Video: `id`, `user_id`, `original_blob_id`, `sha256` (**unique je Nutzer**), `media_type`, `mime`, `is_raw`, `size`, `width`, `height`, `duration_ms`, `taken_at`, `taken_at_offset`, `taken_at_source` (`exif`/`json`/`file`), `latitude`, `longitude`, `altitude`, `description`, `is_favorite`, `archived_at`, `trashed_at`, `created_at` |
| `media_links` | Verknüpfungen zwischen Medien: `media_id`, `related_media_id`, `kind` (`edited_from` = bearbeitete Version → Original; `raw_pair` = RAW ↔ JPEG derselben Aufnahme; `motion_part` = Video eines Bewegungsfotos) |
| `media_sources` | **Rohdaten der Herkunft**, mehrere pro Medium möglich: `media_id`, `origin` (`device`/`google_takeout`), `session_id`, `relative_path`, `bucket_display_name`, `owner_package_name`, `original_filename`, `mediastore_date_added`, `mediastore_date_modified`, `takeout_path`, `takeout_album`, `takeout_device_folder`, `raw_json` (JSONB, vollständige Rohdaten), `is_primary` (Ordner fürs Zurückspielen), `created_at` |
| `previews` | `media_id`, `variant` (`thumb`/`large`), `user_id`, `period`, `pack_id` (leer, solange im Spool), `pack_index`, `pack_offset`, `pack_length`, `spool_path`, `width`, `height`, `format`, `generated_by` |
| `preview_packs` | `id`, `user_id`, `period` (YYYY-MM), `variant`, `segment`, `blob_id`, `entry_count`, `state` |
| `albums` / `album_items` | Google-Alben aus Takeout (`origin = google_takeout`, `title`, `description`); eigene Alben später |
| `people` / `media_people` | Personennamen aus Takeout (`name`) und deren Zuordnung zu Medien |
| `changes` | Änderungsprotokoll für die Synchronisierung: `user_id`, `seq`, `txid`, `entity` (`media`/`album`/`person`), `entity_id`, `op` (`upsert`/`delete`) |
| `jobs` | Jobqueue: `type`, `payload`, `state`, `attempts`, `run_after`, `last_error` |
| `uploads` | laufende, fortsetzbare Uploads: `id`, `user_id`, `sha256`, `size`, `received`, `spool_path`, `expires_at` |
| `import_runs` / `import_entries` | Takeout-Import, siehe Kapitel 10 |
| `source_rules` | Regeln für die Anzeige-Kategorien (Kapitel 7) |
| `audit_log` | Logins, neue/gesperrte Konten, Löschungen, Admin-Aktionen |
| `system_state` | Schlüssel/Wert für Alarm-Entprellung, Scheduler-Zeitpunkte u. ä. |

---

## 7. Herkunft der Medien [E]

- Gespeichert werden **nur Rohdaten** (`RELATIVE_PATH`, `BUCKET_DISPLAY_NAME`, `OWNER_PACKAGE_NAME`, Dateiname, EXIF-Datum, SHA-256).
- Die Kategorie („Kamera“, „WhatsApp“, „Instagram“, „Snapchat“, „Screenshots“, „Google-Import“ …) wird **beim Anzeigen** aus einer **Regeltabelle** abgeleitet.
- Die Regeln liegen **auf dem Server** (Tabelle `source_rules`, versioniert) und werden an die App ausgeliefert. So lassen sich neue WhatsApp-Pfade ohne App-Update nachziehen, und der spätere Web-Client nutzt dieselben Regeln.
- Beispiele: `owner_package_name = com.whatsapp` → WhatsApp; `relative_path LIKE 'Android/media/com.whatsapp/%'` → WhatsApp; `relative_path LIKE 'DCIM/Camera/%'` → Kamera; `origin = google_takeout` → Google-Import (+ Album).
- **Zurückspielen:** Die Datei wird mit Originalordner, Originaldateiname und Aufnahmedatum angelegt.
  - Liegt dieselbe Datei in mehreren Ordnern, wird sie **nur in einen** zurückgespielt: den zuerst gesicherten (`is_primary`). [E]
  - Normale Ordner (`DCIM/`, `Pictures/` …) über MediaStore.
  - Ordner unter `Android/media/<fremde App>/` (z. B. WhatsApp) nur mit „Zugriff auf alle Dateien“ (`MANAGE_EXTERNAL_STORAGE`). Diese Berechtigung ist optional und wird erst beim Zurückspielen angefragt; das ist möglich, weil die App nur als APK verteilt wird. Ohne Berechtigung landet die Datei ersatzweise in `Pictures/<Albumname>/`.

---

## 8. Android-App

### 8.1 Technik
- Kotlin, Jetpack Compose, Material 3 mit eigenem One-UI-ähnlichem Theme, Hilt, Room (lokale Metadaten), WorkManager, OkHttp/Retrofit, Coil 3, Media3/ExoPlayer, Firebase Cloud Messaging.
- `minSdk 30` (Android 11), `targetSdk` aktuell.
- Sitzungs-Token verschlüsselt über den Android Keystore.
- Build-Typen: `release` (signierte APK) und `debug`; beide mit experimentellem CloudMediaProvider (s. 9.3).

### 8.2 Oberfläche (an Samsung-Galerie angelehnt)
- Untere Navigation: **Bilder · Alben · Menü**.
- **Bilder:** Zeitleiste mit großem, einklappendem Titelbereich (One-UI-typisch), Datums-Überschriften, **Pinch-Zoom** zwischen Ansichten (Jahr/Monat/Tag, Spaltenanzahl), Schnell-Scrollleiste mit Datumsanzeige, Mehrfachauswahl per langem Druck + Ziehen. Archivierte Medien erscheinen nicht in der Zeitleiste.
- **Alben:** Kacheln je Ordner (`BUCKET_DISPLAY_NAME`) bzw. abgeleiteter Kategorie (Kamera, WhatsApp, Screenshots …), Google-Alben, Favoriten, Archiv, Personen (aus Takeout).
- **Einzelansicht:** schwarzer Hintergrund, Wischen links/rechts, Zoom, Leiste unten (Favorit · Teilen · Löschen · Mehr), Hochwischen → Details (Datum, Ort, Beschreibung, Personen, Datei, Herkunft).
  - Bearbeitete Fotos: angezeigt wird die bearbeitete Version, „Original anzeigen“ unter Mehr.
  - RAW+JPEG derselben Aufnahme: eine Kachel mit RAW-Kennzeichen, beide Dateien abrufbar.
- **Menü:** Papierkorb, Sicherungsstatus, Einstellungen, Geräte/Sitzungen, Abmelden.
- Nachgebaut werden Aufbau und Bedienung, keine Samsung-Grafiken oder -Schriften (urheberrechtlich geschützt).
- Status pro Medium: nur lokal · wird hochgeladen · gesichert (= `verified` auf der Box).

### 8.3 Sicherung (Upload)
1. Berechtigungen: `READ_MEDIA_IMAGES`, `READ_MEDIA_VIDEO`, **`ACCESS_MEDIA_LOCATION`** + `MediaStore.setRequireOriginal()`. Ohne das entfernt Android die GPS-Daten aus den Dateien.
2. Neue Dateien erkennen: MediaStore-Generationen (`GENERATION_MODIFIED`) inkrementell, dazu `ContentObserver` und ein periodischer Worker.
3. Hash (SHA-256) auf dem Gerät → `POST /media/check`. Schon vorhanden → nur die Herkunft nachtragen, kein Upload.
4. **Fortsetzbarer Upload** in 8-MiB-Stücken. Nach einem Abbruch geht es an der letzten Position weiter. Der Server prüft am Ende den Hash.
5. Vorschauen erzeugt das Handy (s. 8.4) und lädt sie separat hoch.
6. Erstsicherung großer Bibliotheken: unter Android 14+ als „User-Initiated Data Transfer Job“ (`BackupJobService`, wenn der Nutzer die Sicherung selbst startet), sonst WorkManager mit Benachrichtigung im Vordergrund (Dienst-Typ `dataSync`).
7. Standard-Bedingungen: **nur WLAN; Videos nur beim Laden.** In den Einstellungen änderbar.
8. Die App löscht **nie** automatisch lokale Originale.
9. **Löschen am Handy (außerhalb der App) → die Cloud behält die Datei** (reines Backup). [E]

### 8.4 Vorschauen [E]
| Variante | Für | Größe | Erzeugt von | Dauerhaft lokal | Storage Box |
|---|---|---|---|---|---|
| `thumb` | alle Medien (bei Videos ein Standbild) | ~320 px, WebP, ~15–25 KB | Handy (Takeout: Server) | **ja** (`filesDir`, nicht Cache) | Monatspaket |
| `large` | **nur RAW und HEIC** | 2048 px, WebP | Handy (Takeout: Server) | **nein**, nur im Cache | Monatspaket |

- Vollbildansicht anderer Formate (JPEG, PNG …) lädt das Original.
- Videos: nur ein Vorschaubild, **keine eigene Videovorschau**. Abgespielt wird das Original per Streaming.
- RAW auf dem Handy: DNG kann Android meist selbst decodieren. Bei CR3/NEF/ARW o. ä. wird die eingebettete JPEG-Vorschau genutzt. Gelingt beides nicht, erzeugt der Server die Vorschau (libraw).

### 8.5 Neues Handy [E]
1. Login → Metadaten über den Änderungs-Feed laden (neueste zuerst, seitenweise).
2. `thumb`-Pakete **monatsweise, neueste zuerst** im Hintergrund laden. Ein Paket ist eine einzige Anfrage, das geht auch bei vielen kleinen Bildern schnell.
3. Originale und `large`-Vorschauen nur bei Bedarf (Anzeige, Teilen, Zurückspielen).

### 8.6 Anzeige & Streaming
- Coil mit eigenem Fetcher: zuerst der lokale Vorschau-Speicher, dann das Netz (mit Header).
- Videos: Media3 `OkHttpDataSource` mit Authorization-Header, HTTP-Range und begrenztem Plattencache (`SimpleCache`, LRU).
- Cache für `large`-Vorschauen und Originale: begrenzt (Standard 2 GB, einstellbar), LRU.
- 360°-Aufnahmen (Insta360 X5, equirektangulare Exporte): eigene OpenGL-Ansicht, gestreamt wird das Original bzw. das Proxy-Video der Kamera – siehe `KONZEPT-360.md`.

---

## 9. Teilen mit anderen Apps [E]

### 9.1 FileProvider (Teilen aus der App)
- Ist die Datei noch lokal im MediaStore und lesbar, wird deren URI direkt geteilt.
- Sonst: Original laden → `cacheDir/share/` → `FileProvider`-URI mit `FLAG_GRANT_READ_URI_PERMISSION` → Teilen-Dialog. Nach 24 h aufräumen, Cache höchstens 2 GiB.
- Vorab prüft die App Menge (höchstens 500), freien Platz und fragt bei vielen oder großen Downloads nach; Fortschritt und Abbrechen gibt es während des Ladens.

### 9.2 DocumentsProvider
- Eintrag „Polder“ im System-Dateiauswahldialog („Durchsuchen“), nur lesend, nur mit Anmeldung (auch bestehende URI-Berechtigungen anderer Apps gelten nach dem Abmelden nicht mehr).
- Struktur: `Zeitleiste/<Jahr>/<Monat>`, `Alben/<Kategorie oder Google-Album>` (die Herkunfts-Kategorien liegen unter „Alben“), `Personen/<Name>`, `Favoriten`.
- Vorschaubilder kommen aus dem lokalen Speicher (`openDocumentThumbnail`); fehlende werden mit Zeitgrenze nachgeladen.
- Dateien werden über `StorageManager.openProxyFileDescriptor` mit Range-Anfragen gestreamt. Die fremde App kann sofort lesen, auch bei großen Videos (Blöcke mit Vorausladen, Seek lädt nur den nötigen Bereich).
- Gleiche Dateinamen in einem Ordner werden mit kurzem ID-Anhang unterscheidbar gemacht.

### 9.3 CloudMediaProvider (experimentell, Debug und Release)
- In beiden Builds im Manifest (ab Android 13 aktiv). Aktivierung per `adb shell device_config put mediaprovider allowed_cloud_providers "com.google.android.apps.photos,com.lumamedien.polder"` + `device_config set_sync_disabled_for_tests persistent` und Auswahl in „Einstellungen für Cloud-Medien“ (Details: `android/CLOUD_PICKER.md`). **Kein offizieller Weg, ohne adb kein Eintrag.** Pro Gerät ist nur ein Anbieter aktiv; Google Fotos bleibt in der Liste erlaubt.

---

## 10. Google-Takeout-Import [E]


### 10.1 Bereitstellung der ZIPs
Die Takeout-ZIPs kommen **nicht unverschlüsselt auf die Storage Box**, weil die Snapshots die Klartext-Kopien sonst wochenlang aufbewahren würden. Stattdessen: ein temporäres Volume bzw. eine eigene Platte am Server (oder eine eigene Import-Freigabe), Upload per SFTP, nach erfolgreichem Import wieder entfernen. Die Größe richtet sich nach der **tatsächlichen Fotomenge** (Summe der ZIPs + ca. 10 %). Export bei Google: nur „Google Fotos“, Format **ZIP** (kein `.tgz`); ein Export mit allen Google-Produkten ist viel größer, davon werden nur die ZIPs mit Google-Fotos-Inhalten hochgeladen. Die Dateien werden direkt aus den ZIPs gelesen, ohne alles zu entpacken. Bei kleiner Server-SSD läuft der Import mit `--max-pending-gb=5`.

### 10.2 Ablauf (`polder import:takeout --user=<id> <verzeichnis>`)
Läuft idempotent und fortsetzbar. Jeder Schritt speichert seinen Stand in `import_entries`.

1. **Indizieren:** Alle ZIPs einlesen und jeden Eintrag erfassen. Mediendatei und JSON können in **verschiedenen ZIPs** liegen, deshalb wird erst nach dem vollständigen Index zugeordnet.
2. **Ordner einordnen:** Jahresordner („Photos from 2019“ / „Fotos von 2019“) sind kein Album. Andere Ordner sind Alben, Titel und Beschreibung aus deren `metadata.json`. Archiv- und Papierkorb-Ordner werden erkannt.
3. **JSON zuordnen** (in dieser Reihenfolge):
   1. `title`-Feld im JSON = Originaldateiname im selben Ordner,
   2. exakte Namen: `<datei>.json`, `<datei>.supplemental-metadata.json`,
   3. **gekürzte Namen** (Gesamtlänge ~51 Zeichen; kann mitten in `.supplemental-metadata` abbrechen): eindeutiger Präfix-Abgleich im selben Ordner,
   4. Duplikatzähler: `IMG(1).jpg` ↔ `IMG.jpg(1).json` / `IMG.jpg.supplemental-metadata(1).json`,
   5. Begleitdateien (bearbeitete Version, Videos von Bewegungs-/Live-Fotos) erben das JSON der Hauptdatei.
   Nicht zuordenbare Dateien bekommen EXIF- bzw. Dateidatum und stehen im Importbericht.
4. **Hash & Duplikate:** SHA-256 je Datei. Bei gleichem Hash (Jahresordner + Albumordner, oder schon vom Handy gesichert) wird die Datei **nur einmal** gespeichert, behält aber alle Albenzuordnungen und Herkunftseinträge.
5. **Bearbeitete Fotos** (`-bearbeitet`, `-edited` und weitere Sprachvarianten): **beide Versionen speichern**, über `media_links` (`edited_from`) verknüpfen, in der App die bearbeitete Version zeigen. [E]
6. **Übernommene Metadaten** – alles, was möglich und sinnvoll ist [E]:
   | Takeout | Übernahme |
   |---|---|
   | `photoTakenTime` | Aufnahmedatum (EXIF mit Zeitzone hat Vorrang) |
   | `geoData` / `geoDataExif` | Ort inkl. Höhe (EXIF hat Vorrang) |
   | `description` | Beschreibung |
   | `favorited` | Favorit |
   | `people[].name` | Personen |
   | Album-Ordner + `metadata.json` | Google-Alben inkl. Beschreibung |
   | `archived` | archiviert (nicht in der Zeitleiste, im Album „Archiv“) |
   | `trashed` / Papierkorb-Ordner | in den Papierkorb, Frist 30 Tage ab Import |
   | `googlePhotosOrigin…deviceFolder.localFolderName` | Rohdaten der Herkunft. Damit lässt sich teilweise doch die Ursprungs-App (z. B. „WhatsApp Images“) erkennen |
   | `creationTime`, `imageViews`, `url` u. a. | nur in `raw_json` |
   Das komplette JSON wird immer als Rohdaten gespeichert (`raw_json`).
7. **Vorschauen** erzeugt der Server einmalig selbst, im gleichen Format wie das Handy: libvips (JPEG/HEIC/PNG/WebP), libraw/exiftool (RAW), ffmpeg (Standbild aus Videos). `large` nur für RAW/HEIC.
8. **Herkunft:** `origin = google_takeout` + Google-Album.
9. **Speichern** auf demselben Weg wie normale Uploads (Spool → verschlüsseln → Box → prüfen). Damit der Spool nicht vollläuft, arbeitet der Import in Portionen und wartet, bis der Worker hinterherkommt.
10. **Bericht** (`polder import:report`): importiert / Duplikate / ohne JSON / Fehler, mit Liste aller Problemfälle. Push bei Abschluss.

---

## 11. Server-API (Auszug)

Basis: `https://polder.example.org/api/v1`, JSON. Authorization-Header bei allen Endpunkten außer Login und Health.

| Methode | Pfad | Zweck |
|---|---|---|
| POST | `/auth/google` | ID-Token prüfen → Sitzungs-Token (oder `403 account_pending`) |
| POST | `/auth/logout` | aktuelle Sitzung beenden |
| GET/DELETE | `/sessions[/{id}]` | eigene Geräte/Sitzungen |
| PUT | `/sessions/current/fcm-token` | Push-Token des Geräts |
| POST | `/media/check` | Liste von Hashes → schon vorhanden? |
| POST | `/uploads` | Upload anlegen (Hash, Größe, Rohdaten der Herkunft) |
| HEAD/PATCH | `/uploads/{id}` | Stand abfragen / Stück anhängen (`Upload-Offset`) |
| POST | `/uploads/{id}/complete` | abschließen, Hash prüfen |
| PUT | `/media/{id}/previews/{variant}` | Vorschau vom Handy |
| GET | `/sync/changes?cursor=` | Änderungs-Feed |
| GET | `/media?cursor=&limit=` | Zeitleiste seitenweise |
| GET/PATCH/DELETE | `/media/{id}` | Details / Favorit, Archiv, Beschreibung / in den Papierkorb |
| POST | `/media/{id}/restore` | aus dem Papierkorb holen |
| DELETE | `/trash/{id}` | endgültig löschen |
| GET | `/media/{id}/original` | Original (Range-fähig) |
| GET | `/media/{id}/previews/{variant}` | einzelne Vorschau |
| GET | `/packs?variant=thumb`, `/packs/{id}` | Paketliste / Paket herunterladen |
| GET | `/albums`, `/albums/{id}/media` | Google-Alben |
| GET | `/people`, `/people/{id}/media` | Personen |
| GET | `/source-rules` | Kategorieregeln |
| GET | `/health` | Status ohne Details |

Die vollständige Spezifikation steht in `docs/API.md` (verbindlicher Vertrag; eine OpenAPI-Datei ist nicht vorgesehen).

Server-Technik: Slim 4 + PHP-DI, PDO (kein ORM), `firebase/php-jwt` für Google-Token, FCM HTTP v1 (Service-Account), SMTP über Symfony Mailer, eigene SQL-Migrationen, PHPUnit, PHPStan (Level 6). Worker laufen als langlebige PHP-CLI-Prozesse unter systemd.

### 11.1 Papierkorb [E]
Löschen in der App → Papierkorb, nach **30 Tagen** endgültig gelöscht (Datei auf der Box, Vorschauen beim nächsten Paketbau, DB-Einträge). Die Storage-Box-Snapshots halten gelöschte Dateien zusätzlich noch eine Weile vor.

---

## 12. Web-Oberfläche

Desktop-Oberfläche unter `https://polder.example.org/` im Stil der Samsung Galerie (One UI 7): Seitenleiste (Geräte, Backups, Dashboard, dann Fotos mit Alben, Favoriten, Videos, Archiv, Papierkorb und Dateien – nur die aktiven Module, siehe Betrieb 2.10), rechts das Raster; Hell/Dunkel nach System. Code in `web/`, Betrieb in `docs/BETRIEB.md` (2.11). Die API bleibt unverändert; was sie nicht kann, kann auch die Web-Oberfläche nicht (z. B. Kamera-Modell/EXIF-Details, eigene Alben).

### 12.1 Technik
- **Kein Build-Schritt:** HTML, CSS und native JavaScript-Module ohne Framework und ohne Abhängigkeiten. nginx liefert `web/` direkt aus dem Git-Checkout aus; `polder-update` (git pull) aktualisiert sie mit, auf dem Server ist kein Node nötig. Ohne Hash-Dateinamen gilt `Cache-Control: no-cache` (Nachfrage per ETag, meist `304`). Reine Logik (LMB1-Leser, SHA-256, Datum, Herkunftsregeln, Filter, Raster-Layout) ist in Modulen ohne DOM gekapselt und getestet (`node --test "web/tests/*.test.mjs"`, GitHub-Workflow „Web“).
- **Medienliste wie in der App:** Erstsynchronisierung `GET /sync/state` → `GET /media?limit=1000` seitenweise (neueste zuerst, die Zeitleiste steht schon nach der ersten Seite) → `GET /albums`, `/people`, `/source-rules`; danach nur noch `GET /sync/changes` (jede Minute und beim Zurückkehren in den Tab). Im Speicher liegt je Medium ein schlanker Eintrag (~100 Byte: Zeit, Typ, Flags, Herkunftskategorie, Alben/Personen, Verknüpfungen); Details holt die Einzelansicht mit `GET /media/{id}`. Filter und Verknüpfungsregeln (bearbeitet/RAW+JPEG/Bewegungsfoto) sind dieselben wie in der App. Gemessen mit 100.000 Medien: erste Kacheln nach ~1 s, vollständige Liste nach ~15–20 s, ~100 MB JS-Speicher; Neustart aus IndexedDB unter 1 s.
- **Raster:** virtualisiert (nur sichtbare Zeilen im DOM, Zeilenhöhen in typisierten Feldern), Tagesköpfe „Heute“, „Gestern“, „14. Okt.“, Zoomstufen 4/5/6/8/10/12 Spalten und Monatsansicht (Strg + Mausrad, Trackpad-Pinch, Knöpfe), Schnellscroll-Leiste mit Monats-Blase und Jahresmarken, Mehrfachauswahl mit Klick, Umschalt- und Strg-Klick sowie Tageskopf.
- **Vorschauen:** per `fetch` mit `Authorization`-Header, angezeigt als Object-URL. Für sichtbare Monate wird das Monatspaket gezogen (`GET /packs/{id}`, LMB1 wird stromweise gelesen, Kacheln erscheinen schon während des Downloads), sofern der Monat zusammen höchstens 48 MB hat; sonst und für noch nicht verpackte Vorschauen einzeln (`GET /media/{id}/previews/thumb`, bleibt im HTTP-Cache des Browsers). Einzelanfragen laufen über einen Token-Bucket (8/s, höchstens 4 parallel), Pakete höchstens 2 gleichzeitig – so bleibt die Seite auch dann unter der nginx-Grenze (20/s je IP), wenn das Handy im selben Netz sichert, und belegt nicht alle PHP-FPM-Prozesse. Ein LRU mit 256 MB Budget gibt Object-URLs wieder frei; nicht mehr sichtbare Einzelanfragen werden abgebrochen.
- **Einzelansicht:** zuerst die vorhandene Vorschau, dann das Original (JPEG, PNG, WebP, GIF, AVIF, BMP bis 60 MB) bzw. die große Vorschau (RAW/HEIC, die der Browser nicht darstellen kann) – ebenfalls per `fetch` als Blob, Nachbarn werden vorgeladen. Zoom per Mausrad/Doppelklick, Verschieben per Ziehen, Pfeiltasten, Esc, `i` für Details. Details: Datum mit Zeitzone und Quelle, Datei, Auflösung, Ort (Link zu OpenStreetMap), Alben, Personen, Herkunft(en), Sicherungsstand; Beschreibung bearbeitbar (`PATCH /media/{id}`).
- **Videos und Downloads über einen Service Worker** (`web/sw.js`): Die Seite vergibt je Medium eine zufällige Marke und nutzt `/_sw/stream/<marke>` als `<video>`-Quelle bzw. `/_sw/download/<marke>` in einem unsichtbaren iframe. Der Service Worker erfragt Medien-ID und Token bei der eigenen Seite (MessageChannel), setzt den Header und reicht `Range` an `GET /media/{id}/original` durch. Begründung: Der Browser streamt mit Spulen und sofortigem Start, große Dateien laufen ohne Umweg über den Arbeitsspeicher in den Download-Manager, und das Token steht nie in einer URL. MediaSource scheidet aus, weil Handy-Videos normales (nicht fragmentiertes) MP4 sind; „ganz als Blob laden“ ist nur der Rückfallweg ohne Service Worker (z. B. Neu laden mit Umschalt, private Firefox-Fenster). Fremde Seiten kennen keine Marke (unbekannt → 404), Download-Marken gelten einmal.
- **Hochladen:** Drag & Drop (auch Ordner) oder Dateiauswahl. SHA-256 im Web Worker (bis 256 MB per WebCrypto, darüber stückweise mit eigener Implementierung), `POST /uploads` („exists“ → fertig), Stücke zu 8 MiB per `PATCH` mit `Upload-Offset` (XHR für den Fortschritt), Wiederaufnahme nach Abbruch (`409 offset_mismatch`, `GET /uploads/{id}`, auch nach Neuladen der Seite, weil der Server offene Uploads je Hash fortsetzt), dann `complete`. Herkunft: `bucketDisplayName` = „Web-Upload“ bzw. Ordnername, `relativePath` = Ordnerpfad bei Ordnern, Gerät = Sitzungsname („Browser (Chrome, Windows)“), `takenAt` = Änderungsdatum der Datei mit `takenAtSource: "file"` (schwache Quelle: der Server ersetzt sie beim Auslesen durch das EXIF-Datum). Für Formate, die der Browser lesen kann, wird sofort eine Vorschau (320 px WebP) erzeugt und mit `PUT /media/{id}/previews/thumb` hochgeladen; sonst erzeugt sie der Server.
- **360°-Aufnahmen:** WebGL-Ansicht zum Umsehen in der Einzelansicht, Kennzeichen „360°“ im Raster – siehe `KONZEPT-360.md`.
- **Anmeldung:** Google Identity Services („Sign in with Google“, Popup) mit der Web-Client-ID; das ID-Token geht an `POST /auth/google` mit `deviceName` „Browser (Chrome, Windows)“, `deviceModel` „Chrome 141“, `appVersion` „web-…“ und einer zufälligen `installationId` je Browser (bleibt beim Abmelden erhalten → eine Sitzung je Browser unter „Geräte“). Wartende und gesperrte Konten bekommen dieselben Hinweise wie in der App. Abmelden = `POST /auth/logout`; ein `401` führt jederzeit zurück zur Anmeldung.

### 12.2 Token-Speicherung und Sicherheit
- **Token:** Standard „Angemeldet bleiben“ → `localStorage` (gilt für alle Tabs, übersteht Neustarts, 180 Tage wie in der App); ohne Haken → `sessionStorage` (nur dieser Tab) und keine lokale Medienliste. Abwägung: Ein HttpOnly-Cookie wäre für Skripte unsichtbar, verlangt aber CSRF-Schutz, Cookie-Auth im Server und weicht vom Bearer-Vertrag ab (Token nie in URLs, gleiche API für App und Web). Das Restrisiko von `localStorage` ist eingeschleuster Code; dagegen steht eine strikte CSP: nur eigene Skripte und `https://accounts.google.com/gsi/client`, kein Inline-Skript, kein `eval`, keine fremden CDNs, `connect-src` nur eigene Domain und GIS, `frame-ancestors 'none'`, `object-src 'none'`, `base-uri 'none'`, `form-action 'none'`. Daten werden nie als HTML eingesetzt (nur Textknoten). Inline-*Stile* sind erlaubt, weil der Google-Anmeldeknopf sie einfügt; die eigene Oberfläche setzt Stile nur über CSSOM.
- **Weitere Header:** `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy` (Kamera, Mikrofon, Standort, Zahlungen … aus), `Cross-Origin-Opener-Policy: same-origin-allow-popups` (nötig für das Google-Popup), `Cross-Origin-Resource-Policy: same-origin`, HSTS, `nosniff`, `X-Robots-Tag: noindex`.
- **Daten im Browser:** Vorschauen und Originale nur im Arbeitsspeicher bzw. HTTP-Cache (Vorschauen `private, immutable`, Originale `private, max-age=86400`); die schlanke Medienliste nur bei „Angemeldet bleiben“ in IndexedDB (in Blöcken zu 1000 Einträgen). Abmelden löscht Token, Medienliste und Object-URLs und verwirft die Marken im Service Worker.

### 12.3 Grenzen
- Kamera-Modell und weitere EXIF-Felder liefert die API nicht; die Details zeigen, was das Media-Objekt enthält.
- Vorschauen haben 320 px; in den großen Zoomstufen (4–5 Spalten) und auf HiDPI-Bildschirmen wirken sie weich, bis die Einzelansicht das Original lädt.
- Videos spielt der Browser nur in Formaten ab, die er kennt (H.264/VP9/AV1; HEVC je nach System). Sonst bleibt „Herunterladen“.
- Mehrere Originale werden einzeln nacheinander heruntergeladen (kein ZIP; der Browser fragt beim ersten Mal, ob die Seite mehrere Dateien laden darf).
- Die erste Synchronisierung einer sehr großen Bibliothek lädt die vollständige Medienliste (je Medium ~1 KB JSON, bei 100.000 Medien also ~100 MB; die API ist absichtlich ohne Kompression); danach nur noch Änderungen.
- Keine Suche, keine eigenen Alben, kein Teilen **bei Fotos und Videos** – wie in der App (Dateien, Freigaben und Backups: 12.4).

### 12.4 Dateien, Freigaben, Geräte & Backups (Web)
Konzept: `docs/KONZEPT-DATEIEN-BACKUP.md`, Abschnitt 8; Vertrag: `docs/API.md`.
- **Routen:** Die neuen Bereiche sind Hash-Routen (`/#/files/<ordnerId>`, `/#/files/papierkorb`, `/#/files/freigaben`, `/#/files/suche?q=…`, `/#/devices`, `/#/devices/<id>`, `/#/devices/<id>/snapshots/<snapId>?path=…`, `/#/devices/pair?code=…`, `/#/einladung/<token>`, `/#/einstellungen/backup-passwort`, `/#/admin/speicher`); die Foto-Bereiche bleiben Pfade (`/alben` …). Einladungs- und Kopplungslinks aus E-Mail, Agent und App funktionieren damit ohne Serverseite (nginx liefert überall `index.html`, ein Fragment erreicht den Server nie – das Einladungs-Token steht nicht in Logs). Wer nicht angemeldet ist, bleibt auf der Adresse und landet nach der Anmeldung auf der ursprünglich aufgerufenen Seite. Reine Routenlogik: `web/js/routes.js` (getestet).
- **Dateien:** Brotkrumen, Liste/Raster (Sortierung nach Name, Änderung, Größe; Ordner immer zuerst), Mehrfachauswahl (Checkbox, Umschalt, Strg, Leertaste), Kontextmenü, Neuer Ordner, Umbenennen, Verschieben (Ordnerauswahl), Papierkorb, Versionen, Suche, „Für mich freigegeben“ mit Einladungen. Hochladen von Dateien und **Ordnern** (Schaltfläche und Drag & Drop über `webkitGetAsEntry`; Ordnerstruktur über `POST /files/folders/ensure`, auch leere Ordner) nutzt dieselbe fortsetzbare Übertragung wie die Fotos (`web/js/uploadcore.js`: SHA-256 im Worker, Stücke per `PATCH /uploads/{id}`, `complete`) mit eigener Warteschlange (Fortschritt, Abbrechen, Wiederholen). Eine neue Fassung einer gleichnamigen Datei wird eine **neue Version** (`onConflict: version`); die Herkunft ist `web`.
- **Downloads** laufen über denselben Service Worker wie die Originale (kein Token in URLs): Datei-Inhalt, Ordner als ZIP, mehrere Knoten als ZIP (`POST /files/zip`, die Marke trägt den Body) und Dateien aus Backup-Snapshots. Der Service Worker erlaubt ausschließlich diese festen API-Pfade. Ohne Service Worker lädt die Seite die Antwort als Blob (Rückfall). Bilder lassen sich im neuen Tab öffnen; eine Vorschau gibt es nicht.
- **Geräte & Backups:** Geräteliste mit Online-Punkt, Status, Fortschritt, letztem Backup und Belegung (Abfrage alle 10 s, nur solange der Tab sichtbar ist); Gerätedetail mit allen Einstellungen aus Konzept 5.3 (Limits in MB/s, intern KB/s), Prüfung im Browser **und** Zuordnung der `422 fields`-Fehler an die Felder, „Jetzt sichern“, Läufe, Snapshots, Umbenennen, Entfernen (mit/ohne Backups). Kopplung per Code mit Gerätedaten-Vorschau und „ersetzt Gerät“, Installationsanleitungen (Download-Links in `web/js/config.js`, Linux-Befehl mit Kopierknopf).
- **Backup-Passwort:** festlegen (zweimal, Stärke-Hinweis, Vorschlag, deutliche Warnung) und ändern. Das Passwort wird **nicht** angezeigt. Backups durchsuchen geht erst nach `POST /backup/unlock`; das Entsperr-Token (15 min) liegt nur im Arbeitsspeicher, geht als Header `X-Backup-Unlock` mit (auch über den Service Worker) und wird beim Abmelden verworfen.

---

## 13. Umsetzungsphasen

| Phase | Inhalt |
|---|---|
| 0 | Einrichtungsskripte und -anleitung: Server + Storage Box, Mount + Watchdog, Postgres, nginx/TLS, Backups, Benachrichtigungen |
| 1 | Server-Kern: Auth, wartende Konten, fortsetzbarer Upload, Verschlüsselung, Storage-Worker, Download/Range, Änderungs-Feed, Vorschau-Pakete |
| 2 | App-Basis: Login, Sicherung, Vorschauen, Zeitleiste, Einzelansicht, Videoplayer |
| 3 | Alben/Herkunft, Papierkorb, Favoriten/Archiv, Zurückspielen, neues Handy, Push |
| 4 | Teilen: FileProvider, DocumentsProvider |
| 5 | Takeout-Import |
| 6 | Feinschliff, Scrubbing, Wiederherstellungstest; CloudMediaProvider (Debug) |
| 7 | Web-Oberfläche (Desktop-Browser, Abschnitt 12) |
| später | eigene Alben, evtl. zweites Backup |

Am Ende jeder Server-Phase steht ein Wiederherstellungstest: DB aus dem Backup zurückholen und eine Datei allein mit dem Hauptschlüssel entschlüsseln.

---

## 15. Sehr große Dateien: Direktmodus ohne Spool-Kopie

Vorgabe: Es müssen auch Dateien hochgeladen werden können, die viel größer sind als die Platte des Servers (z. B. 200 GB bei ~20 GB freiem Platz auf einer kleinen SSD, die sich der Spool mit PostgreSQL und dem System teilt). Grenze ist nur der Platz im Daten-Speicher. Bisher musste jede Datei vollständig in den Spool (507 „passt nicht in den Spool“).

### 15.1 Wann
- Ab `SPOOL_DIRECT_THRESHOLD_GB` (Standard **4 GB**) und außerdem jede Datei ab einer Segmentgröße, die gerade nicht in den Spool passt (größer als der Platz über `SPOOL_MIN_FREE_PERCENT`). Kleinere Dateien laufen unverändert über den Spool.
- Gilt für alle Wege: `POST /uploads` (App, Web, Desktop), `POST /files/uploads` (Dateien, polder-agent), Workspace-Links, Takeout-Fotos und Drive-Dateien beim Import (dort wird direkt aus dem ZIP gestreamt). Die Entscheidung fällt beim Anlegen und gilt für den ganzen Upload.

### 15.2 Ablauf
1. **Anlegen:** Box wählen wie bisher (meister freier Platz), abzüglich der noch ausstehenden Bytes laufender Direkt-Uploads auf derselben Box (Reservierung; seit einem Tag ruhende zählen nicht). Box nicht erreichbar → `503 storage_unavailable` + `Retry-After`. Ein neuer Datenschlüssel (DEK) wird erzeugt; der Dateikopf ohne Metadaten (124 Byte, DEK mit dem Hauptschlüssel verschlüsselt) steht bis zum Abschluss in `direct_uploads`.
2. **PATCH:** Die Bytes kommen in einen Rest-Puffer im Spool (`uploads/<id>.part`, höchstens ein Segment = `SPOOL_DIRECT_SEGMENT_MB`, Standard 64 MiB). Ist ein Segment voll (bzw. das letzte Byte da), wird es chunkweise verschlüsselt, als `<id>.s<k>` atomar auf die Box geschrieben (`.part` → fsync → close → umbenennen, Länge geprüft) und **erst danach** zusammen mit dem SHA-256-Zwischenstand in der DB bestätigt; der Puffer wird geleert. Box weg → `503` mit dem bestätigten `offset`, der Puffer wird auf den bestätigten Stand zurückgesetzt, der Client setzt fort.
3. **Fortsetzen:** Puffer länger als bestätigt (Abbruch vor dem DB-Vermerk) → gekürzt; Puffer verloren → zurück auf das Ende des letzten Segments (mit dessen Hash-Zwischenstand); ein nicht bestätigtes Segment wird beim nächsten Mal ersetzt. Der Client erfährt den Stand wie bisher über `409 offset_mismatch`/`HEAD`.
4. **complete:** alle Bytes da, alle Segmente bestätigt, SHA-256 aus dem Zwischenstand = angekündigter Hash (sonst `422 hash_mismatch`, Segmente werden gelöscht). Dann wird der Blob mit der vorab vergebenen ID angelegt (`state = stored`, ohne Spool-Kopie) – in derselben Transaktion wie Medium bzw. Datei. Duplikat (Inhalt schon vorhanden) → die Segmente werden wieder gelöscht.
5. **Storage-Worker (`storage.store`):** schreibt die Kopfdatei mit den endgültigen Metadaten (Wiederherstellung ohne DB wie bisher) und liest dann **alles** über den Prüf-Mount zurück: jeder Chunk wird entschlüsselt (Tag), jede Segmentlänge geprüft, kein Segment zu viel, SHA-256 gegen die DB. Die Prüfung läuft in Durchgängen (`STORAGE_VERIFY_SLICE_SECONDS`, gedrosselt auf `STORAGE_VERIFY_MBPS`) mit gespeichertem Zwischenstand – andere Speicher-Jobs kommen dazwischen dran, ein Neustart verliert nichts. **Erst danach `verified`.** Fehlschlag → `failed` + kritischer Alarm, Box-Dateien bleiben liegen; die Geräte laden die Datei erneut hoch (`/media/check` meldet sie nicht als vorhanden), gleicher Inhalt ersetzt den Blob.

Abbruch (`DELETE /uploads/{id}`), Ablauf, Widerruf eines Workspace-Links und hängengebliebene Importe räumen ihre Segmente über `storage.direct_discard` von der Box.

### 15.3 Format (LMC1 Version 2, „geteilte Ablage“)
Kopf wie Version 1, Byte 4 = 2, Byte 5 = Segment-Exponent *e* (Chunks je Segment = 2^e; Flags waren immer 0). Die Kopfdatei `data/xx/<id>` enthält nur Kopf + Metadaten; die Chunks liegen in `data/xx/<id>.s<k>` (Segment *k* = Chunks *k*·2^e … (*k*+1)·2^e − 1). Chunk-Verschlüsselung, Nonce, AD (Datei-ID, Index, Letzter-Flag) sind unverändert – Vertauschen, Abschneiden, Anhängen und Austausch zwischen Dateien fallen weiter auf. Version-1-Dateien bleiben byte-gleich und lesbar; kleine Dateien werden weiter als Version 1 geschrieben. Warum Segmente statt einer Datei: über SFTP/rclone (`vfs-cache-mode minimal`) lässt sich eine vorhandene Datei nicht anhängen, ohne sie vollständig in den lokalen Cache zu laden – jede Datei wird in einem Zug geschrieben. Details: `FORMATE.md`.

### 15.4 Lesen, Medien, Löschen
- **Original/Inhalt/Range/ZIP/Workspace-Download:** `LmcReader` entschlüsselt je Chunk aus dem passenden Segment, streamend, auch über Segmentgrenzen; nichts landet auf der SSD. Solange die Kopfdatei noch fehlt (Sekunden nach `complete`): `503 storage_unavailable`.
- **Metadaten und Vorschauen:** Dateien über `MEDIA_FULL_DECRYPT_MAX_GB` (Standard 2 GB) werden für exiftool/ffprobe/ffmpeg nie vollständig entschlüsselt: Die Arbeitsdatei hat die volle Größe, enthält aber nur Anfang (`MEDIA_PARTIAL_HEAD_MB`, 256) und Ende (`MEDIA_PARTIAL_TAIL_MB`, 64) als Klartext, dazwischen eine Lücke (sparse, belegt keinen Platz). Bei MP4/MOV (auch `.insv`) zusätzlich gezielt Boxköpfe, das ganze `moov`, die Metadaten des Insta360-Anhangs und die Bilder der ersten Sekunden jeder Spur – zusammen höchstens `MEDIA_PARTIAL_MAX_MB` (512). Reicht das nicht (z. B. MP4-Index mitten in der Datei), bleibt das Medium ohne Vorschau bzw. ohne diese Angaben – [V] bewusste Begrenzung statt Risiko für die SSD. Das Handy liefert seine Vorschau ohnehin selbst.
- **Löschen, Scrubbing, Schlüsselrotation, `recover:scan`:** kennen die Segmente (Rotation tauscht nur die kleine Kopfdatei bzw. den Kopf in der DB; Scrubbing hält seinen Job bei sehr großen Dateien am Leben; `recover:scan` übernimmt nur vollständige Dateien).

### 15.5 Grenzen und Restrisiken
- Direkt-Uploads brauchen die Box **während** der Übertragung (nicht nur danach) – ohne Box `503`, der Client wartet (bisher lief der Upload in den Spool).
- PHP-FPM schreibt dafür selbst auf den Box-Mount. Damit ein hängender Mount nicht alle FPM-Prozesse bindet (und mit ihnen Fotos und Login): geschrieben wird nur auf eine Box, die der Watchdog gerade als gesund meldet (nur die lokale Zustandsdatei wird gelesen), und höchstens `SPOOL_DIRECT_MAX_WRITERS` (2) Prozesse gleichzeitig; sonst sofort `503`. Ein Zeitlimit für das Schreiben selbst gibt es nicht (ein Prozess im Zustand D lässt sich nicht abbrechen) – die Zahl der Schreib-Plätze ist die Grenze des Schadens.
- Zwischen `complete` und `verified` gibt es keine zweite Kopie auf dem Server – wie bisher bleibt das Original auf dem Gerät, bis es `verified` ist (die App löscht nie selbst).
- Wird ein unbestätigtes Segment erneut geschrieben, nutzt es dieselbe Nonce. Gleiche Bytes ergeben dasselbe Chiffrat (unbedenklich); schickt ein Client an derselben Stelle *andere* Bytes (Datei während des Uploads verändert), scheitert der Upload am SHA-256 – nur ein Snapshot der Box genau im Moment eines abgebrochenen Schreibens könnte dann beide Chiffrate enthalten.
- Takeout-Import: Ein großer Eintrag, dessen Übertragung abbricht, beginnt beim nächsten Versuch von vorn (ZIP-Ströme lassen sich nicht fortsetzen).
