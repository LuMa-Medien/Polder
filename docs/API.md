# Polder – API v1

Verbindlicher Vertrag zwischen Server (`/server`), App (`/android`) und Web-Oberfläche (`/web`).

## Grundlagen

- Basis-URL: `https://polder.example.org/api/v1`
- Authentifizierung: `Authorization: Bearer lmc_…` bei **allen** Endpunkten außer `POST /auth/google` und `GET /health`. Das Token steht **nie** in einer URL.
- JSON in `camelCase`, UTF-8. Zeitpunkte ISO 8601 in UTC mit `Z` (z. B. `2024-05-01T08:00:00Z`). IDs sind UUIDs, Hashes SHA-256 in Kleinbuchstaben-Hex.
- Fehler: HTTP-Status + Body

  ```json
  { "error": { "code": "account_pending", "message": "Konto wartet auf Freischaltung" } }
  ```

| Status | `code` | Bedeutung / Reaktion der App |
|---|---|---|
| 400 | `bad_request` | Anfrage fehlerhaft |
| 401 | `unauthorized` | Token fehlt/ungültig/abgelaufen/widerrufen → zurück zum Login |
| 401 | `invalid_google_token` | Google-ID-Token ungültig |
| 403 | `account_pending` | Konto wartet auf Freischaltung → Warte-Bildschirm |
| 403 | `account_blocked` | Konto gesperrt → Hinweis, Abmelden |
| 403 | `forbidden` | Dateien: Knoten ist sichtbar, aber die Rolle reicht nicht (Viewer will schreiben, Mitglied will die Freigabe verwalten bzw. den freigegebenen Ordner selbst ändern) → Aktion ausblenden, nicht wiederholen |
| 404 | `not_found` | gibt es nicht **oder gehört einem anderen Nutzer** (kein Unterschied sichtbar) |
| 405 | `method_not_allowed` | HTTP-Methode für diesen Pfad nicht erlaubt; Header `Allow` nennt die erlaubten |
| 409 | `offset_mismatch` | Upload-Offset passt nicht; Body enthält `"offset"` (Server-Stand) |
| 409 | `upload_incomplete` | `complete` vor vollständigem Upload |
| 409 | `cursor_invalid` | Sync-Cursor passt nicht (mehr) zum Änderungsprotokoll (aus der Zukunft, z. B. nach einer Wiederherstellung der Datenbank, oder älter als das aufbewahrte Protokoll) → Cursor verwerfen, Erstsynchronisierung |
| 409 | `name_exists` | Dateien: Name im Ordner schon vergeben; Body enthält `"existingId"` |
| 409 | `version_conflict` | Dateien: aktuelle Version ≠ `baseVersionId`; Body enthält `"currentVersionId"` → Konfliktkopie anlegen |
| 403 | `backup_locked` | Backups durchsuchen, Aufbewahrung verkürzen, Backups löschen: zuerst `POST /backup/unlock` mit dem Backup-Passwort, dann Header `X-Backup-Unlock` |
| 403 | `backup_password_wrong` | Backup-Passwort falsch |
| 409 | `device_offline` | Ordnerauswahl: Gerät nicht online |
| 409 | `conflict` | sonstiger Konflikt |
| 413 | `payload_too_large` | Body zu groß |
| 422 | `validation_failed` | Felder ungültig; zusätzlich `"fields": {"feld": "Meldung"}` |
| 422 | `hash_mismatch` | Hochgeladene Daten passen nicht zum angekündigten SHA-256; Upload verworfen → neu beginnen |
| 429 | `rate_limited` | zu viele Anfragen; `Retry-After` beachten |
| 503 | `storage_unavailable` | Storage Box gerade nicht erreichbar; `Retry-After` (Sekunden) → später erneut (Upload sehr großer Dateien: Body enthält `"offset"`, ab dort fortsetzen) |
| 507 | `insufficient_storage` | Server-Spool fast voll oder Speicher voll (keine Storage Box hat mehr Platz) → Upload später erneut |
| 500 | `internal` | Serverfehler |

## Objekte

### User
```json
{ "id": 1, "email": "a@b.de", "displayName": "Max", "avatarUrl": null, "isAdmin": false, "status": "active" }
```

### Media
```json
{
  "id": "uuid",
  "sha256": "hex",
  "mediaType": "image",               // image | video
  "mimeType": "image/jpeg",
  "isRaw": false,
  "fileExt": "jpg",
  "size": 3456789,
  "width": 4000, "height": 3000,      // bereits um die EXIF-Orientierung gedreht
  "durationMs": null,
  "takenAt": "2024-05-01T08:00:00Z",
  "takenAtOffsetMin": 120,            // Ortszeit = takenAt + Offset; null = unbekannt (Gerätezeitzone verwenden)
  "takenAtSource": "exif",            // exif | json | mediastore | file | upload
  "latitude": 48.1, "longitude": 11.5, "altitude": 520.0,
  "description": null,
  "isFavorite": false,
  "archivedAt": null,
  "trashedAt": null,                  // gesetzt = im Papierkorb
  "purgeAt": null,                    // endgültige Löschung (trashedAt + 30 Tage)
  "backupState": "verified",          // pending (nur Server-SSD) | stored | verified (auf der Box geprüft = „gesichert“)
                                      // | failed (gesicherte Kopie defekt, keine Server-Kopie mehr → hat das Handy die
                                      //   Datei noch, erneut hochladen: POST /uploads nimmt sie dann wieder an)
  "previews": { "thumb": true, "large": false },
  "sources": [
    {
      "id": "uuid",
      "origin": "device",             // device | google_takeout
      "deviceName": "Galaxy S24",
      "relativePath": "DCIM/Camera/",
      "bucketDisplayName": "Camera",
      "ownerPackageName": "com.sec.android.app.camera",
      "originalFilename": "20240501_100000.jpg",
      "takeoutPath": null, "takeoutAlbum": null, "takeoutDeviceFolder": null,
      "isPrimary": true,
      "createdAt": "…"
    }
  ],
  "albumIds": ["uuid"],
  "personIds": ["uuid"],
  "links": [ { "kind": "edited_from", "mediaId": "uuid", "direction": "out" } ],
  "projection": null,                 // 360°: equirectangular | dual_fisheye | null (siehe „360°-Aufnahmen“)
  "projectionSource": null,           // metadata | camera | manual | null
  "projectionParams": null,           // Objekt, nur bei projection ≠ null
  "videoCodec": "h264",               // Codec der ersten Videospur laut ffprobe (h264, hevc, av1, …), sonst null
  "playback": [],                     // leichtere Streaming-Quellen eines Videos (Proxy-Video der Kamera)
  "createdAt": "…", "updatedAt": "…"
}
```

`links`: Datenbankzeile (A → B, kind) erscheint bei A mit `direction: "out"` und bei B mit `"in"`.
- `edited_from`: A ist die bearbeitete Version von B. Die App zeigt A in der Zeitleiste; B (hat ein eingehendes `edited_from`) wird ausgeblendet und ist über „Original anzeigen“ erreichbar. Liegt A im Papierkorb, fehlt das eingehende `edited_from` bei B (B ist dann wieder sichtbar; A behält sein ausgehendes); wechselt A in den/aus dem Papierkorb, erscheint auch B im Sync-Feed.
- `raw_pair`: A = RAW, B = JPEG derselben Aufnahme. Die App zeigt **eine** Kachel (das JPEG, mit RAW-Kennzeichen); B ausgeblendet ist nicht nötig – gruppiert wird über das Paar.
- `motion_part`: A = Video-Teil eines Bewegungs-/Live-Fotos B. A wird nicht separat in der Zeitleiste gezeigt.
- `proxy_of`: A = Proxy-Video der 360°-Kamera (Insta360 `.lrv`), B = Original (`.insv`). A wird weder in der Zeitleiste noch als eigene Kachel im Papierkorb gezeigt; es steht in `playback` von B und folgt B in Papierkorb, Archiv und endgültiges Löschen (wird mit B gelöscht, auch wenn es selbst nicht im Papierkorb liegt; übernimmt beim Verknüpfen den Zustand von B). Wiederherstellen von A (`POST /media/{A}/restore`, Batch `restore`) stellt B mit wieder her. Ändert sich A (Papierkorb, Größe, Codec, Projektion, Löschen), erscheint auch B im Sync-Feed. (Ein Export aus Insta360 Studio/App wird als `edited_from` → Original verknüpft.)

#### 360°-Aufnahmen (`projection`, `projectionParams`, `playback`)
Konzept: `docs/KONZEPT-360.md`. Der Server wandelt 360°-Videos **nicht** um: Clients streamen das Original (`GET /media/{id}/original`, Range) bzw. das Proxy-Video und rendern selbst.
```json
"projection": "dual_fisheye",
"projectionSource": "camera",
"projectionParams": {
  "layout": "two_tracks",           // nur dual_fisheye: side_by_side (beide Kreise in einem Bild) | two_tracks (je Linse eine Videospur)
  "fovDeg": 190.0,                  // nur dual_fisheye: Sichtfeld je Fisheye-Kreis
  "yawDeg": 0.0, "pitchDeg": 0.0, "rollDeg": 0.0,   // Drehung wie ffmpeg v360 yaw/pitch/roll (Reihenfolge ypr)
  "stereo": "top_bottom",           // optional, nur equirectangular: top_bottom | left_right (angezeigt wird oben/links)
  "crop": { "fullWidth": 8000, "fullHeight": 4000, "left": 0, "top": 1000, "width": 8000, "height": 2000 }, // optional (GPano-Teilpanorama)
  "camera": "Insta360 X5"           // optional
},
"videoCodec": "hevc",
"playback": [ { "source": "proxy", "mediaId": "uuid", "mimeType": "video/mp4", "size": 52428800, "width": 1920, "height": 960,
                "videoCodec": "h264", "projection": "dual_fisheye", "projectionParams": { "layout": "side_by_side", "fovDeg": 190.0, … } } ]
```
- Koordinaten und Abbildung: wie ffmpeg `v360` (x rechts, y unten, z vorn; Dual-Fisheye: rechte Bildhälfte = vordere Linse, linke = hintere, äquidistant). Unbekannte Werte von `projection`/`layout` (spätere Erweiterungen) → normale Darstellung.
- `equirectangular` nur bei ausdrücklichen Metadaten (GPano, Spherical Video V1/V2) und passendem Seitenverhältnis; `dual_fisheye` bei Insta360-Originalen (`.insv`, `.insp`, `.lrv`). Ein 2:1-Panorama ohne Metadaten bleibt normal (umschaltbar per PATCH).
- `layout: two_tracks` kann ein Player nicht gemeinsam abspielen → Clients nehmen dann eine `playback`-Quelle; gibt es keine, zeigen sie eine Meldung und bieten das Original zum Herunterladen an.
- `playback` ist bei allen anderen Medien `[]`; nur Proxys, die nicht im Papierkorb liegen.
- Vorschauen (`thumb`/`large`) von Dual-Fisheye-Medien sind equirektangular umgerechnet (2:1). Nach einer Änderung von `projection`/`projectionParams` erzeugt der Server sie neu (`previews` zeigt bis dahin `false`).
- Hochladen: `.insv`/`.lrv` (`video/mp4`) und `.insp` (`image/jpeg`) werden angenommen; Art und MIME bestimmt der Server aus der Endung (`meta.mediaType`/`mimeType` werden dafür ignoriert).

### Album
```json
{ "id": "uuid", "origin": "google_takeout", "title": "Urlaub 2019", "description": null,
  "mediaCount": 120, "coverMediaId": "uuid", "createdAt": "…", "updatedAt": "…" }
```

### Person
```json
{ "id": "uuid", "name": "Lisa", "mediaCount": 40, "coverMediaId": "uuid" }
```

## Anmeldung

### `POST /auth/google`
```json
{ "idToken": "eyJ…", "deviceName": "Galaxy S24", "deviceModel": "SM-S921B", "appVersion": "1.0.0", "installationId": "uuid" }
```
Der Server prüft das Google-ID-Token (Signatur über Google-JWKS, `iss` ∈ {`accounts.google.com`, `https://accounts.google.com`}, `aud` = `GOOGLE_WEB_CLIENT_ID`, `azp` ∈ `GOOGLE_ANDROID_CLIENT_IDS` bzw. Web-Client, `exp`, `email_verified`). Konto über `sub`.
- `200` `{ "token": "lmc_…", "expiresAt": "…", "user": User }`
- `403 account_pending` – unbekanntes Konto wurde als `pending` angelegt bzw. ist noch nicht freigeschaltet
- `403 account_blocked`
- `401 invalid_google_token`

`installationId` (optional, UUID): zufällig je App-Installation, bleibt beim Abmelden erhalten. Ein Login widerruft ältere aktive Sitzungen derselben Installation (und ältere Sitzungen ohne Installations-ID mit gleichem `deviceName`/`deviceModel`), damit ein Gerät nur einmal unter `/sessions` erscheint.

Laufzeit 180 Tage, verlängert sich bei Nutzung (höchstens einmal pro Stunde in der DB aktualisiert).

### `GET /me` → `User` + Module und Startseite

`User` plus `"modules": ["backup","dashboard","photos","drive"]` (aktive Module), `"areas": ["devices","backups","dashboard","photos","drive"]`
(aktive Bereiche der Oberfläche), `"startPage"` (wirksame Startseite), `"ownStartPage"` (eigene Wahl oder `null`, auch wenn
sie gerade nicht gilt), `"defaultStartPage"` (Standard der Instanz) und `"userMayChooseStartPage"` (= Recht `startpage.choose`).
Dazu die Rechte (siehe [Rechte, Rollen und Limits](#rechte-rollen-und-limits)): `"role": { "id", "key" }`, `"permissions": ["devices.view", …]`
(wirksame Rechte: Rolle + Überschreibungen, Hierarchie, aktive Module), `"limits": { "backupServers": { "limit": 3 | null, "used": 1 }, … }`
(`null` = unbegrenzt; `used` fehlt/`null` bei Einstellungen wie `retentionDays`, `uploadKbps`) und `"orgs": [ { "orgId", "name", "role" } ]`.
Clients blenden danach aus, was dem Konto nicht erlaubt ist; durchgesetzt wird immer auf dem Server.

### Sprache (`locale`)

Sprachen: `en` (Standard und Rückfall) und `de`. `GET /me` und die Antworten von `PATCH /me` enthalten `"locale"` (eigene
Wahl `"en"|"de"` oder `null` = Standard der Instanz), `"effectiveLocale"` (wirksam) und `"defaultLocale"` (Standard der
Instanz, Einstellung `DEFAULT_LOCALE`). `GET /auth/config` nennt den Standard als `"locale"`; Clients nehmen vor der
Anmeldung die System-/Browsersprache und fallen darauf zurück. `PATCH /me` `{ "locale": "en"|"de"|null }` setzt die
Sprache (422 bei anderen Werten). Menschenlesbare Texte (`error.message`, `error.fields`, Rechte- und Limit-Kataloge,
Einstellungs-Beschriftungen) erscheinen in der Sprache des Kontos, sonst nach `Accept-Language`, sonst im Standard der
Instanz; die Fehler-`code`s ändern sich nie. Mails und Push-Nachrichten gehen in der Sprache des Empfängers
(Konto bzw. Standard der Instanz). Einladungslinks: `https://…/#/invitation/<token>`. Alle Web-Adressen sind englisch (`#/files`, `#/devices`, `#/devices/pair`, `#/settings/…`, `#/admin/users` …); die älteren deutschen (`#/dateien`, `#/geraete`, `#/geraet-koppeln`, `#/einladung/…`, `#/einstellungen/…`, `#/admin/konten` …) gelten als Aliase.

### `PATCH /me` `{ "startPage": "devices|backups|dashboard|photos|drive" | null, "locale": "en|de" | null }` → wie `GET /me`

Eigene Startseite speichern (serverseitig, gilt für Web und weitere Clients); `null` = Standard der Instanz.
`422 validation_failed` (unbekannter oder nicht aktivierter Bereich), `403 start_page_locked` (dem Konto fehlt das Recht
`startpage.choose`; `null` bleibt erlaubt). Gilt die Wahl nicht mehr (Modul aus, Wahl gesperrt), bleibt sie gespeichert und
`startPage` liefert den Standard der Instanz bzw. den ersten aktiven Bereich.

### `POST /auth/logout` → `204` (aktuelle Sitzung widerrufen)
### `GET /sessions` → `{ "sessions": [ { "id", "deviceName", "deviceModel", "appVersion", "createdAt", "lastUsedAt", "expiresAt", "current": true } ] }`
### `DELETE /sessions/{id}` → `204` (nur eigene)
### `PUT /sessions/current/fcm-token` `{ "token": "…" }` → `204`

## Einrichtung und Anmeldewege

Ohne Anmeldung erreichbar. Fehlerformat wie überall (`{"error": {"code", "message", "fields"?}}`).

### `GET /auth/config`

Was Web, App und Desktop nach Eingabe der Server-Adresse wissen müssen – nur öffentliche Werte:

```json
{
  "instanceName": "Polder",
  "setupRequired": false,
  "login": { "password": true, "ldap": false, "google": { "webClientId": "…apps.googleusercontent.com" } | null, "registration": "approval|open|closed" },
  "push": { "fcm": { "projectId": "…", "applicationId": "1:…:android:…", "apiKey": "…", "senderId": "…" } | null },
  "modules": ["backup", "dashboard", "photos", "drive"]
}
```

`modules`: aktive Module der Instanz (siehe „Module“). Apps blenden nicht aktivierte Bereiche aus; fehlt das Feld
(älterer Server), gelten alle Module als aktiv.

`google` nur mit `GOOGLE_WEB_CLIENT_ID`, `fcm` nur, wenn alle vier Firebase-Werte gesetzt sind (Verwaltung bzw.
`polder.env`). Die Android-App initialisiert Firebase und die Google-Anmeldung damit zur Laufzeit; ohne Werte bleiben
Push und Google-Anmeldung aus.

### `POST /auth/password`

`{ "email": "…", "password": "…", "deviceName"?, "deviceModel"?, "appVersion"?, "installationId"? }` → `200` wie
`POST /auth/google` (`token`, `expiresAt`, `user`). Fehler: `401 invalid_credentials` (unbekannte Adresse und falsches
Passwort sind nicht unterscheidbar), `403 account_pending|account_blocked`, `429 rate_limited` (ab 10 Fehlversuchen je
Adresse bzw. 30 je IP in 15 Minuten; `Retry-After`). Passwörter: Argon2id, mindestens 10 Zeichen.

`login.ldap` in `GET /auth/config`: `true`, wenn die LDAP-Anmeldung eingeschaltet ist; die Anmeldeseite fragt dann nach
„E-Mail-Adresse oder Benutzername“ (das Feld `email` nimmt beides).

**LDAP:** Ist sie an und passt das Passwort zu keinem lokalen Konto, wird `email` als Benutzername gegen das Verzeichnis
geprüft: Das Dienstkonto sucht den Nutzer mit dem Nutzerfilter (Eingabe nach RFC 4515 maskiert, genau ein Treffer), dann
Bind mit dessen DN. Konten werden über die stabile Kennung (`entryUUID`, `objectGUID`, `ipaUniqueID`, `nsUniqueId` oder
`LDAP_ATTR_ID`) gefunden, sonst über den vom Administrator vorbereiteten Anmeldenamen; mit `LDAP_AUTO_CREATE` legt die
erste Anmeldung das Konto an (nie ein bestehendes Konto über dessen Adresse übernehmen: `409 email_taken`). Weitere
Fehler: `403 ldap_no_account`, `403 ldap_no_email`, `503 ldap_unavailable` (`Retry-After: 30`, kein Fehlversuch).
`user.authSource` ist `local` oder `ldap`. Gesperrte Konten bleiben gesperrt. Mit `LDAP_BLOCK_LOCAL` gilt ein in Polder
gesetztes Passwort für LDAP-Konten nicht. Bei jeder Anmeldung werden E-Mail und Name angeglichen und – mit
Gruppen-Zuordnung (`LDAP_GROUP_MAP`: Gruppe → Rolle, `instanceAdmin`, Organisation + Rolle) – Rolle, Administrator-Recht
(nur über `instanceAdmin`, nie das letzte aktive) und Organisationen (nur von LDAP angelegte Mitgliedschaften werden
entfernt); Änderungen stehen im Protokoll (`ldap_sync`).

### `POST /auth/register`

`{ "email", "password", "displayName"?, "deviceName"?, … }`. Je nach `REGISTRATION_MODE`: `approval` (Standard) →
`403 account_pending` (Konto angelegt, Administratoren werden benachrichtigt), `open` → `201` mit Sitzung,
`closed` → `403 registration_closed`. Vorhandenes Passwort-Konto mit der Adresse → `409 email_taken`.
Für neue Google-Konten gilt dieselbe Einstellung (`closed`: `403 registration_closed`, `open`: sofort aktiv).

### `GET /setup`

Solange die Einrichtung offen ist: `200 { "required": true, "keyConfigured": bool, "passwordMinLength": 10 }`,
danach `404`. Offen ist sie, solange sie nicht abgeschlossen wurde und es entweder kein Administrator-Konto gibt oder
auf dem Server ein Einrichtungs-Key erzeugt wurde (`polder setup:key`; Übernahme einer bestehenden Installation).

### `POST /setup/verify` `{ "setupKey": "XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" }`

Prüft den Key (zählt als Versuch) und liefert den nächsten Schritt:
`{ "mode": "new|adopt", "admins": [ { "id", "email", "displayName", "status", "hasPassword", "hasGoogle" } ],
"settings": { "instanceName", "publicUrl", "registrationMode" },
"modules": { "catalog": [ { "id", "label", "description", "enabled", "hasData" } ], "suggested": ["…"] }, "passwordMinLength": 10 }`
(`admins` nur bei `adopt`; `suggested`: bisher gewählte Module, sonst die mit Daten, sonst alle).
Fehler: `403 setup_key_invalid|setup_key_missing`, `429 rate_limited` (10 Fehlversuche je IP bzw. 100 insgesamt in
15 Minuten), `409 setup_completed`.

### `POST /setup`

- Neue Instanz: `{ "setupKey", "name", "email", "password", "instanceName"?, "publicUrl"?, "registrationMode"?, "modules"?: ["photos","drive"], "deviceName"?, "installationId"? }`
  → legt das erste Konto an (aktiv, Administrator, Passwort).
- Übernahme (`mode: adopt`): `{ "setupKey", "adminId", "password", … }` → das Passwort muss zu diesem Administrator
  passen (`401 invalid_credentials`); hat er noch keins (z. B. nur Google), wird es gesetzt.

`201` mit Sitzung (wie `/auth/password`). Danach ist der Key gelöscht, `GET /setup` liefert `404`, ein weiteres
`POST /setup` `409 setup_completed`. Der Key wird nur als SHA-256 gespeichert, nie per URL übergeben
(Groß-/Kleinschreibung, Leerzeichen und Bindestriche egal; `O`/`I`/`L` werden als `0`/`1` gelesen).

## Verwaltung (je Bereich ein Recht `admin.*`, sonst `404`)

LDAP (Recht `admin.settings`): `GET /admin/ldap` → `{ extension, enabled, problems[], usesPlainText, bindPasswordSet, roles[], orgs[],
orgRoles[], groupMap[] }`; `POST /admin/ldap/test` `{ "username", "password"? }` → `{ ok, steps[{step, ok, message}], user, mapping }`
(Schritte connect, bind, search, attributes, groups, user_bind; legt kein Konto an, das Passwort wird weder gespeichert
noch protokolliert). Die Einstellungen `LDAP_*` laufen über `PATCH /admin/settings` (Bind-Passwort verschlüsselt, nie in
Antworten). `POST /admin/users` mit `"source": "ldap"` bereitet ein Konto vor: `{ email, ldapLogin, displayName?, status? }`.

Instanz-Administratoren (`isAdmin`) haben alle Rechte. Andere Konten brauchen das Recht des Bereichs (siehe [Rechte, Rollen und Limits](#rechte-rollen-und-limits)):
`admin.settings` (Einstellungen), `admin.modules` (Module), `admin.users` (Konten), `admin.orgs` (Organisationen, Rollen), `admin.storage`
(Speicher), `admin.clients` (Client-Builds), `admin.audit` (Protokoll). Ohne das Recht sind die Endpunkte nicht vorhanden (`404`).

### `GET /admin/settings`

`{ "settings": [ { "key", "group", "groupLabel", "type", "label", "help", "options", "min", "max", "default", "secret",
"value", "isSet", "source": "admin|env|default", "updatedAt" } ], "storage": { "dataDir", "verifyDir", "resticDir",
"spoolDir", "commands": { … } } }`. Geheime Werte (`secret: true`, z. B. `SMTP_DSN`, `FCM_SERVICE_ACCOUNT_JSON`) kommen
nie zurück (`value: null`, nur `isSet`). Speicherorte sind nur zur Ansicht: Mounts und Verzeichnisse ändert root auf
dem Server (die API läuft bewusst ohne diese Rechte; angezeigt werden die Befehle).

### `PATCH /admin/settings` `{ "settings": { "SCHLÜSSEL": Wert | null } }`

Wert setzt (Vorrang vor `polder.env`), `null` entfernt den Wert der Verwaltung (dann gilt `polder.env` bzw. der
Standard). Typen: `text`, `url` (nur https), `email`, `emails`, `list`, `int` (mit Grenzen), `bool`, `enum`, `secret`,
`json-secret`. Unbekannte Schlüssel oder ungültige Werte → `422` mit `fields`. Geheimnisse werden mit einem zufälligen
Datenschlüssel verschlüsselt, der mit dem Hauptschlüssel verpackt ist (wie die Datenbank-Zugangsdaten der Geräte;
`key:rotate` verschlüsselt sie mit um). Jede Änderung steht im `audit_log` (`settings_changed`, wer, welcher Schlüssel,
bei nicht geheimen Werten alt/neu). Antwort `{ "changed": [Schlüssel], "settings": [ … ] }`. Worker übernehmen
Änderungen innerhalb einer Minute (sie starten neu).

### Module (`GET /admin/modules`, Einstellungen `MODULES`, `START_PAGE`)

Eine Instanz bietet nur die gewählten Module an: `backup` (Geräte- und Server-Backups per Agent), `dashboard` (Auslastung,
Betriebsdetails, Display-Links), `photos` (Foto-Backup, Galerie) und `drive` (Dateien, Sync, Freigaben, Workspaces).
„Geräte“ (Kopplung, Geräteliste) ist die Basis und aktiv, sobald `backup` oder `dashboard` aktiv ist. Ohne Einstellung sind
alle aktiv; mindestens eines muss aktiv bleiben.

`GET /admin/modules` → `{ "modules": [ { "id", "label", "description", "enabled", "hasData" } ], "enabled": ["…"],
"areas": ["…"], "startPage": "…" }` (`hasData`: Es gibt Daten dieses Moduls). Geändert wird über
`PATCH /admin/settings`: `MODULES` (Liste oder kommagetrennter Text, `422` bei unbekanntem Namen oder leerer Auswahl),
`START_PAGE` (Standard-Startseite: `devices|backups|dashboard|photos|drive`, `null` = erster aktiver Bereich). Die frühere Einstellung
`START_PAGE_USER_CHOICE` gibt es nicht mehr: ob ein Konto seine Startseite per `PATCH /me` wählen darf, bestimmt das Recht `startpage.choose`
(die Migration übernimmt einen bisher abgeschalteten Wert in die Standardrolle).

**Abschalten** blendet aus und sperrt die API des Moduls, Daten bleiben erhalten:

| Modul | gesperrte Routen (`404 module_disabled`, Feld `error.module`) | pausierte Jobs und Zeitpläne |
|---|---|---|
| `backup` | `/backup/*`, `/devices/{id}/(snapshots, versions, browse, databases, database-dumps, runs, confirm-backup)`, `/agent/(repo, runs, databases)`; restic-Zugriff (`/internal/restic-auth` → `403`) | `backup.*` |
| `dashboard` | `/dashboard/*`, `/display/*`, `/devices/{id}/ops*`; Heartbeats speichern keine Messwerte und Betriebsdaten | `metrics.rollup`, `domains.check` |
| `photos` | `/media*`, `/uploads*`, `/trash*`, `/packs*`, `/albums*`, `/people*`, `/sync/*`, `/source-rules` | `media.extract`, `preview.ensure`, `packs.*`, `previews.cleanup`, `trash.empty`, `trash.purge` |
| `drive` | `/files/*`, `/invitations*`, `/workspaces*`, `/workspace-links/*`, `/public/workspace/*` | `files.*`, `workspace.notify` |
| Basis „Geräte“ (weder `backup` noch `dashboard`) | `/devices*` (Kopplung, Liste, Gerät), `/agent/*` | – |

`/devices/self/proxy-jobs` (360°-Abspielversionen) braucht `photos` oder `drive`, `import.run` ebenfalls. Nie gesperrt:
Anmeldung, `/me`, `/sessions`, `/clients`, `/admin/*`, `/health`. Jobs abgeschalteter Module bleiben unverändert in der
Warteschlange (ohne verbrauchten Versuch) und laufen nach dem Einschalten; Zeitpläne holen Verpasstes nach.

`GET /agent/config` und die Antwort des Heartbeats enthalten `"modules": [...]`: `backup` aus → der Agent plant und startet keine
Sicherungen und meldet keinen Datenbank-Bestand; `dashboard` aus → keine Messwerte und Betriebsdaten; `drive` aus → kein
Datei-Sync und keine neuen Sync-Ordner. Ändert sich die Auswahl, lädt der Agent die Konfiguration neu. Sind weder `backup` noch
`dashboard` aktiv, antworten `/agent/config` und `/agent/heartbeat` mit `404 module_disabled`; der Agent pausiert und meldet sich
weiter, bis wieder eingeschaltet ist. Die Android-App richtet sich nach `modules` in `GET /auth/config` und den Rechten aus `GET /me`.

**Für Agents** ist `modules` zusätzlich nach den Rechten des Kontos gefiltert: `backup` nur mit `backup.view`, `dashboard` mit `dashboard.view`,
`photos` mit `photos.use`, `drive` mit `drive.use`. Ohne Recht verhält sich der Agent, als wäre das Modul aus (und der Server setzt es durch).

## Rechte, Rollen und Limits

Alles wird **auf dem Server** durchgesetzt (eine zentrale Policy, `Polder\Access`); Web, Agent und Apps blenden nur aus. Ein Konto hat eine
**Rolle** (Vorlage mit Rechte-Set und Limits; mitgeliefert `standard`, `betrachter`, `administrator`, dazu eigene). Rechte und Limits lassen
sich je Konto überschreiben (Rechte: erlauben / verbieten / erben; Limits: Zahl / unbegrenzt / erben). Instanz-Administratoren (`isAdmin`) haben
alle Rechte. Ein Konto ohne Rolle gilt als `standard` (genau das, was normale Konten vor der Einführung durften: alles außer `admin.*`).

**Hierarchie:** Ein Recht gilt nur, wenn auch sein Eltern-Recht gilt (`dashboard.ops.processes` setzt `dashboard.ops` und `dashboard.view` voraus). Ein
Kind-Recht ohne Eltern ist wirkungslos; die Web-Oberfläche verhindert es. **Module:** Rechte eines abgeschalteten Moduls sind wirkungslos
(`devices.*` brauchen `backup` oder `dashboard`). Die wirksamen Rechte liefert `GET /me` (`permissions`).

**Fehler:** `403 permission_denied` mit `error.permission` (fehlendes Recht; Verwaltung: `404`, Organisationsrolle: `org.manage`, Vergabe an andere: `instance_admin`),
`409 limit_reached` mit `error.limit` (Name), `error.value` (Limit) und `error.used` (Nutzung bzw. gewünschter Wert). Bestehende Daten über einem
(neuen) Limit bleiben, blockiert wird nur Neues.

### Rechte-Katalog (`GET /admin/access` liefert ihn mit Beschriftungen, Eltern und Tiefe)

| Recht | Bedeutung | Voraussetzung |
|---|---|---|
| `devices.view` | Eigene Geräte sehen – Geräteliste, Gerätedetails und Läufe der eigenen Geräte. | – |
| &nbsp;&nbsp;`devices.pair` | Geräte koppeln – Neue PCs und Server per Code koppeln. | `devices.view` |
| &nbsp;&nbsp;`devices.remove` | Geräte entfernen – Geräte entfernen (Token widerrufen). | `devices.view` |
| &nbsp;&nbsp;`devices.view_org` | Geräte der Organisation sehen – Geräte sehen, die einer Organisation gehören (je nach Rolle in der Organisation). | `devices.view` |
| `backup.view` | Backups sehen – Sicherungen, Läufe und Datenbank-Sicherungen ansehen und durchsuchen. | – |
| &nbsp;&nbsp;`backup.configure` | Backups einrichten – Zeitplan, Auswahl, Ausschlüsse, Aufbewahrung und Datenbanken ändern; Sicherung auslösen. | `backup.view` |
| &nbsp;&nbsp;`backup.restore` | Wiederherstellen – Dateien aus Sicherungen herunterladen und Versionen abrufen. | `backup.view` |
| &nbsp;&nbsp;`backup.delete_snapshots` | Sicherungen löschen – Aufbewahrung verkürzen und Backups eines Geräts löschen. | `backup.view` |
| `dashboard.view` | Server sehen – Dashboard mit Servern und Storage Boxen. | – |
| &nbsp;&nbsp;`dashboard.metrics` | Auslastung und Verlauf – Messwerte, Spitzen und Verlaufsdiagramme. | `dashboard.view` |
| &nbsp;&nbsp;`dashboard.ops` | Betriebsdetails – Betriebsdetails eines Servers (Drill-down). | `dashboard.view` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.services` | Dienste – Fehlgeschlagene Dienste (systemd-Units). | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.updates` | Updates – Ausstehende Updates, Sicherheitsupdates, Neustart nötig. | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.tls` | TLS-Zertifikate – Zertifikate, Ablauf und Domains. | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.software` | Software – Software-Bestand, Versionen und Ende der Unterstützung. | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.system` | System – Hardware, Laufwerke, Netzwerk, Betriebssystem. | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.processes` | Prozesse – Ressourcenhungrige Prozesse. | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.dbload` | Datenbank-Last – Verbindungen und Abfragen der Datenbanken. | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.http` | Web-Statistik – HTTP-Statistik, 5xx-Fehler, Fehlerprotokolle. | `dashboard.ops` |
| &nbsp;&nbsp;&nbsp;&nbsp;`dashboard.ops.availability` | Erreichbarkeit – Online seit, Ausfälle und 24-Stunden-Werte. | `dashboard.ops` |
| &nbsp;&nbsp;`dashboard.arrange` | Server anordnen – Reihenfolge der Server ändern, Storage Boxen umbenennen. | `dashboard.view` |
| &nbsp;&nbsp;`dashboard.displays` | Display-Links – Display-Links für Anzeigen ohne Anmeldung verwalten. | `dashboard.view` |
| `photos.use` | Fotos nutzen – Galerie, Foto-Sicherung, Alben, Videos, Archiv, Papierkorb. | – |
| &nbsp;&nbsp;`photos.share` | Fotos teilen – Noch ohne Funktion: reserviert für das spätere Teilen von Fotos (`reserved: true` im Katalog; die Oberfläche kennzeichnet es). | `photos.use` |
| `drive.use` | Dateien nutzen – Dateien, Ordner, Synchronisierung, Versionen und Papierkorb. | – |
| &nbsp;&nbsp;`drive.share` | Dateien freigeben – Ordner für andere Konten freigeben. | `drive.use` |
| &nbsp;&nbsp;`drive.workspaces` | Workspaces – Workspaces und Upload-Links für Gäste verwalten. | `drive.use` |
| `startpage.choose` | Startseite wählen – Die eigene Startseite wählen. | – |
| `admin.users` | Konten verwalten – Konten anlegen, freischalten, sperren; Rolle, Rechte und Limits je Konto. | – |
| `admin.orgs` | Organisationen und Rollen verwalten – Organisationen, ihre Mitglieder und die Rollen mit Rechten und Limits verwalten. | – |
| `admin.settings` | Einstellungen verwalten – Einstellungen der Instanz ändern. | – |
| `admin.modules` | Module verwalten – Module und Startseite der Instanz ändern. | – |
| `admin.storage` | Speicher verwalten – Storage Boxen und Speicherpool ansehen. | – |
| `admin.clients` | Client-Builds verwalten – Bereitgestellte Programme (Agent, Desktop) ansehen. | – |
| `admin.audit` | Protokoll lesen – Das Verwaltungsprotokoll ansehen. | – |

**Wo welches Recht gilt:** `devices.view` Geräteliste und `GET /devices/{id}` (`devices.view_org`: Geräte der Organisation) · `devices.pair`
`POST /devices/pair/approve` (und `GET /clients`) · `devices.remove` `DELETE /devices/{id}` · `backup.view` Läufe, Snapshots, `…/ls`, Datenbank-Inventar ·
`backup.configure` `PATCH /devices/{id}` (Name, Einstellungen), Befehle, Bestätigung, Ordnerauswahl, Datenbank-Zugangsdaten · `backup.restore` Download,
Versionen, Datenbank-Dumps · `backup.delete_snapshots` Aufbewahrung verkürzen, `deleteBackups=true` · `dashboard.view` `GET /dashboard`, `GET /devices/{id}/ops*` ·
`dashboard.metrics` `current`/`peaks`, `GET /dashboard/series` · `dashboard.ops` und die Bereiche `dashboard.ops.*` Betriebsdetails (nicht erlaubte Teile kommen
leer bzw. `null`, z. B. `ops.updates`, Alarme und `GET /devices/{id}/ops`-Felder) · `dashboard.arrange` Reihenfolge, Box-Namen · `dashboard.displays` Display-Links ·
`photos.use` `/media`, `/uploads`, `/trash`, `/albums`, `/people`, `/sync`, `/packs` · `drive.use` `/files`, `/invitations` · `drive.share` Freigaben ·
`drive.workspaces` `/workspaces`, `/workspace-links` · `startpage.choose` `PATCH /me` · `admin.*` die Verwaltung. `/uploads/{id}` (Fortsetzen) und
`/devices/self/proxy-jobs` brauchen `photos.use` oder `drive.use`; `/backup/*` (Backup-Passwort) `backup.view` oder `devices.pair`.

**Geräte und Organisationen:** Ein Gerät gehört einem Konto und optional einer Organisation (`orgId`, `PATCH /devices/{id} { "orgId": 3 | null }` nur durch den
Eigentümer, der Mitglied sein muss). Mit `devices.view_org` sehen Organisations-Eigentümer, -Administratoren und -Betrachter die Geräte anderer Mitglieder
(Liste, Gerät, Läufe, Dashboard, Betriebsdetails); *verwalten* (Einstellungen, Befehle, Entfernen) dürfen nur Eigentümer und Administratoren, jeweils zusätzlich
mit dem Recht für die Aktion; Betrachter bekommen `403 permission_denied` (`org.manage`), Mitglieder sehen nur eigene Geräte (`404`). Sicherungen (`snapshots`,
`browse`, Download) bleiben beim Eigentümer – sie sind mit seinem Backup-Passwort verschlüsselt. Das `Device`-Objekt trägt `orgId`, `ownerId`, `orgRole`.

**Display-Links** zeigen zum Abrufzeitpunkt nie mehr, als ihr Ersteller sehen darf (Rechte `dashboard.*`); fehlt ihm `dashboard.view`, antwortet das Display mit `403`.

### Limits (je Rolle, je Konto überschreibbar, `null` = unbegrenzt)

| Limit | Einheit | Wirkung |
|---|---|---|
| `backupServers` | Stück | Höchstzahl gekoppelter Server. |
| `backupDesktops` | Stück | Höchstzahl gekoppelter PCs. |
| `storageBackupBytes` | Bytes | Belegter Platz aller Backup-Repositories; darüber sind neue Sicherungen gesperrt. |
| `storagePhotosBytes` | Bytes | Belegter Platz der Fotos und Videos; darüber sind neue Uploads gesperrt. |
| `storageDriveBytes` | Bytes | Belegter Platz der Dateien (mit Versionen und Papierkorb); darüber sind neue Uploads gesperrt. |
| `displayLinks` | Stück | Höchstzahl aktiver Display-Links. |
| `shares` | Stück | Höchstzahl Freigaben (Mitglieder und Einladungen) eigener Ordner. |
| `retentionDays` | Tage | Längste einstellbare Aufbewahrung der Sicherungen in Tagen. |
| `uploadKbps` | KB/s | Höchste Upload-Geschwindigkeit der Agents in KB/s. |

Durchsetzung: Kopplung (`backupServers`/`backupDesktops`; Ersetzen oder erneutes Koppeln derselben Installation zählt nicht zusätzlich), `POST /dashboard/displays`
(`displayLinks`), Einladungen (`shares`), `POST /uploads` und `POST /files/uploads` (Speicher Fotos/Dateien: Nutzung + neue Datei > Limit → `409`),
`PATCH /devices/{id}` (`retentionDays`: eine Aufbewahrung über dem Limit lässt sich nicht noch verlängern), `/internal/restic-auth` (Speicher Backups: ab Limit
`403` für neue Daten; Lesen und Sperren bleiben) und `/agent/config` (`uploadKbps`). Direkt-Uploads über rclone und Workspace-Uploads zählen für die
Speicher-Limits nicht als eigene Prüfung (sie erscheinen in der Nutzung, sobald sie abgeschlossen sind).

### Endpunkte (Rechte `admin.users` bzw. `admin.orgs`, sonst `404`)

- `GET /admin/access` → `{ "permissions": [ { key, label, description, parent, module, depth, reserved } ], "limits": [ { key, label, unit, description } ], "orgRoles": ["owner","admin","member","viewer"] }`
- `GET /admin/roles` → `{ "roles": [ { id, key, name, description, builtin, permissions: [Schlüssel], limits: { Name: Zahl|null }, users } ] }` · `POST /admin/roles { name, description?, permissions, limits }` → `201` ·
  `PATCH /admin/roles/{id}` (nur übergebene Felder) · `DELETE /admin/roles/{id}` → `204` (`409 builtin_role`, `409 role_in_use`). Ungültige Rechte/Limits → `422`; Kind-Rechte ohne Eltern werden entfernt.
- `GET /admin/orgs` → `{ "orgs": [ { id, name, members, devices } ] }` · `POST /admin/orgs { name }` → `201` · `PATCH /admin/orgs/{id} { name }` → `204` · `DELETE /admin/orgs/{id}` → `204` (Geräte werden persönlich)
- `GET /admin/orgs/{id}/members` → `{ "members": [ { userId, email, displayName, role } ] }` · `PUT /admin/orgs/{id}/members/{userId} { "role": "owner|admin|member|viewer" }` → `204` ·
  `DELETE /admin/orgs/{id}/members/{userId}` → `204` (Geräte des Mitglieds verlassen die Organisation; `409 last_owner`)
- `GET /admin/users/{id}/access` → `{ roleId, roleKey, permissionOverrides: { Recht: bool }, limitOverrides: { Name: Zahl|null }, permissions: [wirksam], limits: { Name: { limit, used } }, orgs }`
- `PATCH /admin/users/{id}/access { roleId?, permissions?: { "<recht>": true|false|null }, limits?: { "<name>": Zahl|null|"inherit" } }` → wie `GET`. `permissions`: `true` erlauben, `false` verbieten, `null` erben;
  `limits`: Zahl, `null` = unbegrenzt, `"inherit"` = Wert der Rolle.
- `GET /admin/audit?limit=50&event=…&before=<id>` (Recht `admin.audit`) → `{ "entries": [ { id, userId, email, event, details, createdAt } ] }`, neueste zuerst. Ereignisse: `role_created`, `role_changed`,
  `role_deleted`, `user_access_changed`, `org_created`, `org_renamed`, `org_deleted`, `org_member_set`, `org_member_removed`, `device_org_changed` und die früheren (`account_changed`, `settings_changed` …).

**Schutz vor Rechte-Ausweitung:** Wer kein Instanz-Administrator ist, kann nur Rechte (Rollen, Überschreibungen) vergeben, die er selbst hat, setzt kein `isAdmin` und ändert keine
Instanz-Administratoren (`403 permission_denied`).

### Agent: `GET /agent/config`

Zusätzlich zu `modules` (nach Rechten gefiltert, siehe Module) `"allowed": { "backup", "metrics", "ops", "sync", "proxyJobs": bool, "opsParts": ["services","updates","tls","software","system","processes","dbload","http","availability"] }`
und `"limits": { "uploadKbps": int|null, "retentionDays": int|null }`. `settings.uploadLimitKBps` ist schon mit dem Limit des Kontos verrechnet (`0` = unbegrenzt → das Limit, sonst der kleinere Wert). Der Server speichert
keine Messwerte/Betriebsdaten eines Kontos ohne `dashboard.view` und lässt ohne `backup.view` keinen Zugriff aufs Repository zu.

### `GET /admin/users[?status=pending|active|blocked]`

`{ "users": [ { "id", "email", "displayName", "status", "isAdmin", "login": { "google": bool, "password": bool },
"createdAt", "activatedAt", "lastLoginAt" } ] }` (wartende zuerst).

### `POST /admin/users` `{ "email", "displayName"?, "password", "status"?, "isAdmin"? }` → `201` Konto

### `PATCH /admin/users/{id}` `{ "status"?: "pending|active|blocked", "isAdmin"?: bool, "displayName"?: string }` → Konto

Sperren beendet alle Sitzungen des Kontos (auch Agent-Geräte). `409 self_change_forbidden` (eigenes Konto sperren oder
herabstufen), `409 last_admin` (letzter aktiver Administrator). Später kommen hier Rechte und Grenzen je Konto und
Bereich hinzu.

### `POST /admin/users/{id}/password` `{ "password" }` → `204`

Setzt das Passwort (mindestens 10 Zeichen) und beendet die Sitzungen des Kontos.

## Clients

### `GET /clients` (angemeldet)

Vom Server gebaute Clients (`polder-build-clients`) für „Gerät hinzufügen“:
`{ "files": [ { "platform": "windows|macos|linux|android", "kind": "agent|desktop|app", "arch", "file", "sha256",
"size", "version", "builtAt" } ] }`. Download unter `/downloads/<file>` (nginx, ohne Anmeldung), Prüfsumme zusätzlich
als `/downloads/<file>.sha256`.

## Hochladen

### `POST /media/check`
`{ "sha256": ["hex", …] }` (max. 1000) → `{ "existing": { "hex": "mediaId", … } }`. Medien mit `backupState: "failed"` fehlen in `existing` (die App soll sie erneut hochladen).

### `POST /uploads`
```json
{
  "sha256": "hex", "size": 3456789,
  "source": {
    "originalFilename": "20240501_100000.jpg", "relativePath": "DCIM/Camera/", "bucketDisplayName": "Camera",
    "ownerPackageName": "com.sec.android.app.camera", "mediastoreId": 1234, "dateAdded": 1714550400, "dateModified": 1714550400,
    "deviceName": "Galaxy S24"
  },
  "meta": {
    "mediaType": "image", "mimeType": "image/jpeg", "width": 4000, "height": 3000, "durationMs": null,
    "takenAt": "2024-05-01T08:00:00Z", "takenAtOffsetMin": 120, "takenAtSource": "exif",
    "latitude": 48.1, "longitude": 11.5, "altitude": 520.0, "isFavorite": false
  }
}
```
Pflichtfelder (streng, sonst `422`): `sha256`, `size` (> 0), `source.originalFilename`. Enthält `originalFilename` einen Pfad (`/` oder `\`), wird nur der Dateiname danach verwendet.
Alle `meta`-Felder sind optional; **unplausible Werte führen nicht zu 422**, sondern werden verworfen (Server protokolliert nur die Feldnamen): z. B. `latitude`/`longitude` außerhalb ±90/±180 (beide verworfen, dann auch `altitude`), `altitude` außerhalb −20000…100000, `takenAtOffsetMin` außerhalb ±900, `durationMs` < 0, `width`/`height` < 1 (beide verworfen), ungültiges `takenAt` (dann gilt `dateModified` bzw. der Upload-Zeitpunkt).
- `200` `{ "status": "exists", "media": Media }` – Datei gibt es schon (Hash je Nutzer); die Herkunft wurde ergänzt. Nichts hochladen. (Ist die gesicherte Kopie defekt, `backupState: "failed"`, kommt stattdessen `201 upload`.)
- `201` `{ "status": "upload", "uploadId": "uuid", "offset": 0, "chunkSize": 8388608, "expiresAt": "…" }` – gibt es schon einen offenen Upload mit diesem Hash, wird dieser fortgesetzt (`offset` > 0).
- `507 insufficient_storage`
- `503 storage_unavailable` (`Retry-After`) – nur bei sehr großen Dateien (Direktmodus, siehe unten): keine Storage Box erreichbar → später erneut.

**Sehr große Dateien (Direktmodus, `docs/KONZEPT.md` Abschnitt 15).** `size` bis 1 TiB (vorher 100 GiB; Grenze ist praktisch der Platz auf den Storage Boxen). Ab einer Schwelle (Server-Einstellung, Standard 4 GB) bzw. wenn die Datei gerade nicht in den Server-Spool passt, schreibt der Server die Stücke sofort verschlüsselt auf die Storage Box statt sie zu sammeln. **Für Clients ändert sich nur:** `POST /uploads` und `PATCH` können `503 storage_unavailable` mit `Retry-After` liefern (Box gerade weg) – nach der Wartezeit mit `HEAD`/`GET /uploads/{id}` bzw. dem `offset` aus der Antwort fortsetzen; ein `409 offset_mismatch` kann nach einem Serverabsturz einen **kleineren** `offset` als zuletzt bestätigt nennen (höchstens ein Segment, 64 MiB) – ab dort erneut senden. Chunkgröße, `complete`, `507` und alle übrigen Antworten bleiben gleich (`507` heißt im Direktmodus: im Spool ist nicht einmal Platz für ein Segment bzw. keine Box hat Platz). Gilt genauso für `POST /files/uploads` und Workspace-Uploads.

### `HEAD /uploads/{id}` / `GET /uploads/{id}`
Header `Upload-Offset`, `Upload-Length`; GET zusätzlich Body `{ "uploadId", "offset", "size", "expiresAt" }`.

### `PATCH /uploads/{id}`
Header `Upload-Offset: <n>`, `Content-Type: application/offset+octet-stream`, Body = nächstes Stück (≤ 16 MiB, empfohlen 8 MiB).
- `204` mit Header `Upload-Offset: <neu>`
- `409 offset_mismatch` (`"offset"` im Body) → ab dort weitermachen (im Direktmodus nach einem Absturz ggf. auch weiter vorn)
- `503 storage_unavailable` (nur Direktmodus; `Retry-After`, `"offset"` im Body = bestätigter Stand) → nach der Wartezeit ab `offset` fortsetzen

### `POST /uploads/{id}/complete`
Server prüft Größe und SHA-256, legt das Medium an (gleicher Weg wie Takeout-Import).
- `201` `{ "media": Media }` (`backupState: "pending"`, wird später `verified`; sehr große Dateien werden nach dem Abschluss in Durchgängen von der Box zurückgelesen – bei 200 GB rund eine Stunde)
- `200` `{ "media": Media }`, falls inzwischen ein Duplikat existiert (bzw. eine defekte gesicherte Kopie damit ersetzt wurde)
- `409 upload_incomplete`, `422 hash_mismatch`

### `DELETE /uploads/{id}` → `204`

Offene Uploads verfallen nach 7 Tagen.

## Vorschauen

### `PUT /media/{id}/previews/{variant}`
`variant` = `thumb` (~320 px, alle Medien) oder `large` (2048 px; die App schickt sie für RAW/HEIC, der Server nimmt sie aber für jedes Medium an). Body = Bilddaten, `Content-Type: image/webp` (oder `image/jpeg`), max. 2 MiB. Optional Header `X-Width`, `X-Height`.
→ `204` ohne Body/Content-Type (gibt es die Variante schon, wird nichts geändert).

### `GET /media/{id}/previews/{variant}`
→ Bilddaten, `Cache-Control: private, max-age=31536000, immutable`, `ETag`. `404`, wenn (noch) nicht vorhanden.

### `GET /packs?variant=thumb`
`{ "packs": [ { "id": "uuid", "period": "2024-05", "variant": "thumb", "segment": 1, "entryCount": 812, "size": 15234567, "createdAt": "…" } ] }` – neueste Monate zuerst. Vorschauen, die noch in keinem Paket sind, einzeln über `GET /media/{id}/previews/thumb` holen.

### `GET /packs/{id}`
Entschlüsselter Stream im Format **LMB1** (`Content-Type: application/vnd.luma.bundle`, Header `X-Entry-Count`):
```
"LMB1"
wiederholt: Medien-ID (16 Byte, UUID binär) ‖ Variante (u8: 0 thumb, 1 large) ‖ Länge (u32 BE) ‖ Bilddaten
```
Endgültig gelöschte Medien sind nicht enthalten.

## Originale

### `GET /media/{id}/original`
Ganze Datei, unterstützt `Range: bytes=…` (`206`), `Accept-Ranges: bytes`, `ETag: "<sha256>"`, `Content-Type`, `Content-Disposition: attachment; filename*=UTF-8''<Originalname>`. Liegt die Datei noch im Server-Spool, wird von dort geliefert. `503 storage_unavailable`, wenn die Box nicht erreichbar ist.

## Medien

### `GET /media?cursor=…&limit=200`
Alle Medien des Nutzers **inklusive** Papierkorb und Archiv, neueste zuerst (`takenAt` absteigend). Antwort `{ "items": [Media], "nextCursor": "…" | null }`. Für die Erstsynchronisierung auf einem neuen Handy.

### `GET /media/{id}` → `Media`
### `PATCH /media/{id}` `{ "isFavorite"?: bool, "archived"?: bool, "description"?: string|null }` → `Media`
Zusätzlich (360°, setzt `projectionSource: "manual"`; die automatische Erkennung ändert danach nichts mehr):
`"projection": "equirectangular" | "dual_fisheye" | null` (null = normale Darstellung) und/oder
`"projectionParams": { "yawDeg"?, "pitchDeg"?, "rollDeg"? (je −360…360, gespeichert normiert auf −180…180), "fovDeg"? (150…240), "layout"? }` – wird mit den vorhandenen Werten zusammengeführt.
`projectionParams` ohne Projektion des Mediums oder Werte außerhalb der Bereiche → `422 validation_failed`.
### `DELETE /media/{id}` → `Media` (in den Papierkorb)
### `POST /media/{id}/restore` → `Media` (aus dem Papierkorb)
### `DELETE /trash/{id}` → `204` (endgültig; nur aus dem Papierkorb)
### `POST /trash/empty` → `204`
Bis zu 50 Medien werden sofort gelöscht, ein größerer Papierkorb im Hintergrund (alles, was zum Zeitpunkt der Anfrage im Papierkorb lag). Die Löschungen kommen wie üblich über `/sync/changes` (`deletedMedia`).
### `POST /media/batch`
`{ "ids": ["uuid", …], "action": "trash" | "restore" | "purge" | "favorite" | "unfavorite" | "archive" | "unarchive" }` (max. 500) → `{ "media": [Media], "deleted": ["uuid"] }`
`media` enthält die angefragten Medien und zusätzlich mitgeänderte (Proxy-Videos, beim Wiederherstellen eines Proxys sein Original, bei `trash`/`restore` die Originale bearbeiteter Versionen bzw. von Proxys, deren Darstellung sich dadurch ändert).

### `GET /albums` → `{ "albums": [Album] }`
### `GET /albums/{id}/media?cursor=&limit=` → wie `/media`
### `GET /people` → `{ "people": [Person] }`
### `GET /people/{id}/media?cursor=&limit=` → wie `/media`

## Synchronisierung

### `GET /sync/state` → `{ "cursor": "88412-0", "sourceRulesVersion": "…" }`
### `GET /sync/changes?cursor=88412-0&limit=500`
```json
{
  "cursor": "88415-12890", "hasMore": false,
  "media": [Media], "deletedMedia": ["uuid"],
  "albums": [Album], "deletedAlbums": ["uuid"],
  "people": [Person], "deletedPeople": ["uuid"],
  "sourceRulesVersion": "…"
}
```
Der Cursor ist für die App **undurchsichtig** (String unverändert speichern und zurückschicken; Format `<txid>-<seq>`, ältere rein numerische Cursor werden weiter angenommen). `409 cursor_invalid`: Cursor liegt in der Zukunft (Datenbank wurde z. B. aus einer Sicherung wiederhergestellt) oder vor dem aufbewahrten Änderungsprotokoll (Einträge älter als 365 Tage werden gelöscht) → Cursor verwerfen und Erstsynchronisierung wie bei einem neuen Handy. Der Feed liefert nur Änderungen abgeschlossener Transaktionen und überspringt dadurch auch bei parallelen Schreibvorgängen nichts; eine Änderung kann höchstens doppelt kommen. Auch der Wechsel von `backupState` (z. B. → `verified`) erscheint als Änderung des Mediums.

Ablauf neues Handy: `GET /sync/state` (Cursor merken) → `GET /media` seitenweise (neueste zuerst) → `GET /albums`, `/people` → ab dann nur noch `/sync/changes` ab dem gemerkten Cursor. Ändert sich `sourceRulesVersion`, `GET /source-rules` neu laden.

## Herkunfts-Kategorien

### `GET /source-rules`
```json
{ "version": "…", "rules": [ { "priority": 100, "categoryKey": "whatsapp", "label": "WhatsApp",
  "field": "ownerPackageName", "pattern": "^com\\.whatsapp(\\.w4b)?$" } ] }
```
`field` ∈ `origin`, `ownerPackageName`, `relativePath`, `bucketDisplayName`, `takeoutDeviceFolder`, `originalFilename`.
Auswertung (App und später Web identisch): Regeln nach `priority` aufsteigend; für jede Regel alle Herkünfte des Mediums (primäre zuerst); erste Übereinstimmung (Regex, Groß-/Kleinschreibung egal) bestimmt die Kategorie. Keine Übereinstimmung → Kategorie `other`, Anzeigename = `bucketDisplayName` der primären Herkunft (sonst „Sonstige“).

## Sonstiges

### `GET /health` → `200 { "status": "ok" }` bzw. `503 { "status": "degraded" }` (ohne Details)

## Web-Oberfläche

Die Web-Oberfläche (`/web`, `docs/KONZEPT.md` Abschnitt 12) nutzt ausschließlich die Endpunkte oben, mit denselben Regeln wie die App:
- Anmeldung mit dem Google-ID-Token aus „Sign in with Google“ (Web-Client-ID, `azp` = Web-Client); `deviceName` z. B. „Browser (Chrome, Windows)“, `deviceModel` „Chrome 141“, `appVersion` „web-1.0.0“, `installationId` zufällig je Browser.
- Hochladen: `source.originalFilename` = Dateiname, `source.bucketDisplayName` = „Web-Upload“ (bei Ordnern der Ordnername, `relativePath` = Ordnerpfad mit `/` am Ende), `source.dateModified` = Änderungsdatum der Datei; `meta.mediaType` aus der Endung, `meta.takenAt` = Änderungsdatum mit `takenAtSource: "file"` und dem Offset der Browser-Zeitzone (schwache Quelle, das EXIF-Datum ersetzt sie). Danach ggf. `PUT /media/{id}/previews/thumb` (WebP, 320 px).
- Pfade unter `/_sw/…` gehören nicht zur API: Sie existieren nur im Service Worker des Browsers, der damit `GET /media/{id}/original` mit Header und `Range` aufruft (Video-Streaming, Downloads).

## Dateien

Konzept: `docs/KONZEPT-DATEIEN-BACKUP.md` Abschnitt 3. Alle Endpunkte prüfen den Zugriff (Eigentümer oder angenommene Freigabe); kein Zugriff → `404`.
Sichtbar, aber Rolle reicht nicht (`viewer` schreibt, Mitglied verwaltet die Freigabe) → `403 forbidden`. Papierkorb-Inhalte sieht nur der Eigentümer (für Mitglieder `404`); Änderungen an Knoten im Papierkorb → `409 conflict`.
Namen: NFC, je Ordner ohne Groß-/Kleinschreibung eindeutig (außerhalb des Papierkorbs); verboten sind leer, `.`, `..`, `/`, `\`, Steuerzeichen und mehr als 255 Byte UTF-8 (`422 validation_failed`, Feld `name` bzw. `path`).

### FileNode
```json
{
  "id": "uuid", "parentId": "uuid|null", "kind": "file",          // file | folder
  "name": "Rechnung.pdf", "size": 123456, "mimeType": "application/pdf",
  "sha256": "hex|null",                                             // nur Dateien (aktuelle Version)
  "versionId": "uuid|null", "modifiedAt": "…", "createdAt": "…", "updatedAt": "…",
  "origin": "upload",                                               // upload | web | android_backup | sync | google_drive | google_takeout
  "ownerId": 1, "role": "owner",                                    // owner | editor | viewer (Rolle des Anfragenden)
  "shared": false,                                                  // Ordner ist (oder liegt in) einer Freigabe
  "backupState": "verified",                                        // nur Dateien: pending | stored | verified | failed
  "trashedAt": null, "purgeAt": null,
  "childCount": null                                                // nur Ordner in Listen
}
```
Wurzel: `parentId = null` (eigene Wurzel). In Pfaden steht für die Wurzel `root`.
- Ordner: `size` = 0, `mimeType`, `sha256`, `versionId`, `backupState` = `null`.
- Mitglieder sehen den freigegebenen Ordner als oberste Ebene: dort ist `parentId = null` (Unterscheidung über `ownerId`/`role`).
- `shared`: der Knoten ist (oder liegt in) ein(em) Ordner mit offener oder angenommener Einladung.
- `purgeAt` = `trashedAt` + 30 Tage (auch für die Inhalte eines gelöschten Ordners).

### `GET /files/folders/{id|root}/children?cursor=&limit=200&sort=name|modified|size&order=asc|desc`
→ `{ "folder": FileNode|null, "path": [ { "id", "name" } ], "items": [FileNode], "nextCursor": "…|null" }` (Ordner immer vor Dateien).
`folder` = `null` und `path` = `[]` für `root`. `path` reicht von der obersten Ebene bis einschließlich des Ordners (für Mitglieder ab dem freigegebenen Ordner). Standard `sort=name&order=asc`, `limit` höchstens 1000; ungültiger Cursor/Parameter → `400`; Knoten ist eine Datei → `409 conflict`. Liegt der Ordner selbst im Papierkorb (nur Eigentümer), werden seine mitgelöschten Inhalte gelistet, sonst nie Papierkorb-Inhalte.
### `GET /files/nodes/{id}` → `FileNode`
### `GET /files/resolve?path=/Google Drive/Belege` → `FileNode` (Pfad relativ zur eigenen Wurzel; `404`, wenn nicht vorhanden)
Ohne Groß-/Kleinschreibung, ohne Papierkorb; leerer Pfad bzw. `/` → `404`.
### `POST /files/folders` `{ "parentId": "uuid|null", "name": "…", "onConflict": "fail|reuse|rename" }` → `201 FileNode` (`reuse`: vorhandenen gleichnamigen Ordner zurückgeben, `200`). Ohne `onConflict` = `fail` → `409 name_exists` mit `"existingId"`.
### `POST /files/folders/ensure` `{ "parentId": "uuid|null", "path": "Geräte/Galaxy S24/Download" }` → `FileNode` (legt fehlende Ordner an)
Immer `200`. Vorhandene Ordner werden ohne Groß-/Kleinschreibung wiederverwendet; ist ein Pfadteil eine Datei → `409 name_exists`.
### `PATCH /files/nodes/{id}` `{ "name"?: "…", "parentId"?: "uuid|null", "onConflict"?: "fail|rename" }` → `FileNode` (Umbenennen/Verschieben; nicht in eigene Unterordner, nicht aus einer Freigabe heraus)
`parentId` vorhanden (auch `null` = Wurzel) → verschieben. Standard `onConflict: fail` → `409 name_exists`. `409 conflict`: in sich selbst oder einen Unterordner, in einen Ordner eines anderen Eigentümers, als Mitglied aus der Freigabe heraus (der Eigentümer darf das), Freigaben würden verschachtelt. Den freigegebenen Ordner selbst ändert nur der Eigentümer (`403 forbidden`).
### `DELETE /files/nodes/{id}` → `FileNode` (in den Papierkorb)
Editor oder Eigentümer; landet im Papierkorb des Eigentümers. Ordner samt Inhalt (Kinder bekommen dasselbe `trashedAt`, im Papierkorb steht nur der Ordner). Schon gelöscht → unverändert `200`. Den freigegebenen Ordner selbst löscht nur der Eigentümer (`403`).
### `POST /files/nodes/{id}/restore` `{ "onConflict"?: "rename|fail" }` → `FileNode`
Nur Einträge des Papierkorbs (sonst `409 conflict`), Standard `rename` („Name (2).ext“). Fehlt der alte Ordner oder liegt er selbst im Papierkorb → in die Wurzel. Mit dem Ordner gelöschte Inhalte kommen mit zurück, vorher einzeln gelöschte bleiben im Papierkorb.
### `GET /files/trash?cursor=&limit=` → `{ "items": [FileNode], "nextCursor" }`
Eigener Papierkorb (nur die gelöschten Wurzeln, neueste zuerst; Ordner mit `childCount`), `limit` Standard 100, höchstens 500.
### `DELETE /files/trash/{id}` → `204` · `POST /files/trash/empty` → `204`
Nur Eigentümer, nur Einträge des Papierkorbs (sonst `409 conflict`). Leeren: bis zu 50 Einträge sofort, der Rest im Hintergrund. Ein Blob wird erst gelöscht, wenn keine Version mehr auf ihn zeigt. Nach 30 Tagen löscht der Server Papierkorb-Einträge selbst.
### `GET /files/nodes/{id}/content?version={versionId}` → Datei (Range wie `/media/{id}/original`, `Content-Disposition: attachment; filename*=UTF-8''…`, `ETag` = SHA-256)
Ohne `version` die aktuelle Version. `If-None-Match` → `304`, `If-Range`, `416` bei unerfüllbarem Bereich, `503 storage_unavailable`. Ordner → `409 conflict`. Antwort mit `Content-Security-Policy: default-src 'none'; sandbox` (Inhalt nie als Seite ausführen).
### `GET /files/nodes/{id}/zip` → Ordner als ZIP (gestreamt, ZIP64, ohne Papierkorb-Inhalte)
### `POST /files/zip` `{ "ids": ["uuid", …] }` → ZIP mehrerer Knoten (gleicher Elternordner)
ZIP: Methode „stored“, UTF-8-Namen, Zeitstempel in `DEFAULT_TIMEZONE` (Europe/Berlin), leere Ordner als eigene Einträge, `Content-Length` vorab bekannt. Ein Ordner kommt mit seinem Namen als oberster Ebene (`Fotos/…`, Datei `Fotos.zip`); bei `POST /files/zip` liegen die Knoten auf oberster Ebene, Dateiname `<Elternordner>.zip` (Wurzel: `Dateien.zip`). Höchstens 1000 `ids`; leer oder aus verschiedenen Ordnern → `422 validation_failed`. Mehr als 500 000 Einträge (Dateien + Ordner, `ZIP_MAX_ENTRIES`) → `422 validation_failed` vor dem ersten Byte (Unterordner einzeln herunterladen); ein Download darf höchstens eine Stunde dauern (PHP-FPM `request_terminate_timeout`). Liegt Inhalt nur auf der Storage Box und ist sie weg → `503` vor dem ersten Byte.
### `GET /files/nodes/{id}/versions` → `{ "versions": [ { "id", "size", "sha256", "modifiedAt", "createdAt", "createdBy": {"id","displayName"}, "deviceName", "current": bool } ] }`
Neueste zuerst (auch für Viewer). `createdBy` = `null`, wenn das Konto nicht mehr existiert. Alte Versionen bleiben 30 Tage, höchstens 100 je Datei; die aktuelle bleibt immer.
### `POST /files/nodes/{id}/versions/{versionId}/restore` → `FileNode`
Editor/Eigentümer; legt eine neue Version mit dem alten Inhalt an (`modifiedAt` = jetzt).
### `GET /files/search?q=…&limit=50` → `{ "items": [FileNode + "path": "…"] }` (Name enthält Suchbegriff, ohne Groß-/Kleinschreibung)
Eigene Knoten und Knoten in angenommenen Freigaben, ohne Papierkorb; exakte Treffer zuerst, dann Ordner vor Dateien. `path` = Pfad des Elternordners (`/` = oberste Ebene; für Mitglieder ab dem freigegebenen Ordner, z. B. `/Familie/Belege`). `q` 1–200 Zeichen (`%` und `_` sind keine Platzhalter), `limit` höchstens 200.
### `GET /files/usage` → `{ "files": { "count", "bytes" }, "trash": { "count", "bytes" }, "versions": { "bytes" } }`
Nur eigene Dateien (Speicher des Eigentümers): `files` ohne Papierkorb, `versions` = Summe der nicht aktuellen Versionen.

### Hochladen einer Datei
`POST /files/uploads`
```json
{ "sha256": "hex", "size": 123, "parentId": "uuid|null", "name": "Rechnung.pdf",
  "modifiedAt": "…", "mimeType": "application/pdf",
  "onConflict": "version|rename|fail",        // gleicher Name im Ordner: neue Version (Standard) | „Name (2).pdf“ | 409
  "baseVersionId": "uuid|null",               // Sync: nur neue Version, wenn aktuelle Version == baseVersionId, sonst 409 version_conflict
  "origin": "upload", "deviceName": "Galaxy S24" }
```
- `200 { "status": "exists", "file": FileNode }` – Inhalt gibt es beim Eigentümer schon (Deduplizierung) → Knoten/Version sofort angelegt, nichts übertragen. Für Mitbearbeiter nur, wenn sie den Inhalt schon sehen (Datei in der Freigabe) oder selbst übertragen haben – sonst `201 upload` (der Hash allein gibt keinen Zugriff auf private Dateien des Eigentümers). Gleicher Inhalt wie die aktuelle Version derselben Datei → keine neue Version.
- `201 { "status": "upload", "uploadId", "offset", "chunkSize", "expiresAt" }` → weiter mit `PATCH /uploads/{id}` / `HEAD` wie bei Medien.
- `POST /uploads/{id}/complete` → `201 { "file": FileNode }` (bzw. `200`) · `409 version_conflict` (`"currentVersionId"`) · `409 name_exists`.
- `0`-Byte-Dateien sind erlaubt (dann immer `status: exists`; `sha256` muss der leeren Datei entsprechen, sonst `422`).
- Schon vor der Übertragung: `409 name_exists` (`onConflict: fail`, oder gleichnamiger Ordner ohne `rename`), `409 version_conflict` (`baseVersionId` passt nicht), `403 forbidden` (Viewer), `409 conflict` (Zielordner im Papierkorb), `507`. Gibt es die Datei unter dem Namen nicht (mehr), legt auch ein Aufruf mit `baseVersionId` eine neue Datei an.
- Erneuter `POST /files/uploads` mit gleichem Inhalt und gleichem Ziel (Ordner + Name ohne Groß-/Kleinschreibung) setzt den offenen Upload fort (`offset` > 0); die Angaben des letzten Aufrufs gelten. Derselbe Inhalt für ein anderes Ziel ist ein eigener Upload.
- Speicher und Deduplizierung gehören dem Eigentümer des Zielordners (auch bei Uploads von Mitbearbeitern). In der Version stehen `createdBy` = hochladendes Konto und `deviceName` = Angabe bzw. Gerätename der Sitzung.
- `complete`: `201`, wenn eine Datei oder Version entstanden ist; `200` bei gleichem Inhalt wie die aktuelle Version. Kommt `409 version_conflict`/`name_exists` erst beim Abschluss (z. B. ein anderes Gerät war schneller), bleibt der übertragene Inhalt gespeichert und der Upload ist erledigt: die Konfliktkopie (`POST /files/uploads` mit neuem Namen) antwortet sofort mit `exists`.

### Änderungen (Sync-Clients)
### `GET /files/changes?cursor=…&limit=500` (ohne Cursor: aktueller Cursor, leere Liste)
→ `{ "cursor": "…", "hasMore": false, "nodes": [FileNode], "deleted": ["uuid"] }` – enthält eigene Knoten und Knoten in angenommenen Freigaben; in den Papierkorb verschobene Knoten kommen mit `trashedAt`. Cursor-Regeln wie `/sync/changes` (`409 cursor_invalid`).
Geliefert wird immer der aktuelle Zustand. `deleted` enthält auch Knoten, die der Nutzer nicht mehr sehen darf: endgültig gelöscht, Freigabe entzogen/verlassen, aus der Freigabe verschoben, für Mitglieder auch Knoten im Papierkorb des Eigentümers. Nach dem Annehmen einer Freigabe kommen alle ihre Knoten. Auch der Wechsel von `backupState` erscheint als Änderung. Ersteinlesen: Cursor ohne Parameter holen, dann die Ordner über `children` lesen. Dateien erscheinen nicht in `/sync/changes`.

## Freigaben

### `GET /files/nodes/{id}/shares` → `{ "members": [ { "id", "email", "user": {"id","displayName"}|null, "role", "state", "invitedAt", "acceptedAt" } ] }` (nur Eigentümer)
Ohne entzogene Mitglieder; `user` erst nach Annahme gesetzt; Ordner ohne Freigabe → leere Liste. Mitglieder → `403 forbidden`.
### `POST /files/nodes/{id}/shares` `{ "email": "…", "role": "viewer|editor", "message"?: "…" }` → `201 Member` (Mail mit Einladungslink; erneut einladen = neue Mail)
Nur Eigentümer, nur Ordner (sonst `409 conflict`). Antwort zusätzlich `"mailSent": bool` – schlägt der Versand fehl, bleibt die Einladung gültig (annehmbar unter „Einladungen“). Erneut einladen (offene Einladung an dieselbe Adresse, ohne Groß-/Kleinschreibung): dieselbe `id`, neue Rolle, neues Token, neue Frist; das alte Token gilt nicht mehr. Bereits Mitglied → `409 conflict` (Rolle per `PATCH` ändern). Eigene Adresse → `422`. Freigaben verschachteln sich nicht: Ordner liegt in einer Freigabe oder enthält eine → `409 conflict`. Höchstens 50 Einladungen je Stunde → `429 rate_limited`. Link: `PUBLIC_URL` (Standard `https://polder.example.org`) + `/#/invitation/<token>`; Token 43 Zeichen Base64url (256 Bit), 30 Tage gültig.
### `PATCH /files/shares/{memberId}` `{ "role": "viewer|editor" }` → `Member`
Nur Eigentümer (Mitglied → `403`), nur offene oder angenommene Mitgliedschaften.
### `DELETE /files/shares/{memberId}` → `204` (Eigentümer entzieht; Mitglied verlässt die Freigabe mit demselben Aufruf auf die eigene Mitgliedschaft)
Danach `state: revoked` (nicht mehr in der Liste); der Zugriff endet sofort, offene Tokens werden ungültig.
### `GET /files/shared` → `{ "items": [FileNode + "sharedBy": {"id","displayName","email"}, "membership": {"id","role"}] }` (angenommene Freigaben anderer)
Ohne Ordner, die beim Eigentümer im Papierkorb liegen. `membership.id` ist die eigene Mitglieds-ID: Verlassen der Freigabe mit `DELETE /files/shares/{membership.id}`.
### `GET /invitations` → `{ "invitations": [ { "id", "folderName", "role", "invitedBy": {"displayName","email"}, "invitedAt", "expiresAt" } ] }` (offen, an die E-Mail des Kontos)
### `POST /invitations/{id}/accept` → `FileNode` · `POST /invitations/{id}/decline` → `204`
Nur offene, nicht abgelaufene Einladungen an die E-Mail-Adresse des Kontos (ohne Groß-/Kleinschreibung), sonst `404`. Antwort: der freigegebene Ordner aus Sicht des Mitglieds.
### `POST /invitations/accept-token` `{ "token": "…" }` → `FileNode` (Link aus der Mail; Token gilt unabhängig von der E-Mail-Adresse des Kontos, einmalig)
Unbekannt, benutzt, abgelaufen, abgelehnt/entzogen oder Ordner im Papierkorb → `404`; eigene Freigabe → `409 conflict`. Ist das Konto schon Mitglied (über eine andere Adresse), wird das Token nur verbraucht.

## Workspaces (öffentliche Links zu einem Ordner)

Ein **Workspace** gehört einem Konto und zeigt auf **einen eigenen Ordner** in „Dateien“ (Zielordner). Zu jedem Workspace gibt es beliebig viele **Links** (bis 50 aktive je Workspace). Wer einen Link hat, braucht **kein Konto**; je Link ist einstellbar:
- `canUpload`: Dateien hochladen – sie landen im Zielordner (bzw. in Unterordnern beim Hochladen eines Ordners), **ohne** dass der Hochladende etwas vom Inhalt sieht (auch nicht, ob es eine Datei schon gibt).
- `canView`: alle Dateien und Unterordner im Zielordner sehen und herunterladen (nur lesen).
Beides zusammen ist erlaubt; mindestens eines muss gesetzt sein (`422`).

Grundsätze: Zugriff über einen Link nur auf den Teilbaum des Zielordners, nie Papierkorb-Inhalte, nie Versionen, nie Freigabe-/Kontodaten; alles außerhalb → `404`. Liegt der Zielordner im Papierkorb, ist das Konto gesperrt/gelöscht oder der Workspace gelöscht → Link verhält sich wie widerrufen (`404`). Hochgeladenes überschreibt **nie** etwas: gleicher Name → immer „Name (2).ext“ (keine neue Version), keine Deduplizierungs-Abkürzung (`exists`) für Link-Uploads (der Inhalt wird immer übertragen; intern darf der Blob trotzdem geteilt werden). Speicher, Deduplizierung und Kontingent gehören dem Eigentümer. Herkunft der Datei: `origin: "workspace"`, Version `createdBy` = Eigentümer, `deviceName` = „Workspace-Link: <Link-Label>“ (+ „ – <uploaderName>“, falls angegeben).

### Objekte
```json
// Workspace
{ "id": "uuid", "name": "Hochzeit Anna & Ben", "folder": { "id": "uuid", "name": "…", "path": "/Workspaces/Hochzeit Anna & Ben" } | null,
  "createdAt": "…", "updatedAt": "…", "activeLinks": 2 }
// WorkspaceLink
{ "id": "uuid", "workspaceId": "uuid", "label": "Gäste", "canUpload": true, "canView": false,
  "passwordProtected": true, "expiresAt": "…|null", "maxFileBytes": 5368709120,
  "url": "https://polder.example.org/#/w/lws_…",      // immer wieder abrufbar (Token verschlüsselt gespeichert)
  "createdAt": "…", "revokedAt": null, "lastUsedAt": "…|null", "uploadCount": 12, "uploadBytes": 123456789 }
```
`folder` = `null`, wenn der Zielordner endgültig gelöscht wurde (Links dann ungültig, Workspace bleibt bis zum Löschen sichtbar).

### Verwaltung (angemeldet, nur Eigentümer; fremde IDs → `404`; Agent-Token → `403`)
- `GET /workspaces` → `{ "workspaces": [Workspace] }` (neueste zuerst)
- `POST /workspaces` `{ "name": "…", "folderId": "uuid|null" }` → `201 Workspace`. `folderId = null` → Ordner `/Workspaces/<name>` wird angelegt (vorhandener Ordner „Workspaces“ wird wiederverwendet; Namenskonflikt beim Unterordner → „<name> (2)“). Mit `folderId`: eigener Ordner (nicht Datei, nicht im Papierkorb, nicht nur als Mitglied einer Freigabe sichtbar → sonst `404`/`409 conflict`). Derselbe Ordner darf zu mehreren Workspaces gehören. `name` 1…100 Zeichen ohne Steuerzeichen. Höchstens 100 Workspaces je Konto (`409 conflict`).
- `GET /workspaces/{id}` → `Workspace` + `"links": [WorkspaceLink]` (aktive zuerst, widerrufene danach)
- `PATCH /workspaces/{id}` `{ "name"?: "…", "folderId"?: "uuid" }` → `Workspace` (Umbenennen ändert den Ordnernamen **nicht**)
- `DELETE /workspaces/{id}` → `204` (alle Links sofort widerrufen; der Ordner und sein Inhalt bleiben)
- `POST /workspaces/{id}/links` `{ "label": "…", "canUpload": bool, "canView": bool, "password"?: "…", "expiresAt"?: "…|null", "maxFileBytes"?: int|null }` → `201 WorkspaceLink`. `label` 1…100 Zeichen. `password` 8…200 Zeichen (Argon2id). `expiresAt` in der Zukunft (sonst `422`). `maxFileBytes` 1 MiB … 50 GiB, Standard 5 GiB (unabhängig davon gilt die Spool-Grenze des Servers → `507`).
- `PATCH /workspace-links/{id}` `{ "label"?, "canUpload"?, "canView"?, "password"?: "…|null" (null = Passwortschutz entfernen), "expiresAt"?: "…|null", "maxFileBytes"? }` → `WorkspaceLink` (nur aktive Links; Passwortwechsel beendet offene Link-Sitzungen)
- `DELETE /workspace-links/{id}` → `204` (Widerruf; sofort wirksam, auch für laufende Uploads und offene Sitzungen; schon widerrufen → `204`)
- `GET /workspaces/{id}/activity?limit=100` → `{ "items": [ { "at", "linkId", "linkLabel", "action": "upload|download|zip|unlock_failed", "name": "…|null", "size": int|null, "uploaderName": "…|null" } ] }` (neueste zuerst, 90 Tage aufbewahrt, **ohne IP-Adressen**)
- Push an den Eigentümer bei Link-Uploads: „N Dateien über ‚<Workspace>‘ hochgeladen“ (gesammelt, höchstens alle 10 min je Workspace).

### Öffentlicher Zugriff (ohne Konto)
Link: `PUBLIC_URL` + `/#/w/<token>`; Token `lws_` + 43 Zeichen base64url (256 Bit). Die DB speichert SHA-256 (Suche) und das Token verschlüsselt (für `url`). Das Token geht **nur im Header** `X-Workspace-Token` an den Server, nie in Pfad/Query (Ausnahme: signierte Download-URLs, s. u.). Basis-Pfad `/api/v1/public/workspace`. Antworten mit `Cache-Control: no-store`, `X-Robots-Tag: noindex`. Ungültig/widerrufen/abgelaufen → `404 not_found` (kein Unterschied sichtbar). Rate-Limit: nginx-Zone `polder_workspace` (120 Anfragen/min je IP, Spitze 60; Upload-Chunks ausgenommen über eigene, großzügigere Zone `polder_workspace_upload`).
- `GET /public/workspace` → `{ "name": "Hochzeit Anna & Ben", "ownerName": "Max", "canUpload", "canView", "passwordRequired": bool, "unlocked": bool, "expiresAt", "maxFileBytes" }` (`ownerName` = Anzeigename des Kontos). Bei Passwortschutz ohne gültige Sitzung: nur `name`, `passwordRequired: true`, `unlocked: false` (keine weiteren Angaben).
- `POST /public/workspace/unlock` `{ "password": "…" }` → `{ "session": "lwss_…", "expiresAt": "…" }` (12 h; danach Header `X-Workspace-Session` zusätzlich zum Token). Falsch → `403 forbidden`. Höchstens 10 Fehlversuche je Link und IP in 15 min, danach `429` (`Retry-After`); Fehlversuche erscheinen in der Aktivität.
  Alle folgenden Endpunkte verlangen bei Passwortschutz eine gültige Sitzung (sonst `401 unauthorized` mit `"passwordRequired": true`).
- **Ansehen** (`canView`, sonst `403 forbidden`):
  - `GET /public/workspace/folders/{id|root}/children?cursor=&limit=200&sort=name|modified|size&order=asc|desc` → `{ "path": [ { "id", "name" } ], "items": [ { "id", "kind": "file|folder", "name", "size", "mimeType", "modifiedAt", "childCount" } ], "nextCursor" }` (`root` = Zielordner, `path` beginnt unterhalb des Zielordners; IDs außerhalb des Teilbaums → `404`).
  - `POST /public/workspace/nodes/{id}/download` → `{ "url": "/api/v1/public/workspace/dl/<signed>", "expiresAt" }` – für Dateien (Inhalt) und Ordner (ZIP wie `/files/nodes/{id}/zip`); `{id}` = `root` → ZIP des ganzen Zielordners. Die signierte URL (HMAC, gebunden an Link, Knoten und Ablauf 10 min; ungültig nach Widerruf/Passwortwechsel) wird per `GET` ohne Header aufgerufen: Datei mit Range/ETag, `Content-Disposition: attachment`, `Content-Security-Policy: default-src 'none'; sandbox`; `?inline=1` nur für Bilder/Videos/PDF (Vorschau im Browser).
  - `GET /public/workspace/nodes/{id}/thumb` → WebP-Vorschau, falls vorhanden (`404` sonst) – optional für Bilder.
- **Hochladen** (`canUpload`, sonst `403 forbidden`):
  - `POST /public/workspace/uploads` `{ "name": "Foto.jpg", "relativePath": "Ordner/Unterordner"|null, "size": 123, "sha256": "hex", "modifiedAt": "…", "mimeType": "…", "uploaderName": "…|null" }` → `201 { "uploadId", "offset", "chunkSize", "expiresAt" }`. `relativePath`: optionale Unterordner unterhalb des Zielordners (gleiche Namensregeln wie Dateien, höchstens 10 Ebenen; vorhandene Ordner werden wiederverwendet, ohne ihren Inhalt zu verraten). `size` > `maxFileBytes` → `413 payload_too_large`. `uploaderName` 0…100 Zeichen. Erneuter Aufruf mit gleichem Inhalt und Ziel über denselben Link setzt fort.
  - `HEAD|GET /public/workspace/uploads/{id}`, `PATCH /public/workspace/uploads/{id}` (Chunks wie `/uploads/{id}`), `POST /public/workspace/uploads/{id}/complete` → `201 { "name": "Foto (2).jpg", "size" }` (nur der tatsächliche Name, **keine** Knoten-ID). Uploads sind an den Link gebunden (fremder Link → `404`).
  - Höchstens 2000 Dateien und 200 GiB je Link und Tag (`429`), Spool/Speicher wie überall (`507`).
- **Web**: Route `#/w/<token>` ohne Anmeldung (Token nur im Speicher, nie an Dritte; Sitzung in `sessionStorage`). Seite: Name des Workspace, ggf. Passwortabfrage; bei `canUpload` Ablagebereich (Dateien und Ordner per Ziehen oder Auswahl, Fortschritt je Datei, fortsetzbar, optional „Dein Name“); bei `canView` Dateiliste mit Ordnernavigation, Download, „Alles als ZIP“, Bildvorschau. Ohne Navigation der normalen Oberfläche, hell/dunkel nach System.
  Umsetzung (Web): Das Token bleibt im Fragment (Neuladen setzt fort) und geht nie in eine URL; der `sessionStorage`-Schlüssel der Sitzung ist aus SHA-256 des Tokens abgeleitet. Upload-Stücke, Stand und `complete` gehen mit denselben Headern an `/public/workspace/uploads/{id}…`; ein abgebrochener Link-Upload wird nicht per `DELETE` verworfen (nicht im Vertrag – er verfällt mit `expiresAt`). `path` der Ordnerliste darf den geöffneten Ordner als letzten Eintrag enthalten oder nicht (beides wird verstanden). Signierte Download-URLs werden nur angenommen, wenn sie auf `/api/v1/public/workspace/dl/…` des eigenen Ursprungs zeigen; PDF-Vorschau öffnet `?inline=1` in einem neuen Tab. Leere Ordner aus Drag & Drop werden nicht übertragen. Verwaltung in „Dateien → Workspaces“ (`#/files/workspaces[/<id>]`).

### 360°-Abspielversionen (LRV, vom PC erzeugt) und Darstellungen
Ziel: 360°-Videos (v. a. Insta360 `.insv` mit `layout: two_tracks`, 25–30 GB) überall flüssig abspielen, **ohne dass der Server umrechnet**. Quellen in dieser Reihenfolge: (1) **LRV der Kamera**, (2) **vom PC erzeugte Abspielversion**, (3) **Original** direkt im Browser (WebCodecs, nur wo möglich), sonst (4) Vorschaubild + Download.

**Dateien (und Workspaces):**
- LRV-Zuordnung: Eine Datei `LRV_<Datum>_<Zeit>_<NN>_<Nr>.lrv` gehört zu `VID_<Datum>_<Zeit>_<NN>_<Nr>.insv` im **selben Ordner** (gleiches Datum, gleiche Zeit, gleiche Nr.; die zweistellige Linsen-/Spurkennung `NN` darf abweichen, z. B. `_00_` ↔ `_01_`). Der Server ermittelt die Zuordnung beim Anlegen/Umbenennen/Verschieben/Löschen beider Seiten (und für den Bestand per Nachziehen); Groß-/Kleinschreibung egal. Die LRV bleibt eine normale, sichtbare Datei.
- `FileNode.preview.playback` (nur Dateien mit `projection`, sonst `[]`): `[ { "source": "lrv|generated", "id": "uuid", "mimeType": "video/mp4", "size", "width", "height", "videoCodec", "projection", "projectionParams" } ]` – `id` = Knoten-ID der LRV bzw. ID der erzeugten Version. Projektion der LRV: `dual_fisheye` mit `layout: side_by_side` (Parameter wie beim Original; der Server erkennt sie wie bei Medien).
- Abspielen: `GET /files/nodes/{id}/playback/{playbackId}` (Range, ETag, `Content-Type: video/mp4`, gleiche Rechte wie `/files/nodes/{id}`); bei `source: lrv` gleichwertig `GET /files/nodes/{lrvId}/content`. Workspaces (`canView`): `children[].preview.playback` (ohne `videoCodec`), signierte URL über `POST /public/workspace/nodes/{id}/download` mit Body `{ "playbackId": "…" }` (sonst wie bisher), Range wie die übrigen signierten URLs.
**Mediathek:** unverändert `playback` mit `source: "proxy"` (verknüpfte `.lrv`) und neu `source: "generated"` (`mediaId` = Original, Abruf `GET /media/{id}/playback/{playbackId}` mit Range).

**Vom PC erzeugte Abspielversionen (polder-agent / Desktop-App, nur `kind: desktop`):**
- Einstellung je Gerät (lokal in der Desktop-App **und** sichtbar/änderbar in den Geräte-Einstellungen im Web): `"proxyJobs": { "enabled": false, "window": { "from": "22:00", "to": "07:00" } | null, "onlyOnAC": true }` (Teil der vorhandenen Geräte-Einstellungen; Standard aus). Lokal ausgeschaltet gewinnt immer.
- `GET /devices/self/proxy-jobs?limit=1` (Agent-Token) → `{ "jobs": [ { "jobId", "target": "file|media", "id": "uuid", "versionId": "uuid|null", "size", "name", "projection", "projectionParams", "videoCodec", "durationMs" } ] }` – nur eigene Inhalte des Kontos, nur Videos mit `projection` (und `layout: two_tracks` bzw. Codec, den Browser nicht abspielen) ohne LRV/erzeugte Version; Vergabe mit Sperre (ein Job je Gerät, 6 h Lease, `POST /devices/self/proxy-jobs/{jobId}/heartbeat` verlängert, `…/release` gibt frei, `…/fail` `{ "error" }` – nach 3 Fehlschlägen nicht mehr anbieten).
- Original laden: `GET /files/nodes/{id}/content?version=…` bzw. `GET /media/{id}/original` (Range, fortsetzbar) – für Agent-Token in diesem Fall erlaubt.
- Erzeugen (lokal, ffmpeg): bei `two_tracks` beide Spuren nebeneinander zu einem Bild (`dual_fisheye`, `layout: side_by_side`, wie die LRV der Kamera; Zielbreite 2880 px bzw. höchstens Quellbreite×2, H.264 High, ~12 Mbit/s, AAC 128 kbit/s, `+faststart`, Rotation/Projektion unverändert); bei `equirectangular` HEVC/zu groß → H.264 equirektangular 3840×1920 bzw. kleiner. Niedrige Priorität (nice/IDLE), höchstens 1 Job gleichzeitig.
- Hochladen: `POST /devices/self/proxy-jobs/{jobId}/upload` `{ "sha256", "size", "width", "height", "videoCodec", "durationMs", "projection", "projectionParams" }` → `201 { "uploadId", "offset", "chunkSize", "expiresAt" }`; Chunks/HEAD/complete wie `/uploads/{id}` (Direktmodus bei Bedarf). `complete` → `201` und die Version erscheint in `playback` (`source: generated`). Speicher zählt beim Eigentümer; Löschen des Originals (endgültig) löscht die erzeugte Version mit; neue Version des Originals → alte Abspielversion verfällt.
- Agent-Token dürfen nur diese Endpunkte (+ Original-Abruf im Rahmen eines vergebenen Jobs) zusätzlich nutzen (AgentScope-Positivliste).

Festlegungen des Agents (Abspielversionen vom PC):
- **Lokal/Web:** Die Desktop-App schreibt nur lokal (`config.json` `proxyJobs`), nie `settings.proxyJobs` des Servers. Wirksam nur bei `settings.proxyJobs.enabled: true` **und** lokal nicht ausgeschaltet (lokal ohne Angabe = nicht ausgeschaltet; lokal `false` gewinnt immer). `window`/`onlyOnAC` aus dem Web, lokal überschreibbar; fehlt `onlyOnAC`, gilt `true`; fehlt `proxyJobs` ganz (ältere Server), ist die Funktion aus.
- **Abruf:** `GET …/proxy-jobs` nur, wenn alle Bedingungen erfüllt sind (Zeitfenster, Netzteil, Last, keine Sicherung); ohne Auftrag erneut nach 15 min, `404`/`403` auf den Endpunkt → 1 h Pause. Lease-Heartbeat alle 10 min; `404`/`409`/`410` darauf = Auftrag verloren (Abbruch ohne `release`). `release` bei Abbruch (Schalter, Fensterende, Akkubetrieb, Beenden, zu wenig Platz, vorübergehende Fehler); `fail` (Text ≤ 1000 Zeichen) bei ffmpeg-Fehlern, nicht verarbeitbaren Originalen und anderen `4xx`.
- **Original:** Range mit `If-Range: "<ETag>"`; ein ETag aus 64 Hex-Zeichen gilt als SHA-256 und wird nach dem Laden geprüft. `versionId: null` → aktuelle Version.
- **Auftragsarten:** `dual_fisheye` mit `layout: two_tracks` (Spur 1 links, Spur 0 rechts, wie die Server-Vorschau) bzw. `side_by_side` (≤ 2880 px breit) und `equirectangular`; andere → `fail`.
- **Upload-Angaben:** `width`/`height`/`durationMs` aus der fertigen Datei (ffprobe), `videoCodec: "h264"`, `projection` wie im Auftrag, `projectionParams` = Auftrag mit `layout: "side_by_side"` bei Dual-Fisheye (sonst unverändert). `POST …/upload` und `complete` mit `503`/`429` werden nach `Retry-After` wiederholt; der Antwort-Body von `complete` wird nicht ausgewertet (`200`/`201` = fertig), `507` → 6 h Pause.

**Darstellungen (Web und App, nur clientseitig):** Für 360°-Fotos und -Videos (Original, LRV, erzeugt) umschaltbar während der Wiedergabe, ohne Neuladen und an derselben Stelle: **360° drehbar** (Standard), **Rohansicht** (Bild/Video wie gespeichert, z. B. zwei Linsenkreise nebeneinander), **Flach** (ganze Umgebung als entzerrtes 2:1-Panorama, eingepasst), **Little Planet**. Gewählte Darstellung pro Gerät merken.
**Original im Browser (Web):** Bei `two_tracks` mit HEVC (bzw. allgemein, wenn `<video>` es nicht kann) optional „Original (volle Qualität)“: Demux im Browser (mp4box.js, lokal mitgeliefert), WebCodecs-`VideoDecoder` je Spur, Zusammensetzen im WebGL-Shader; nur anbieten, wenn `VideoDecoder.isConfigSupported` für beide Spuren `true` ist; Ton über `AudioDecoder`/Web Audio; Range-Streaming über die vorhandenen Wege (Service Worker bzw. signierte URL). Sonst Hinweis und Abspielversion/Download.

Festlegungen der Server-Umsetzung (360°-Abspielversionen):
- **`id`/`mediaId`**: Dateien – `id` = Knoten-ID der LRV (`source: lrv`) bzw. playbackId (`generated`). Mediathek – `generated` hat `"id"` = playbackId (für `GET /media/{id}/playback/{playbackId}`) und `"mediaId"` = ID des Originals; `proxy` bleibt unverändert (`mediaId` = ID der LRV, ohne `id`). Reihenfolge: LRV/Proxy vor `generated`.
- **Sync**: Entsteht, ändert oder verfällt eine Abspielversion bzw. LRV-Zuordnung (auch: LRV-Vorschau fertig, neue Version der LRV), erscheint das Original in `/files/changes` bzw. `/sync/changes`.
- **LRV-Namen**: `^(PRO_)?LRV_\d{8}_\d{6}_\d{2}_\d{3}\.lrv$` ↔ `^(PRO_)?VID_\d{8}_\d{6}_\d{2}_\d{3}\.insv$` (ohne Groß-/Kleinschreibung, `PRO_` nur zu `PRO_`); andere Namen (z. B. „… (2).lrv“) werden nicht zugeordnet. Mehrere passende LRVs: die mit der jüngsten Änderungszeit. Zugeordnet wird nur bei gleichem Papierkorb-Zustand (liegt der ganze Ordner im Papierkorb, sieht der Eigentümer die Zuordnung dort weiter). Ohne erkannte Projektion des Originals (Vorschau steht aus/ohne 360°) ist `playback` `[]`. Steht die Vorschau der LRV noch aus: `width`/`height`/`videoCodec` = `null`, `projection: dual_fisheye`, Parameter vom Original mit `layout: side_by_side`.
- **Abspielen**: `GET /files/nodes/{id}/playback/{playbackId}` und `GET /media/{id}/playback/{playbackId}` liefern `Content-Type: video/mp4`, `Content-Disposition: inline`, `ETag` = SHA-256, Range/If-Range/304 wie `/content`; nur IDs, die in `playback` stehen, sonst `404`. Agent-Token dürfen sie nicht (`403`).
- **Workspaces**: `POST /public/workspace/nodes/{id}/download` mit `{ "playbackId" }` nur für Dateien; nicht in `playback` stehende IDs bzw. eine LRV außerhalb des Teilbaums → `404`. Die signierte URL ist länger (126 statt 104 Zeichen, zusätzlich die playbackId) und wird beim Abruf erneut geprüft (LRV im Papierkorb/verschoben, Abspielversion verfallen → `404`); immer `video/mp4` inline. In der Aktivität zählt sie als `download` des Originals.
- **Einstellung `proxyJobs`**: optional in `PATCH /devices/{id}` (fehlt sie, bleibt der gespeicherte Stand); geprüft streng wie die übrigen Felder (`enabled`/`onlyOnAC` bool, `window` `null` oder `{from,to}` als `HH:MM`, keine weiteren Felder; Fehler unter `settings.proxyJobs.*`). Standard `{ "enabled": false, "window": { "from": "22:00", "to": "07:00" }, "onlyOnAC": true }`. Mit Agent-Token wird sie wie alle Felder außer `syncFolders` ignoriert (die Desktop-App hält ihre lokale Einstellung selbst). Der Server wertet nur `enabled` und `kind` aus; Zeitfenster und Netzteil prüft der Agent.
- **Bedarf** („Browser spielen es nicht“): `projectionParams.layout = two_tracks`, oder `videoCodec` bekannt und nicht `h264`/`vp8`/`vp9`/`av1`, oder Breite > 4096 px. Nur Videos mit erkannter Projektion (Dateien: Vorschau fertig; nie `.lrv` selbst), nicht im Papierkorb, Eigentümer = Konto des Geräts, ohne LRV-Zuordnung bzw. Proxy-Video (`proxy_of`, nicht im Papierkorb) und ohne erzeugte Version. Reihenfolge: zuletzt angelegt zuerst (Dateien und Medien gemeinsam).
- **Vergabe**: `GET /devices/self/proxy-jobs?limit=1…10` (sonst `400`) liefert höchstens einen Job; ein schon gehaltener gültiger Job kommt erneut (abgelaufene Sperre wird dabei erneuert). Jobs enthalten zusätzlich `"leaseUntil"`; `name` ist bei Medien der ursprüngliche Dateiname. Andere Sitzungen als Agent-Token → `404`; Server, ausgeschaltete Einstellung → `{ "jobs": [] }` (ein gehaltener Job wird dann frei). Läuft die Sperre ab, darf ein anderer PC übernehmen. `heartbeat` → `200 { "jobId", "leaseUntil" }` (+6 h); `release`/`fail` → `204`; `fail` verlangt `error` (1…4000 Zeichen). Fremder, abgelaufener-und-übernommener, ungültig gewordener (neue Version, Papierkorb, gelöscht) Job bzw. ausgeschaltete Einstellung → `404` bei `heartbeat`/`release`/`fail`/`upload`.
- **Hochladen**: `upload` prüft `sha256` (hex), `size` 1…50 GiB, `width`/`height` 16…16384, `videoCodec` (`[a-z0-9_.-]`, ≤ 32), `durationMs` optional 0…86 400 000, `projection`, `projectionParams` (Bereiche wie `PATCH /media/{id}`, zusätzlich `stereo`, `camera`; `dual_fisheye` nur `side_by_side`) → `422` mit `fields`. Upload-Art `playback`, gebunden an das Gerät: `complete` nur mit dem Agent-Token, das den Job hält (sonst `404`), Antwort `201 { "playback": { "source": "generated", "id", "target", "mimeType", "size", "width", "height", "videoCodec", "projection", "projectionParams", "mediaId" | "nodeId"+"versionId" } }`. Ist der Job beim Abschluss ungültig geworden, wird der Inhalt verworfen → `404`. Je Original-Version bzw. Medium höchstens eine erzeugte Version.
- **Verfall**: Neue aktuelle Version einer Datei → Abspielversion und Job der alten Version entfallen; gleicher Inhalt (Version wiederhergestellt, unmittelbar vorher aktuell) → die Abspielversion zieht mit. Papierkorb behält sie; endgültiges Löschen von Datei/Version/Medium löscht sie samt Blob.
- **Original laden**: Medien-Original für Agent-Token nur bei gültigem Job genau dieses Mediums (Sperre nicht abgelaufen, Einstellung an), sonst weiterhin `403`. Datei-Inhalte darf ein Agent-Token ohnehin (Datei-Synchronisation).
Umsetzung (Android): Quellenwahl je Video wie bisher „erst flüssig dekodierbar, sonst unterstützt“ in der Reihenfolge Original (nicht bei `two_tracks`) → LRV/Proxy der Kamera → vom PC erzeugt (innerhalb einer Art wie vom Server geliefert); scheitert eine Quelle mit Dekoder-/Formatfehler, kommt die nächste. Dateien spielen LRV und erzeugte Version über `GET /files/nodes/{id}/playback/{playbackId}` (der Cache-Schlüssel des Video-Caches enthält `size`, weil die URL einer LRV bei neuer LRV-Version gleich bleibt). Die Mediathek erwartet beim Eintrag `source: "generated"` die playbackId wie bei Dateien im Feld `id` (fehlt `mediaId`, gilt das Original). Einträge ohne `id` (bzw. `proxy` ohne `mediaId`), mit unbekannter Projektion oder mit `layout: two_tracks` werden übergangen. Die gewählte Darstellung (`sphere`, `raw`, `flat`, `planet`) liegt im DataStore des Geräts und gilt für Mediathek und Dateien; der Wechsel ändert nur Shader-Parameter (Player und Position bleiben). Bewegungssensor nur bei „360°“, Pinch-Zoom bei „360°“ und „Little Planet“, „Flach“ verschiebt beim Ziehen waagerecht, „Rohansicht“ steht still. Die abgespielte Quelle (Original, Proxy-Video der Kamera, Abspielversion vom PC, mit Auflösung) steht im Darstellungs-Menü der 360°-Leiste.
Umsetzung (Web, `sphere.js`, `panotools.js`, `panoplay.js`, `dualtrack.js`; keine Server-Änderung):
- **Quellen** in allen drei Ansichten (Mediathek, Dateien, Workspaces) in Vertragsreihenfolge: LRV, vom PC erzeugt, Original als `<video>` (nicht bei `two_tracks`) – automatisch die erste, die das Gerät flüssig dekodiert (sonst die erste unterstützte). Die Werkzeugleiste zeigt die laufende Quelle („Abspielversion (LRV)“, „Abspielversion (PC)“, „Original“, „Original (volle Qualität)“) und bietet die anderen an; ein Wechsel setzt an derselben Stelle fort. Unbrauchbare `playback`-Einträge (ohne `projection`, `layout: two_tracks`, unbekannte `source`, ohne ID) werden übergangen. Mediathek: bei `source: "generated"` ist die Abspiel-ID das Feld `id` des Eintrags (`mediaId` = Original). Der Service Worker streamt `/media/{id}/playback/{pid}` und `/files/nodes/{id}/playback/{pid}` (nur UUIDs, nur Streaming, kein Download). Workspaces: `POST …/nodes/{id}/download` mit `{ "playbackId" }` nur für UUIDs.
- **Original (volle Qualität)** wird nur für MP4-Container (`mp4`, `m4v`, `mov`, `insv`, `lrv`) angeboten, wenn `<video>` das Original nicht kann (`two_tracks` bzw. Codec) und `VideoDecoder.isConfigSupported` für jede Spur mit einer allgemeinen Konfiguration aus `videoCodec` und Größe (`two_tracks`: halbe Breite je Spur; ohne `videoCodec` HEVC oder H.264) zustimmt; nach dem Lesen des Index (`moov`, höchstens 64 MB) prüft der Player die genaue Konfiguration (Codec und `avcC`/`hvcC` aus der Datei) – scheitert sie, geht es mit der Abspielversion weiter (Hinweis). Ohne jede andere Quelle startet es von selbst. Spur 0 = vordere Linse. Lesen per Range (angemeldet `apiFetch` mit Bearer-Header auf `/media/{id}/original` bzw. `/files/nodes/{id}/content?version=`, Workspaces über die signierte Adresse, die nach 8 min bzw. nach `403`/`404` einmal neu geholt wird – jede neue Adresse zählt wie bisher als `download` in der Aktivität), höchstens 64 MB gelesen und noch nicht dekodiert (bis 128 MB, wenn eine Videospur sonst verhungert), je Spur höchstens 3 fertige Bilder. Spulen springt zum vorherigen Keyframe (frühester beider Spuren). Ton: erste AAC- bzw. Opus-Spur (Stereo), Uhr = `AudioContext`; ohne Ton bzw. solange der Browser ihn blockiert läuft das Bild nach der Systemuhr (Ton-Knopf startet ihn). Edit-Listen (`edts`) werden nicht ausgewertet. mp4box.js 2.4.1 liegt unter `web/vendor/mp4box/` (BSD-3-Clause, Herkunft in `HERKUNFT.txt`) und wird erst bei Bedarf geladen; nginx liefert `/vendor/` wie `/js/` aus (kein `eval`, keine Worker – CSP unverändert).
- **Darstellungen**: Menü in der Werkzeugleiste (Taste P wechselt zwischen 360° und Little Planet); die Wahl gilt für alle 360°-Fotos und -Videos und steht in `localStorage` unter `polder.panoDisplay`. „Rohansicht“ zeigt die geladene Quelle wie gespeichert (Fotos, die nur über die große Vorschau angezeigt werden, also das schon umgerechnete Panorama; `two_tracks`: hintere Linse links, vordere rechts). In Rohansicht/Flach wird nicht gedreht oder gezoomt.

### Urhebernennung und Nutzungsrechte bei Link-Uploads
Je Link einstellbar (Verwaltung), angezeigt auf der öffentlichen Upload-Seite **nur bei `canUpload`**:
- `attributionEnabled` (bool, Standard `false`): Die Upload-Seite zeigt „Veröffentlichung nur mit Urhebernennung“ (Ankreuzfeld) und die Felder **Instagram**, **TikTok**, **Weitere Plattform** (Benutzernamen bzw. Name, jeweils optional; führendes `@` wird entfernt). Ist das Ankreuzfeld gesetzt, muss mindestens Name oder ein Benutzername angegeben sein.
- `usageRights` (`{ "enabled": bool, "text": "…" }`, Standard aus): Ist es an, muss der Hochladende vor dem Upload ein Pflicht-Ankreuzfeld mit diesem Text bestätigen; ohne Bestätigung lehnt der Server den Upload ab. `text` 20…4000 Zeichen, ohne HTML (Klartext, Zeilenumbrüche erlaubt). Vorgabetext (Web/App füllen ihn beim Einschalten vor, der Eigentümer kann ihn ändern):
  „Ich bestätige, dass ich die hochgeladenen Inhalte selbst erstellt habe oder zur Weitergabe berechtigt bin. Ich räume <Anzeigename des Eigentümers> unentgeltlich ein einfaches, zeitlich und räumlich unbeschränktes Recht ein, die Inhalte für eigene Kanäle und Veröffentlichungen zu nutzen, insbesondere zu veröffentlichen, zu vervielfältigen und für die Veröffentlichung zu bearbeiten (z. B. Zuschnitt, Farbkorrektur, Kürzung). Abgebildete Personen sind mit der Veröffentlichung einverstanden.“
- Validierung Benutzernamen: Instagram `^[A-Za-z0-9._]{1,30}$`, TikTok `^[A-Za-z0-9._]{2,24}$`, `other` (weitere Plattform) 1…50 Zeichen ohne Steuerzeichen und ohne Leerzeichen am Rand (`422`, Feld `attribution.instagram` usw.).

`WorkspaceLink` erhält `"attributionEnabled": bool, "usageRights": { "enabled": bool, "text": "…|null" }`; `POST /workspaces/{id}/links` und `PATCH /workspace-links/{id}` nehmen beide Felder an (Änderung des Textes gilt nur für künftige Uploads).
`GET /public/workspace` liefert zusätzlich (bei `canUpload`, nach Entsperren): `"attributionEnabled": bool, "usageRights": { "enabled": bool, "text": "…|null", "textId": "sha256-hex|null" }`.
`POST /public/workspace/uploads` nimmt zusätzlich:
```json
"attribution": { "creditRequired": true, "instagram": "max.mtb", "tiktok": null, "other": "Max" } | null,   // nur wenn attributionEnabled, sonst ignoriert
"usageRightsAccepted": "sha256-hex|null"                                                                     // = textId des bestätigten Textes
```
Ist `usageRights.enabled` und passt `usageRightsAccepted` nicht zum aktuellen `textId` → `422 validation_failed` (Feld `usageRightsAccepted`; Text geändert → Seite neu laden). Die Angaben gelten je Datei (Web schickt dieselben Angaben für alle Dateien einer Auswahl).

**Nachweis beim Eigentümer:** Je so hochgeladener Datei speichert der Server dauerhaft (solange die Datei existiert, unabhängig von der 90-Tage-Aktivität): Zeitpunkt, Link (ID + Bezeichnung), `uploaderName`, `attribution`, Volltext + `textId` des bestätigten Nutzungsrechts. Abruf:
- `FileNode` erhält für den Eigentümer und Mitglieder `"workspaceUpload": { "at", "workspaceId", "linkLabel", "uploaderName", "attribution": {…}|null, "usageRights": { "accepted": bool, "textId": "…|null" } } | null`.
- `GET /files/nodes/{id}/workspace-upload` → wie oben plus `usageRights.text` (Volltext) – auch für Dateien im Papierkorb (nur Eigentümer).
- Aktivität (`GET /workspaces/{id}/activity`) zeigt bei `upload` zusätzlich `attribution` und `usageRightsAccepted: bool`.
- `GET /workspaces/{id}/uploads.csv` → CSV (UTF-8 mit BOM, `;`-getrennt) aller noch vorhandenen Link-Uploads des Workspaces: Zeitpunkt, Pfad, Dateiname, Größe, Link, Name, Urhebernennung (ja/nein), Instagram, TikTok, Weitere Plattform, Nutzungsrecht bestätigt (ja/nein), Text-ID.
Keine IP-Adressen. Beim endgültigen Löschen der Datei werden die Angaben mit gelöscht.

**Angaben im ZIP:** Jeder ZIP-Download, der mindestens eine Datei mit `workspaceUpload` enthält, bekommt auf oberster Ebene zusätzlich `Urheber und Nutzungsrechte.csv` (Spalten wie `uploads.csv`, Pfad relativ zum ZIP, nur Dateien in diesem ZIP) und, falls Nutzungsrechte bestätigt wurden, `Nutzungsrechte.txt` (je `textId` der Volltext). Gilt für `GET /files/nodes/{id}/zip`, `POST /files/zip` **und** ZIPs über Workspace-Ansehen-Links (`canView`). Namenskonflikt mit einer echten Datei → „… (2).csv“. Die beiden Dateien zählen nicht zu `ZIP_MAX_ENTRIES`-Grenzfällen und stehen in der vorab berechneten `Content-Length`.
Ansehen-Links liefern in `children` je Datei zusätzlich `"attribution": { "creditRequired", "uploaderName", "instagram", "tiktok", "other" } | null` (ohne Nutzungsrechtstext), damit Betrachter die Urhebernennung sehen (Web zeigt sie im Viewer/Details).

Festlegungen der Umsetzung (Server, Migration `0020_workspace_consent.sql`):
- **Text**: Zeilenenden werden zu LF, NFC, Leerraum am Rand entfernt; erlaubt sind Zeilenumbrüche und Tabulatoren, keine anderen Steuerzeichen, kein HTML (`<` vor Buchstabe, `/`, `!`, `?` → `422`). `textId` = SHA-256 (hex, klein) über den so gespeicherten UTF-8-Text; `usageRightsAccepted` wird ohne Groß-/Kleinschreibung verglichen. `usageRights` im PATCH: `enabled` und `text` einzeln änderbar; Ausschalten behält den Text (`text: null` entfernt ihn, nur wenn aus). Eingeschaltet ohne Text → `422` (`usageRights.text`).
- **Öffentliche Info**: `attributionEnabled`/`usageRights` stehen nach dem Entsperren immer in der Antwort; ohne `canUpload` sind sie aus (`false` bzw. `{enabled:false,text:null,textId:null}`).
- **Benutzernamen**: Leerraum am Rand und ein führendes `@` werden entfernt (statt `422`), leer = nicht angegeben. `attribution` wird nur gespeichert, wenn `creditRequired` gesetzt oder ein Benutzername angegeben ist (sonst `null`). Fehlt beides trotz `creditRequired` → `422` (`attribution.creditRequired`).
- **Nachweis**: Der bestätigte Volltext wird schon beim Anlegen des Uploads (`POST …/uploads`) gespeichert; ein Fortsetzen übernimmt die Angaben der letzten Anfrage. `workspaceUpload` enthält zusätzlich `linkId`. Der Nachweis bleibt beim Löschen des Workspace/Links erhalten (nur `workspaceId`/`linkId`/`linkLabel` als Werte) und verschwindet erst mit dem endgültigen Löschen der Datei. `GET /files/nodes/{id}/workspace-upload` ohne Nachweis → `404`; Agent-Token → `403`.
- **CSV**: Zeitpunkt ISO 8601 UTC, „Pfad“ = Ordner der Datei (in `uploads.csv` ab der eigenen Wurzel, z. B. `/Workspaces/Fotos/Tour`; im ZIP relativ zum ZIP ohne führenden `/`), „Größe“ in Byte, „ja“/„nein“, alle Zellen in `"…"`, Zeilenende CRLF. Zellen, die mit `=`, `+`, `-`, `@`, Tab oder CR beginnen, bekommen ein `'` vorangestellt. `uploads.csv` enthält keine Dateien im Papierkorb, älteste zuerst. `Nutzungsrechte.txt`: je Text „Text-ID: <hex>“, Leerzeile, Volltext (UTF-8 mit BOM, CRLF). Beilagen stehen am Ende des ZIPs.
- **Aktivität**: `attribution` und `usageRightsAccepted` nur bei `upload`-Einträgen (bei anderen fehlen die Felder).

Umsetzung (Android): `GET /files/nodes/{id}/workspace-upload` wird als nacktes Objekt (wie `FileNode.workspaceUpload`, ohne Hülle) gelesen. `PATCH /workspace-links/{id}` schickt je Änderung nur `attributionEnabled` bzw. `usageRights`; eingeschaltet immer mit `text`, beim Ausschalten `{ "enabled": false }` mit dem bisherigen Text, falls vorhanden – nie `"text": null` (der Text bleibt so gespeichert und wird beim Wiedereinschalten vorgeschlagen). Der Text wird vor dem Senden getrimmt, Zeilenenden werden zu `\n`; als HTML gilt `<` direkt vor einem Buchstaben, `/` oder `!`. Ohne Anzeigenamen setzt der Vorgabetext die E-Mail-Adresse des Kontos ein (ohne beides „dem Inhaber dieses Links“). Profil-Links: Instagram `https://www.instagram.com/<name>/`, TikTok `https://www.tiktok.com/@<name>` – nur für Namen, die den Regeln oben entsprechen; Weitere Plattform ohne Link. Datei-Details: ⋮ → „Details“ in der Dateiliste.

Umsetzung (Kennzeichnung, Web und Android): Dateien mit `creditRequired` (angemeldet aus `workspaceUpload.attribution`, auf der Ansehen-Link-Seite aus `children[].attribution`) tragen in Liste und Raster ein deutliches Kennzeichen „© Nennung: <erster Benutzername, sonst Name>“ (Tooltip bzw. Screenreader mit allen Angaben); Angaben ohne Pflicht erscheinen dezent als „von <Name>“ (nur in der Liste). Die Schnellwahl „Nur mit Urhebernennung“ filtert clientseitig und zeigt nur Dateien (Ordner ausgeblendet, Unterordner werden nicht durchsucht); Web filtert die geladenen Seiten und bietet „Alle laden“, solange `nextCursor` gesetzt ist (Android lädt Ordner ohnehin vollständig). Die Einzelansicht zeigt eine Leiste „Veröffentlichung nur mit Urhebernennung: …“ mit Profil-Links (Regeln wie oben) und „Credit kopieren“ im Format `📷 @max.mtb (Instagram) · @max (TikTok) · Max (Weitere Plattform)` – nur angegebene Benutzernamen, ohne Benutzernamen der Name. Web verlinkt Instagram wie die App (`https://www.instagram.com/<name>/`). Keine Server-Änderung.

### Vorschauen für Dateien (Dateien-Bereich und Workspaces)
Für Dateien in „Dateien“ erzeugt der **Server** Vorschauen (wie bei Medien, gleiche Werkzeuge und Sandbox): Bilder (JPEG, PNG, WebP, GIF, HEIC/HEIF, AVIF, TIFF, BMP), **RAW** (DNG, CR2, CR3, NEF, ARW, RAF, ORF, RW2, PEF, SRW, …, über eingebettete Vorschau bzw. dcraw_emu), **Videos** (Standbild) und **360°** (Insta360 `.insv`/`.insp`/`.lrv`, GPano, Spherical Video – Erkennung wie bei Medien; Vorschauen von Dual-Fisheye equirektangular umgerechnet). Andere Dateien bekommen keine Vorschau.
- `FileNode` (nur Dateien) erhält `"preview": { "thumb": bool, "large": bool, "width": int|null, "height": int|null, "durationMs": int|null, "projection": "equirectangular|dual_fisheye|null", "projectionParams": {…}|null, "videoCodec": "…"|null } | null` (`null` = keine Vorschau vorgesehen bzw. Typ ohne Vorschau). Felder wie bei Medien (Abschnitt „360°-Aufnahmen“). `thumb`/`large` = `false`, solange die Erzeugung aussteht.
- `GET /files/nodes/{id}/preview/{thumb|large}?version={versionId}` → WebP (`thumb` ≈ 320 px, `large` ≈ 2048 px; bei Videos ein Standbild), `Cache-Control: private, max-age=31536000, immutable`, `ETag`; `404`, wenn (noch) keine. Gleiche Zugriffsregeln wie `/files/nodes/{id}` (Eigentümer/Mitglieder). Ohne `version` die aktuelle.
- Wiedergabe von Videos und 360°-Videos: über den Inhalt (`/files/nodes/{id}/content` mit Range bzw. bei Workspaces die signierte URL mit `?inline=1`); Clients rendern 360° selbst (wie bei Medien, keine Umwandlung durch den Server). RAW/HEIC zeigen Clients über `large` an.
- Erzeugung: nach dem Hochladen/Import einer Datei bzw. neuen Version im Hintergrund (Warteschlange mit niedriger Priorität, nie vor Medien-Jobs, gedrosselt); bestehende Dateien werden schrittweise nachgezogen (`FILE_PREVIEW_BACKFILL_PER_HOUR`, Standard 600; neueste zuerst). Sehr große Dateien (Direktmodus) nur aus Teilen wie bei Medien; gelingt das nicht, bleibt die Vorschau aus.
- Änderungen von `preview` erscheinen in `/files/changes`.
- **Workspaces**: `GET /public/workspace/folders/{id}/children` liefert je Datei zusätzlich `"preview"` (gleiche Struktur, ohne `videoCodec`); `GET /public/workspace/nodes/{id}/thumb` und neu `GET /public/workspace/nodes/{id}/large` liefern die Vorschauen (nur `canView`, gleiche Teilbaum-Prüfung, Header-Token/Sitzung wie die übrigen Endpunkte; `Cache-Control: private, max-age=86400`). Die Festlegung „thumb immer 404“ entfällt.
- Umsetzung (Web): Vorschaubilder werden nur für `preview.thumb = true` und nur für sichtbare Einträge geholt (Dateien mit `?version=`, gedrosselt wie die Mediathek; Workspaces höchstens 60/min + 12 auf einmal, nach `429` Pause). Die Einzelansicht zeigt Bilder über `large` (RAW/HEIC/TIFF nur so), das Original nur bei vom Browser darstellbaren Formaten (Typ aus der Endung) – ohne `large` oder auf Wunsch. Die `large`-Vorschau eines `dual_fisheye`-Fotos gilt als equirektangular mit bereits angewandter Drehung (wie die Server-Umrechnung mit v360). Videos aus „Dateien“ streamt der Service Worker (`/_sw/stream/…` → `GET /files/nodes/{id}/content`, Range); bei Workspaces holt die Ansicht nach Ablauf der signierten URL (10 min) beim Spulen eine neue.
- Umsetzung (Android): Vorschauen und Inhalt werden immer mit `?version={versionId}` abgerufen (eindeutiger Cache-Schlüssel je Version). Ein Bild ohne fertiges `large` lädt die App bis 40 MB direkt über `/content`, wenn Android es selbst dekodiert (JPEG, PNG, WebP, GIF, BMP – nicht HEIC/RAW); 360°-Fotos zeigt sie für die Rundumsicht aus dem Original (JPEG bis 120 MB, `projection` wie angegeben), sonst aus `large` (bei `dual_fisheye` dann als equirektangular ohne Parameter). Dateien mit `preview: null` (bzw. ohne anzeigbare Quelle) öffnet sie wie bisher mit einer anderen App.

Festlegungen der Server-Umsetzung (Vorschauen für Dateien):
- **Typ** nach Dateiendung (Formate wie bei Medien inkl. RAW-Liste und `.insv`/`.insp`/`.lrv`), ohne bekannte Endung nach `mimeType` (`image/*`, `video/*`, nie `image/svg+xml`); leere Dateien nie. Umbenennen in einen passenden Typ plant die Vorschau ein.
- **`preview: null`** auch, wenn die Erzeugung endgültig gescheitert ist (Datei nicht darstellbar, z. B. defekt, MP4-Index mitten in einer sehr großen Datei) – es kommt dann keine mehr. `thumb`/`large` = `false` heißt nur noch „steht aus“.
- **`large`** gibt es für alle Typen mit Vorschau (nicht nur RAW/HEIC); kleinere Bilder werden nicht vergrößert (`large` kann also kleiner als 2048 px sein). `thumb` entsteht aus `large`. Videos: Standbild bei Sekunde 1 (kürzer als 2 s: erstes Bild).
- **`width`/`height`/`durationMs`/`videoCodec`/`projection…`**: Angaben des Originals wie bei Medien (Maße nach EXIF-Drehung; `projectionParams` ohne Roh-Kalibrierung), `null`, wenn nicht lesbar; bis zur Erzeugung `null`. 360°-Erkennung nur automatisch (kein PATCH für Dateien).
- **Inhalt statt Knoten:** Die Vorschau gehört zum Inhalt; gleiche Inhalte (Deduplizierung) teilen sie, auch über Knoten und Versionen. `?version=` liefert die Vorschau einer alten Version, sofern sie je erzeugt wurde (nachgezogen werden nur aktuelle Versionen). Ordner → `404`.
- **Caching:** `ETag` = ID des Vorschaubildes. Ohne `version` ändert sich die Antwort mit einer neuen Version – für dauerhaftes Caching (`immutable`) hängen Clients `?version=<versionId>` an. `If-None-Match` mit dem ETag → `304` (auch für die Workspace-Endpunkte; der Server liest dafür das Bild nicht, also auch kein `503`, wenn die Box gerade fehlt). Serverseitig kommen die Bilder aus einem lokalen Zwischenspeicher, nicht je Bild von der Box (`docs/BETRIEB.md` 14.2).
- **Papierkorb:** Die Vorschau bleibt (nur für den Eigentümer abrufbar, wie der Inhalt); endgültiges Löschen und das Aufräumen alter Versionen entfernen sie mit dem Inhalt.
- **`/files/changes`:** Änderung, sobald eine Vorschau fertig oder endgültig gescheitert ist (für alle Knoten, deren aktuelle Version den Inhalt hat).
- **Reihenfolge:** Uploads, Sync, Workspace-Link-Uploads und Direktmodus sofort (nach allen Medien-Jobs); Importe (Google Drive/Takeout) und der Bestand gedrosselt (`FILE_PREVIEW_BACKFILL_PER_HOUR`), neueste zuerst.
- **Workspaces:** `preview` steht bei allen Einträgen (`null` für Ordner). `thumb`/`large` für Ordner, `root` und Knoten außerhalb des Teilbaums bzw. im Papierkorb → `404`; ohne `canView` → `403` (vor der Knotenprüfung). In nginx laufen sie in der Zone `polder_workspace_upload` (eine Ordneransicht lädt viele Bilder auf einmal).

### Festlegungen der Server-Umsetzung (ergänzen den Vertrag oben)
- **Nur-Hochladen-Links erfahren keine Namen**: `POST /public/workspace/uploads/{id}/complete` liefert bei Links **ohne** `canView` den angefragten Namen (z. B. `"Foto.jpg"`, auch wenn als „Foto (2).jpg“ gespeichert), nur mit `canView` den tatsächlichen – sonst verriete „(2)“ eine vorhandene Datei.
- **Namen und Pfade**: `name` wie bei Dateien (NFC, keine `/`, `\`, Steuerzeichen, nicht `.`/`..`, ≤ 255 Byte) → sonst `422`. In `relativePath` gilt `\` wie `/`; leere Teile werden übersprungen, `.`/`..` → `422`. Ist ein Pfadteil im Ziel schon als **Datei** belegt, wird der Ordner „Name (2)“ (bzw. der nächste freie oder vorhandene „Name (n)“-Ordner) verwendet. Ordner aus Link-Uploads haben `origin: "workspace"`. `size` 0 ist erlaubt (dann `sha256` der leeren Datei, kein `PATCH` nötig).
- **Tagesgrenzen** gelten für die letzten 24 Stunden (gleitend) je Link; offene Uploads des Links zählen mit (Fortsetzen desselben Uploads nicht doppelt). `429` mit `Retry-After: 3600`.
- **Entsperren** eines Links ohne Passwortschutz → `409 conflict`. Fehlende/abgelaufene Sitzung → `401` mit `"passwordRequired": true` im `error`-Objekt. Fehlversuche werden je Link und HMAC der IP gezählt (die IP selbst wird nie gespeichert); die Aktivität enthält sie als `unlock_failed` mit `name: null`.
- **Signierte URL**: `/api/v1/public/workspace/dl/<104 Zeichen base64url>` (Link-ID, Knoten-ID, Ablauf, Passwortstand, HMAC-SHA-256 mit einem aus dem Hauptschlüssel abgeleiteten Schlüssel). Beim Abruf werden Link (aktiv, `canView`, gleicher Passwortstand) und Knoten (im Teilbaum, nicht im Papierkorb) erneut geprüft, sonst `404`. `?inline=1` wirkt bei `image/*` (außer SVG), `video/*` und `application/pdf`; für PDF lautet die CSP `default-src 'none'; object-src 'self'; frame-ancestors 'none'` (Browser-PDF-Ansicht), sonst `default-src 'none'; sandbox`. In nginx laufen signierte Downloads (Range-Anfragen beim Abspielen) wie die Upload-Stücke in der Zone `polder_workspace_upload`; die Signatur erscheint nicht im Access-Log.
- **Vorschau** `GET /public/workspace/nodes/{id}/thumb`: ~~immer `404`~~ – ersetzt durch „Vorschauen für Dateien“ oben.
- **Aktivität**: `download`/`zip` wird beim Ausstellen der URL erfasst; derselbe Name über denselben Link höchstens einmal je 10 min. `GET /workspaces/{id}/activity?limit=` 1…500.
- **Verwaltung**: `name`/`label` werden am Rand von Leerraum befreit; für den Ordner `/Workspaces/<name>` werden `/` und `\` durch `-` ersetzt. `password` 8…200 Zeichen (beliebig außer NUL). `PATCH /workspace-links/{id}` auf einen widerrufenen Link → `409 conflict`. `activeLinks` und die Grenze von 50 zählen nicht widerrufene, nicht abgelaufene Links. `url` ist `null`, falls das Token nicht mehr entschlüsselt werden kann (alter Hauptschlüssel nach `key:rotate` entfernt, bevor die Links umgeschlüsselt waren – `key:rotate` schlüsselt sie mit um).
- **Push**: der erste Link-Upload wird sofort gemeldet, weitere innerhalb von 10 min gesammelt am Ende des Fensters (siehe „Push-Nachrichten“).

## Geräte und Backups

Konzept: `docs/KONZEPT-DATEIEN-BACKUP.md` Abschnitt 5.

### Device
```json
{
  "id": "uuid", "type": "agent",               // agent (PC/Server mit polder-agent) | app (Handy/Browser = Sitzung)
  "name": "Arbeits-PC", "platform": "windows", // windows | macos | linux | android | web
  "kind": "desktop",                           // desktop | server | phone | browser
  "hostname": "DESKTOP-1", "osVersion": "Windows 11 24H2", "agentVersion": "1.0.0",
  "online": true, "lastSeenAt": "…",
  "status": { "state": "idle", "progress": null, "message": null },   // idle | backing_up | syncing | restoring | error
  "backup": { "repoId": "uuid", "lastSuccessAt": "…", "lastRunStatus": "success", "nextDueAt": "…",
              "sizeBytes": 123, "snapshotCount": 40, "overdue": false } | null,
  "settings": Settings, "settingsVersion": 3,  // nur type=agent
  "sessionId": "uuid", "createdAt": "…",
  "revokedAt": null                            // nur type=agent: gesetzt = entfernt, Backups bestehen noch
}
```
`Settings` siehe Konzept 5.3 (Feldnamen identisch).

Ergänzungen (Server, Paket C):
- `type: "app"` sind die aktiven Sitzungen ohne Agent (`id` = `sessionId`): `platform`/`kind` = `web`/`browser`, wenn `appVersion` mit `web-` beginnt, sonst `android`/`phone`; `osVersion` enthält das `deviceModel` der Sitzung, `agentVersion` die `appVersion`; `settings`/`settingsVersion`/`backup` sind `null`. `online`/`lastSeenAt` beruhen hier auf der letzten Nutzung der Sitzung, die höchstens stündlich gespeichert wird (bei Agents: Heartbeat jünger als 3 min).
- Entfernte Agents (`DELETE` ohne `deleteBackups`) erscheinen weiter mit `revokedAt`, solange ihr Repository besteht: Backups bleiben durchsuchbar und können mit `replacesDeviceId` übernommen werden. `backup.overdue` = länger als 2 × `intervalHours` ohne erfolgreichen Lauf (`success`/`warning`), nie bei pausierten oder entfernten Geräten; `nextDueAt` = letzter Erfolg + `intervalHours` (`null` ohne Erfolg); `backup` ist `null`, solange es kein Repository gibt.
- `backup.oldestSnapshotAt` = Zeit des ältesten Datei-Snapshots (ohne Datenbank-Dumps, `null` ohne Snapshot; „Versionen & Historie“).

### `GET /devices` → `{ "devices": [Device] }` (Agents + App-/Browser-Sitzungen des Nutzers)
### `GET /devices/{id}` → `Device`
### `PATCH /devices/{id}` `{ "name"?: "…", "settings"?: Settings (vollständig) }` → `Device` (`settingsVersion` +1; `422` mit `fields` bei ungültigen Werten)
  Prüfung streng: alle Felder Pflicht, unbekannte Felder → `422` (`fields` z. B. `settings.retention.dailyDays`, `settings.syncFolders.0.localPath`). Grenzen: `intervalHours` 1…168, `window` `null` oder `{from,to}` als `HH:MM` (verschieden), Limits 0…10000000, `scope` `computer|folders` (bei `folders` mindestens ein `includePaths`), Pfade absolut (`/…`, `C:\…`, `\\server\…`), höchstens 100 Pfade/200 Muster/50 Sync-Ordner, `excludePaths` (optional, Standard `[]`, absolute Ordnerpfade, die trotz `scope`/`includePaths` **nicht** gesichert werden – aus der Ordnerauswahl im Web, höchstens 500), `retention.keepWithinDays` 1…3650, `dailyDays`/`weeklyDays` 0…3650, `monthlyDays` 0…36500 (0 = Stufe aus), `syncFolders[]` `{id, localPath, remoteFolderId, paused}` mit eindeutigen `id`. Geräte mit `kind: server` haben keine Sync-Ordner (polder-agent schreibt beim Sync als root nach `localPath`): nicht leere `syncFolders` → `422` (`fields["settings.syncFolders"]`), auch mit Agent-Token; geliefert wird dort immer `[]`.
  Mit einem **Agent-Token** nur für das eigene Gerät und nur `settings.syncFolders` (übrige Felder werden ignoriert; die Desktop-Oberfläche legt Sync-Paare lokal an). `settings.syncFolders` ist dann Pflicht; anderes Gerät → `404`.
  Mit einer **Web-/App-Sitzung** lassen sich Sync-Ordner nur **pausieren oder entfernen**: jedes Paar in `settings.syncFolders` muss mit gleicher `id`, gleichem `localPath` und gleichem `remoteFolderId` schon gespeichert sein, sonst `422` (`fields["settings.syncFolders"]`: „Sync-Ordner werden am Gerät … angelegt“). Angelegt werden Paare nur am Gerät (Agent-Token); der Agent wendet ohnehin nur lokal freigegebene Paare an (`docs/KONZEPT-DATEIEN-BACKUP.md`, „Sicherheitsmodell Agent ↔ Cloud“).
  **Aufbewahrung verkürzen** (irgendein Wert in `settings.retention` kleiner als gespeichert) verlangt den Header `X-Backup-Unlock: lbu_…` (wie „Backups durchsuchen“), sonst `403 backup_locked` – nichts wird gespeichert; Web/App fragen dann das Backup-Passwort ab und senden erneut. Verlängern und alle anderen Felder gehen ohne.
  Hinweis: `includePaths` als UNC-Pfad (`\\server\…`) nimmt der Server an, der Agent sichert solche Pfade aber nicht (der Dienst würde sich als Computerkonto am fremden Rechner anmelden) – Warnung im Lauf.
### `DELETE /devices/{id}?deleteBackups=false` → `204` (Agent-Token widerrufen; mit `deleteBackups=true` wird das Repo nach 7 Tagen gelöscht)
  `deleteBackups=true` verlangt den Header `X-Backup-Unlock: lbu_…`, sonst `403 backup_locked` (eine gestohlene Sitzung allein kann keine Backups löschen). Nur entfernen (Token widerrufen, Backups bleiben) geht ohne – etwa sofort nach dem Verlust eines Laptops.
  Nur mit App-/Browser-Sitzung: mit einem **Agent-Token** → `403 forbidden` (Geräte sind „nur anhängen“; ebenso `POST /devices/{id}/commands`, `POST /devices/pair/approve`, `PUT /backup/password` und `POST /backup/password/change`).
  Bei `type: "app"` wird die Sitzung widerrufen (wie `DELETE /sessions/{id}`). Ab `deleteBackups=true` ist das Repository nicht mehr lesbar (auch nicht per restic) und das Gerät verschwindet aus der Liste.
### `POST /devices/{id}/commands` `{ "type": "backup_now|sync_now|cancel" }` → `202 { "id", "type" }`
  Nur aktive Agents. Ein gleicher, noch offener Befehl wird nicht verdoppelt; offene Befehle verfallen nach 24 h; `cancel` erledigt noch nicht zugestellte `backup_now`/`sync_now`.
### `GET /devices/{id}/runs?limit=50` → `{ "runs": [ { "id", "startedAt", "finishedAt", "status", "snapshotId", "summary", "error" } ] }`

### Kopplung
- `POST /devices/pair` (ohne Anmeldung, Rate-Limit) `{ "name", "platform", "kind", "hostname", "osVersion", "agentVersion", "installationId" }` → `201 { "pairingId", "code": "ABCD-2345", "pollToken", "expiresAt", "url": "https://polder.example.org/#/devices/pair?code=ABCD-2345" }`
- `POST /devices/pair/poll` (ohne Anmeldung) `{ "pairingId", "pollToken" }` → `200 { "state": "pending" }` | `200 { "state": "approved", "token": "lmc_…", "deviceId", "user": User }` (einmalig) | `410 { "state": "expired" }` (auch nach dem Abholen); unbekannte `pairingId` bzw. falsches `pollToken` → `404`. Nach der Bestätigung bleiben 15 min zum Abholen.
- `GET /devices/pair/{code}` (angemeldet) → `{ "name", "platform", "kind", "hostname", "expiresAt" }` (zur Anzeige vor dem Bestätigen)
- `POST /devices/pair/approve` (angemeldet) `{ "code": "ABCD-2345", "replacesDeviceId"?: "uuid" }` → `Device` (`replacesDeviceId`: Repo des alten Geräts übernehmen, altes Gerät wird widerrufen). Ist das Backup-Passwort festgelegt, verlangt das Bestätigen den Header `X-Backup-Unlock: lbu_…`, sonst `403 backup_locked` (das neue Gerät bekommt das Passwort über `/agent/config` und darf die Backups der PCs lesen – eine gestohlene Sitzung allein soll das nicht können). Web/App fragen dann das Backup-Passwort ab und senden erneut.
  Code ohne Groß-/Kleinschreibung, Bindestrich optional. `replacesDeviceId` darf auch ein entferntes Gerät mit noch bestehendem Repository sein; Aufbewahrung, Takt und Bandbreite werden übernommen. Ohne `replacesDeviceId` wird ein aktives Gerät mit gleicher `installationId` weiterverwendet (erneutes Koppeln nach Neuinstallation, die alte Agent-Sitzung endet beim Abholen des neuen Tokens).
- Rate-Limit (nginx): `POST /devices/pair` 10/min je IP.

### Agent (Bearer = Agent-Token)
- Außerhalb von `/agent/*` gilt ein Agent-Token nur für das, was polder-agent braucht: `GET /me`, `POST /auth/logout`, `GET /devices`, `GET /devices/{id}`, `PATCH /devices/{eigenes}` (nur `syncFolders`) und die Datei-Synchronisation (`/files/folders…`, `/files/nodes/{id}` lesen/ändern/Papierkorb/wiederherstellen/`content`/`versions`, `/files/resolve`, `/files/changes`, `POST /files/uploads` mit `/uploads/{id}`). Alles andere – Fotos, Sitzungen, Freigaben, endgültiges Löschen, ZIP, Backups durchsuchen und `POST /backup/unlock`, Datenbanken, Dashboard, Admin – → `403 forbidden`.
- `GET /agent/config` (zusätzlich `"allowed"` und `"limits"`, siehe [Rechte, Rollen und Limits](#rechte-rollen-und-limits)) → `{ "device": Device, "settings": Settings, "settingsVersion": 3, "secretVersion": 1, "repo": { "id", "url": "https://polder.example.org/restic/<repoId>/", "username": "<deviceId>", "initialized": bool } | null, "resticPassword": "…" | null, "defaults": { "excludes": { "windows": [...], "macos": [...], "linux": [...] } } }` (`resticPassword = null`: Nutzer hat noch kein Backup-Passwort festgelegt → Agent wartet und zeigt den Hinweis)
- `secretVersion`: Version des Backup-Passworts, das der Agent verwenden soll (`0` = keins festgelegt). Ändert sie sich (Heartbeat), lädt der Agent `/agent/config` neu. Während eines Passwortwechsels bekommt ein Agent das neue Passwort, sobald sein Repository den neuen Schlüssel hat – bzw. sofort, wenn sein Repository noch nicht initialisiert ist (neue Repositories entstehen gleich mit dem neuen Passwort).
- `POST /agent/repo` → `Repo` (legt das Repo des Geräts an, falls nicht vorhanden; Verzeichnis auf der Box mit dem meisten Platz) – immer `200`; `503 storage_unavailable`, wenn keine Box erreichbar ist
- `POST /agent/repo/initialized` → `204` (nach erfolgreichem `restic init`)
- `POST /agent/heartbeat` `{ "status": { "state", "progress": { "percent", "filesDone", "totalFiles", "bytesDone", "totalBytes", "currentFile", "etaSeconds" }|null, "message" }, "agentVersion", "osVersion" }` → `{ "settingsVersion": 3, "secretVersion": 1, "commands": [ { "id", "type" } ], "serverTime": "…" }` (`state` ∈ `idle|backing_up|syncing|restoring|error`, Pflicht; `percent` 0…100, Zähler ≥ 0, `message` ≤ 500 Zeichen; Befehle bleiben bis `done` in der Liste)
- Heartbeat zusätzlich (optional): `"deviceKind": "desktop|server"` – die lokal festgelegte Geräteart des Agents (anderer Wert → `422`). Übernommen wird nur `server` bei einem Gerät der Art `desktop` (die einschränkende Richtung: keine Sync-Ordner, kein Lesen der Backups anderer PCs): `kind` wird `server`, die bisher wirksamen Einstellungen werden gespeichert (keine Voreinstellung ändert sich mit der Geräteart), `syncFolders` wird leer, `settingsVersion` steigt. `desktop` bei einem Server ändert nichts – ein PC darf die Backups anderer PCs lesen, das schaltet ein Agent-Token allein nicht frei; dafür das Gerät neu koppeln (`polder-agent pair --force --kind desktop`: gleiche Installation → dasselbe Gerät, `kind` aus der Kopplung, Bestätigung mit Freischaltung).
- Heartbeat-Antwort zusätzlich: `"nextHeartbeatSeconds": 20` (Agent richtet sich danach, Grenzen 1…300; im Ruhezustand 20, solange eine Ordnerauswahl offen ist 1) und `"browseRequests": [ { "id", "path" } ]` (offene Anfragen der Ordnerauswahl, siehe unten).
- `POST /agent/browse/{id}` `{ "entries": [BrowseEntry], "error": null|"…" }` → `204` (Antwort auf eine Ordnerauswahl-Anfrage; höchstens 5000 Einträge, sonst gekürzt mit `"truncated": true`)
  Festlegungen (Server/Agent): Der Agent darf `"truncated": true` selbst senden (mehr Ordner, als er liefert); mehr als 5000 Einträge kürzt der Server und setzt `truncated`. Body höchstens 2 MB (sonst `413`). Prüfung streng (`422` mit `fields`, z. B. `entries.3.name`): `name` 1…255 Zeichen ohne Steuerzeichen, `path` absolut wie in den Einstellungen, `type`/`excludeReason` aus den Listen, `hasChildren`/`defaultExcluded` bool, keine weiteren Felder; `excludeReason` wird ohne `defaultExcluded` zu `null`, mit `defaultExcluded` ohne Grund zu `"other"`; `error` ≤ 1000 Zeichen (gesetzt → `state: "error"`). Unbekannte, fremde (anderes Gerät) oder verfallene Anfrage → `404`; schon beantwortete → `204` ohne Änderung (Wiederholung nach Verbindungsabbruch). `browseRequests` enthält alle offenen, nicht verfallenen Anfragen bis zur Antwort (der Agent beantwortet doppelt gelieferte nur einmal). `nextHeartbeatSeconds` ist `1`, solange eine Anfrage des Geräts jünger als 2 min ist (auch schon beantwortet – der nächste Klick folgt meist gleich), sonst `20`.
  Ordnerauswahl im Web: `POST /devices/{id}/browse` und `GET …/browse/{requestId}` nur mit App-/Browser-Sitzung (Agent-Token → `403 forbidden`), nur eigene, nicht entfernte Agent-Geräte (sonst `404`); `path` fehlt/`null` = `""`; ungültiger Pfad → `422` (`fields.path`). Online = Heartbeat jünger als 3 min. Offen = `pending` und nicht verfallen; `429` mit `Retry-After: 5`. `expired`: `entries` leer, `error` mit Hinweistext. Nach 10 min (ab Antwort bzw. Anlegen) → `404`; gelöscht stündlich von `maintenance.cleanup`.
  `excludePaths` fehlt im `PATCH /devices/{id}` (ältere Clients) → der gespeicherte Stand bleibt (nicht `[]`); Doppelte werden wie bei `includePaths` entfernt.
- `POST /agent/commands/{id}/done` → `204`
- `POST /agent/runs` `{ "kind": "backup" }` → `201 { "id" }` · `PATCH /agent/runs/{id}` `{ "status", "snapshotId"?, "summary"?, "error"? }` → `204`
  Ein neuer Lauf beendet einen noch „laufenden“ älteren desselben Geräts (`error`). `status` ∈ `running|success|warning|error|cancelled`, `snapshotId` 64 Hex, `summary` Objekt (≤ 64 KB, restic-Zusammenfassung), `error` ≤ 4000 Zeichen. Abgeschlossene Läufe: dieselbe Meldung erneut → `204`, eine andere → `409 conflict`. Nach Abschluss liest der Server die Snapshots neu (`backup.refresh`).
- Für restic: HTTP Basic mit Benutzer = Geräte-ID, Passwort = Agent-Token (`RESTIC_REST_USERNAME`/`RESTIC_REST_PASSWORD`). Schreiben nur ins eigene Repo; Lesen im eigenen Repo und – nur von PC zu PC (`kind: desktop`) – in den Repos der anderen PCs des Nutzers (Wiederherstellen vom alten PC). Server lesen keine fremden Repos, und Server-Repos liest nur der Server selbst (gestohlenes Agent-Token: keine Backups bzw. Datenbank-Dumps anderer Server); ein neuer Server übernimmt das Repo des alten über `replacesDeviceId`. Für andere Repos holt der Agent die URL über `GET /devices/{id}` (`backup.repoId`) und baut `https://…/restic/<repoId>/`.
  Erlaubt sind genau die Pfade des restic-REST-Protokolls (`/restic/<repoId>/`, `config`, `<typ>/`, `<typ>/<64 hex>`, `?create=true` nur beim Anlegen); `DELETE` nur auf `locks/…` des eigenen Repos. Abgelehnt: `401` (Anmeldung) bzw. `403` (Recht), ohne Details. Die Prüfung macht nginx per `auth_request` gegen die interne Route `/internal/restic-auth` (nicht öffentlich).

### Erste Sicherung erst nach Bestätigung
Neu gekoppelte Server (`kind: server`) sichern erst, wenn der Nutzer ihre Backup-Einstellungen einmal bestätigt hat – sonst liefe sofort ein vollständiges erstes Backup mit Standardeinstellungen (ganzer Server, kein Zeitfenster) mitten im Kundenverkehr. PCs (`kind: desktop`) gelten beim Koppeln als bestätigt und sichern wie bisher sofort (Desktop-Nutzer erwarten den Schutz gleich; die Logik ist für alle Geräte dieselbe, nur der Anfangswert hängt von der Geräteart ab). Handys/Browser (`type: app`) sind nicht betroffen.

- `Device` zusätzlich (nur `type: agent`): `"backupConfirmedAt": "…" | null` – `null` = Einrichtung offen. Fehlt das Feld (älterer Server), gilt das Gerät als bestätigt.
- Bestätigt wird durch
  - `POST /devices/{id}/confirm-backup` → `Device` („Einstellungen passen – Sicherung aktivieren“). Nur App-/Browser-Sitzung (Agent-Token → `403 forbidden`), nur eigene, nicht entfernte Agents (sonst `404`); schon bestätigt → `200` unverändert.
  - `PATCH /devices/{id}` mit `settings` (Web-/App-Sitzung): Speichern bestätigt, außer mit dem optionalen Feld `"confirmBackup": false` (bool, sonst `422`). Das Web sendet immer `false` – Zwischenstände (z. B. erst die Datenbank-Auswahl, dann die Ausschlüsse) sollen noch keine Sicherung starten; dort bestätigen nur die Knöpfe. `false` nimmt eine Bestätigung nie zurück; `name` allein bestätigt nicht.
  - `POST /devices/{id}/commands` `{ "type": "backup_now" }` („Jetzt sichern“, auch „Erste Sicherung jetzt starten“).
  Jede erste Bestätigung erhöht `settingsVersion` (der Agent lädt `/agent/config` neu) und wird protokolliert (`device_backup_confirmed`).
- `GET /agent/config` zusätzlich `"backupConfirmed": bool`. Solange `false`, ist dort `settings.paused` = `true` (nur in dieser Antwort; gespeichert und in `device.settings` bleibt der Wert des Nutzers) – so starten auch ältere Agents ohne Kenntnis des Felds keine geplanten Backups. Aktuelle Agents zeigen dann statt „pausiert“: „wartet auf Bestätigung der Einstellungen im Web“ (`polder-agent status`, Heartbeat `status.state: "idle"` mit `message`).
- `POST /agent/runs` zusätzlich optional `"trigger": "manual|schedule"` (anderer Wert → `422`). Solange nicht bestätigt, nimmt der Server nur `trigger: "manual"` an (`polder-agent backup`, „Jetzt sichern“ – das allerdings bestätigt vorher ohnehin); `schedule` oder fehlend (ältere Agents) → `409 backup_not_confirmed` mit Hinweistext. Nach der Bestätigung ist `trigger` ohne Bedeutung.
- restic (`/internal/restic-auth`): Solange nicht bestätigt **und** kein Lauf des Geräts `running` ist, wird `POST` auf `data/…`, `index/…` und `snapshots/…` abgelehnt (`403`); Anlegen (`?create=true`, `config`, `keys/…`) und Sperren (`locks/…`) gehen. Ein Agent kann also ohne angemeldeten (manuellen) Lauf nichts hochladen.
- `backup.overdue` und die Überfällig-Meldung (`backup.schedule`): nie, solange nicht bestätigt; danach ab `backupConfirmedAt` gerechnet (statt ab `createdAt`), solange es keinen Erfolg gibt.
- Kopplung: neue Geräte der Art `server` beginnen mit `null`, auch als Ersatz (`replacesDeviceId`, Ordnerauswahl und Pfade werden nicht übernommen); erneutes Koppeln derselben Installation behält den Stand, als `desktop` gilt das Gerät danach als bestätigt. Migration `0025_backup_confirmation.sql`: alle schon gekoppelten Geräte gelten als bestätigt (`backupConfirmedAt` = `createdAt`).
- Web: am Gerät ein Hinweis „Einrichtung offen“ mit Kurz-Checkliste (Zeitfenster, Was wird gesichert, Ausschlüsse, Datenbanken; Standardwerte markiert) und den Knöpfen „Einstellungen passen – Sicherung aktivieren“ bzw. „Erste Sicherung jetzt starten“ (bei ungespeicherten Änderungen erst speichern); in der Geräteliste das Kennzeichen „Einrichtung offen“.

### Dashboard: Auslastung von Servern und Storage Boxen
Ein Dashboard im Web zeigt alle Server (Agent-Geräte, `kind: server`; PCs zuschaltbar) mit den wichtigsten Daten und ihrer Auslastung samt **Höchstwerten in 24 h, 7 d, 30 d, 365 d**, dazu alle Storage Boxen – die des Polder-Speicherpools und die, die auf gekoppelten Servern eingebunden sind (z. B. Files-Server) [E].

**Messwerte (Agent → Heartbeat):** zusätzliches Feld `metrics` im Body von `POST /agent/heartbeat` (höchstens alle 20 s; Werte über das Intervall seit der letzten Meldung gemittelt, dazu das Maximum im Intervall):
```json
"metrics": { "sampledAt": "…", "intervalSeconds": 20,
  "cpu": { "percent": 12.5, "max": 40.1, "cores": 2 }, "load": [0.4, 0.3, 0.2],
  "memory": { "totalBytes": 4100000000, "usedBytes": 2100000000, "maxUsedBytes": 2300000000, "swapTotalBytes": 2147483648, "swapUsedBytes": 0 },
  "network": { "rxBps": 1200, "txBps": 3400, "maxRxBps": 9000, "maxTxBps": 12000 },
  "disk": { "readBps": 0, "writeBps": 4096 },
  "uptimeSeconds": 123456, "processCount": 180,
  "filesystems": [ { "mount": "/", "fsType": "ext4", "source": "/dev/sda1", "totalBytes": 0, "usedBytes": 0, "inodesTotal": 0, "inodesUsed": 0,
                     "storageBox": null } ] }
```
`filesystems`: nur echte Datenträger und Netzlaufwerke (keine tmpfs/overlay/proc …), höchstens 50. `storageBox`: bei Hetzner-Storage-Box-Mounts (Quelle enthält `your-storagebox.de`, CIFS/SSHFS/NFS/davfs) die Kennung `{ "host": "u123456.your-storagebox.de", "account": "u123456", "subAccount": "u123456-sub1" }`, sonst `null`. Windows/macOS liefern dieselben Felder, soweit ermittelbar.

**Speicherung (Server):** 5-Minuten-Werte 8 Tage, Stundenwerte 400 Tage, Tageswerte 5 Jahre; je Wert Mittel und Maximum; Dateisysteme/Storage Boxen: Belegung (Max) und Kapazität. Die Boxen des Polder-Speicherpools werden zusätzlich vom Server selbst alle 10 min gemessen (statvfs). Mehrere Messungen derselben Box (gleicher `account`, z. B. über Sub-Accounts auf verschiedenen Servern) werden zu **einer** Box zusammengeführt.

**Endpunkte (nur angemeldete Nutzer; Storage Boxen des Polder-Pools nur für `isAdmin`):**
- `GET /dashboard?includeDesktops=false` →
```json
{ "generatedAt": "…",
  "servers": [ { "device": Device, "online": true, "lastMetricsAt": "…",
      "current": { "cpuPercent": 12.5, "load": [0.4,0.3,0.2], "cores": 2, "memoryPercent": 51.2, "memoryUsedBytes": 0, "memoryTotalBytes": 0, "swapPercent": 0, "rxBps": 0, "txBps": 0, "uptimeSeconds": 0,
                     "filesystems": [ { "mount": "/", "usedPercent": 41.0, "usedBytes": 0, "totalBytes": 0 } ] },
      "peaks": { "cpuPercent": { "h24": 80.1, "d7": 95.0, "d30": 99.0, "d365": 100.0 }, "memoryPercent": {…}, "load1": {…}, "rxBps": {…}, "txBps": {…},
                 "filesystems": { "/": { "h24": 41.2, "d7": …, "d30": …, "d365": … } } },
      "backup": Device.backup } ],
  "serverOrder": "name",
  "storageBoxes": [ { "id": "u123456", "name": "Polder Box 1", "host": "…", "sources": [ { "type": "polder-pool", "boxId": 1 } | { "type": "agent", "deviceId": "…", "deviceName": "files", "mount": "/mnt/files" } ],
      "capacityBytes": 0, "usedBytes": 0, "usedPercent": 0, "online": true, "measuredAt": "…",
      "peaks": { "usedPercent": { "h24": …, "d7": …, "d30": …, "d365": … } }, "growthBytesPerDay30d": 0, "fullInDays": null } ] }
```
  Höchstwerte = Maximum der gespeicherten Maxima im Zeitraum; Zeitraum ohne Daten → `null`. `fullInDays` = Hochrechnung aus dem 30-Tage-Zuwachs (`null`, wenn nicht wachsend).
- `GET /dashboard/series?device={id}|storageBox={id}&metric=cpuPercent|memoryPercent|load1|rxBps|txBps|fs:/&range=24h|7d|30d|365d` → `{ "points": [ { "t": "…", "avg": 0, "max": 0 } ] }` (24 h: 5-Minuten-, 7 d/30 d: Stunden-, 365 d: Tageswerte).

Festlegungen des Webs (Dashboard):
- Einheiten: `rxBps`/`txBps` sind **Bytes pro Sekunde**, `…Percent`/`fs:<mount>` Prozent (0…100), `load1` der 1-Minuten-Load; das Web rechnet nichts um.
- Für eine Storage Box fragt das Web `GET /dashboard/series?storageBox={id}&metric=usedPercent&range=…` (Belegung in Prozent; `metric` darf bei `storageBox` auch fehlen). Mount-Namen in `metric=fs:<mount>` sind URL-kodiert (`fs%3A%2Fmnt%2Ffiles`).
- Detailansichten lesen den Eintrag aus `GET /dashboard?includeDesktops=true` (Server nach `device.id`, Box nach `id`); fehlt er, zeigt das Web „Nicht gefunden“.
- Ein Server ohne `current` bzw. mit `lastMetricsAt: null` gilt als „Agent liefert (noch) keine Messwerte“; das Web zeigt dann den Installationsbefehl. `online` gilt für den Server (Heartbeat), die Messwerte können älter sein (Hinweis „zuletzt gemessen …“ ab 3 Minuten oder offline).
- Schwellen der Anzeige: Belegung/Auslastung gelb ab 80 %, rot ab 90 %; Load gelb ab 1,0 × Kerne, rot ab 2,0 × Kerne. Lücken in einer Reihe (mehr als 2,5 Messschritte) werden im Diagramm nicht überbrückt.

Festlegungen von Server und Agent (Dashboard):
- **`metrics` im Heartbeat** wird nachsichtig geprüft (wie Medien-Metadaten): unplausible/falsch getypte Werte bzw. Gruppen fallen weg, nie `422`; unbekannte Felder werden ignoriert, kein Objekt = ignoriert. Grenzen: Prozent 0…100 (`max` < Mittel → `max` = Mittel), `load` genau 3 Zahlen 0…100000, `memory` braucht `totalBytes` (1…10^15) und `usedBytes` ≤ `totalBytes`, Raten 0…10^11 B/s, `intervalSeconds` 1…3600, `uptimeSeconds` 0…100 Jahre; Dateisysteme ohne `mount` (1…1024 Zeichen, keine Steuerzeichen), ohne Kapazität, mit `usedBytes` > `totalBytes` oder doppeltem `mount` entfallen, höchstens 50. Ungültiges/fehlendes `storageBox` erkennt der Server selbst an `source`. Alle Werte außer `filesystems` sind optional (die Plattform liefert nicht alles: Windows ohne `load`/`disk`/`processCount`, macOS ohne `network`/`disk`/`processCount`).
- **Einrechnen:** Zeitpunkt ist der Empfang beim Server (nicht `sampledAt`); Gewicht = `intervalSeconds` (höchstens 300). Meldungen weniger als 5 s nach der vorigen werden verworfen. Der Agent sendet `metrics` beim ersten Heartbeat und danach höchstens alle 20 s (10 % Spielraum), abgetastet alle 5 s. Eine Mindest-Agent-Version gibt es nicht (Agents ohne Messwerte: `current: null`, `lastMetricsAt: null`).
- **Speicherung:** Verdichtung und Löschen macht `metrics.rollup` im Scheduler-Takt (5 min); Höchstwerte 7 d/30 d/365 d schließen immer die 5-Minuten-Werte der letzten 24 h (und 30 d die Stundenwerte) ein, sind also auch vor der Verdichtung vollständig. Der Eimer-Zeitpunkt `t` in Reihen ist der Beginn des Eimers; Eimer ohne Werte fehlen. `avg`/`max` gerundet: Prozent 1, Load 2 Nachkommastellen, B/s ganzzahlig.
- **Server-Liste:** nur aktive (nicht entfernte) Agents; Reihenfolge wie `GET /devices`. `current` ist `null` ohne Meldung; zusätzlich zu den Vertragsfeldern `processCount`, `diskReadBps`, `diskWriteBps` und je Dateisystem `fsType`, `storageBoxId` (account oder `null`) und `network` (true bei Netzlaufwerk bzw. Storage Box). `peaks.filesystems` enthält die Mountpunkte von `current.filesystems`.
- **Storage Boxen:** `id` = `account` (z. B. `u123456`); eine Pool-Box, deren Mount-Quelle keine Storage Box erkennen lässt, heißt `pool-<Box-Nummer>` (die Kennung wird aus `/proc/self/mounts` bestimmt und an der Box gemerkt). `name`: „Polder Box <Nummer>“ für Pool-Boxen, sonst „Storage Box <account>“; `host` = `<account>.your-storagebox.de`. Agent-Quellen stammen aus der letzten Meldung der eigenen aktiven Agents (auch PCs, unabhängig von `includeDesktops`). Messreihen werden je Messquelle getrennt gespeichert (Speicherpool bzw. Nutzer) und beim Lesen über die sichtbaren Quellen zusammengeführt: Ein Nutzer sieht nur Werte seiner eigenen Agents, Admins zusätzlich die des Speicherpools – Agents können keine Werte in fremde Reihen schreiben. Stand (`capacityBytes`, `usedBytes`, `measuredAt`) = jüngste Messung, erreichbare Quellen zuerst; `online` = eine Quelle erreichbar (Pool: Watchdog; Agent: Meldung jünger als 3 min). Sortierung: Pool-Boxen nach Nummer, dann nach `id`.
- **Zuwachs:** `growthBytesPerDay30d` = (aktuelle Belegung − Belegung im ältesten Stundeneimer der letzten 30 Tage) / Tage dazwischen, ganzzahlig, negativ bei Schrumpfen; `null`, solange weniger als 1 Tag Verlauf vorliegt. `fullInDays` = freier Platz / Zuwachs in ganzen Tagen (abgerundet), `null` ohne positiven Zuwachs.
- **`GET /dashboard/series`:** genau einer von `device`/`storageBox` (sonst `400`); `range` fehlt → `24h`, unbekannt → `400`; `metric` unbekannt → `400`. Bei `storageBox`: `usedPercent` (auch bei fehlendem `metric` oder `fs:…`) oder `usedBytes`. Fremdes Gerät/unsichtbare Box → `404`; `fs:<mount>` ohne Daten → leere Liste. Beide Endpunkte und `includeDesktops` (`true|1|false|0`, sonst `400`) mit Agent-Token → `403 forbidden`.
- **Agent (Erkennung):** Linux-Dateisysteme aus `/proc/self/mounts` nur mit echten (ext4, xfs, btrfs, zfs, vfat, ntfs …) oder Netzwerk-Typen (cifs, smb3, nfs, nfs4, fuse.sshfs, davfs, fuse.rclone …), ohne `/proc`, `/sys`, `/dev`, `/run`, `/snap`, `/var/lib/docker`; gleiche Gerätequelle (Bind-Mounts, btrfs-Subvolumes) nur einmal (kürzester Mountpunkt). Netzwerk ohne `lo`, `veth*`, `docker*`, `br-*`; Durchsatz der Datenträger nur ganze Platten (sd, vd, xvd, nvme, mmcblk). `statfs` je Meldung parallel mit 2 s Zeitlimit; ein hängendes Laufwerk wird übersprungen, bis sein Aufruf zurückkehrt. Windows: feste und verbundene Netzlaufwerke (`source` = UNC-Pfad, `fsType` `smb`). `storageBox.host` ist der Host aus der Quelle (bei Sub-Accounts `uXXXX-subN.your-storagebox.de`; SSHFS über Alias-Host: aus dem Benutzernamen gebildet).

### Dashboard-Anzeige ohne Anmeldung (Web-Displays) und Namen der Storage Boxen
[E] Das Dashboard füllt **genau eine Bildschirmseite** (Ziel 1920×1080, muss auch auf 1280×720 ohne Scrollen passen; derzeit 4 Server „Server App“, „Server Files“, „Server Maps“, „Polder“ und 2 Storage Boxen „Weitere Plattform Files 001“, „Polder 001“ – Layout für bis zu ~8 Server und ~4 Boxen auf einer Seite auslegen, bei mehr kleiner werden statt zu scrollen). Es ist **ohne Anmeldung** über einen geheimen Link aufrufbar, der im Backend erstellt und widerrufen wird.

- **Display-Links** (angemeldeter Nutzer; zeigt dessen Sicht – Pool-Boxen nur, wenn der Nutzer Admin ist): `GET /dashboard/displays` → `{ "displays": [ { "id", "label", "includeDesktops", "items", "perPage", "rotateSeconds", "createdAt", "updatedAt", "lastUsedAt", "revokedAt" } ] }` · `POST /dashboard/displays` `{ "label": "Büro-Monitor", "includeDesktops": false, "items": null, "perPage": null, "rotateSeconds": 30 }` (alles außer `label` optional) → `201 { "id", "token": "ldd_…", "url": "https://polder.example.org/#/display/ldd_…" }` (Token nur dieses eine Mal im Klartext, 256 Bit, DB speichert nur den Hash) · `PATCH /dashboard/displays/{id}` (nur die übergebenen Felder `label`, `includeDesktops`, `items`, `perPage`, `rotateSeconds`; der Link bleibt gleich) → `200` mit dem Eintrag wie in der Liste; unbekannt/fremd `404`, widerrufen `409 conflict`, ungültige Werte `422` · `DELETE /dashboard/displays/{id}` → `204`. Agent-Token → `403`.
- **Auswahl und Rotation** (Migration `0028_display_selection.sql`): `items` = `null` (alle Server – mit `includeDesktops` auch PCs – und alle Storage Boxen; neue kommen automatisch dazu) oder Liste aus `"device:<uuid>"` (Server oder PC) und `"box:<Kennung>"` (wie `storageBoxes[].id` in `GET /dashboard`, z. B. `u123456`, `pool-1`), höchstens 200, Doppelte werden entfernt; nicht (mehr) sichtbare Objekte werden beim Abruf übergangen. Mit Auswahl zeigt das Display genau diese Objekte (PCs auch ohne `includeDesktops`) in der Reihenfolge des Dashboards. `perPage` = Kacheln je Seite (`null` = alles auf einer Seite, sonst 1…50), `rotateSeconds` = Sekunden bis zur nächsten Seite (5…3600, Standard 30). `GET /display/dashboard` liefert zusätzlich `"rotation": { "perPage", "seconds" }`; die Display-Seite teilt erst die Server, dann die Storage Boxen auf Seiten auf, wechselt sie reihum (Seitenzahl, Punkte und Fortschrittsbalken in der Kopfzeile) und übernimmt geänderte Einstellungen beim nächsten Neuladen (alle 30 s). `GET /display/series` nur für ausgewählte Objekte (sonst `404`). CLI-Alternative: `polder dashboard:display create --user=<id> --label=… [--desktops]`, `dashboard:display list|revoke <id>`.
- **Öffentlicher Abruf** (ohne Sitzung, Header `X-Display-Token: ldd_…`, nie in der URL an den Server): `GET /display/dashboard` → wie `GET /dashboard`, aber **ohne** sensible Felder (keine Geräte-IDs/Sitzungs-IDs/Einstellungen/Repo-IDs/IP/Hostnamen-Details außer Anzeigename, keine Pfade außer Mount-Namen); `GET /display/series?…` wie `/dashboard/series`, nur `range=24h|7d` und nur für Objekte dieses Dashboards (Referenz über eine im Display-Dashboard gelieferte undurchsichtige `ref`). Ungültig/widerrufen → `401`. Rate-Limit (nginx, eigene Zone). `lastUsedAt` höchstens minütlich schreiben.
- **Web**: Route `#/display/<token>` ohne Login (Token aus dem Fragment, nur im Speicher; die Seite entfernt das Token nicht aus der Adresse, damit ein Neuladen auf dem Display funktioniert), Vollbild-Layout ohne Navigation, dunkles Design, Uhrzeit/letzte Aktualisierung, alle 30 s neu laden, bei Fehlern automatisch weiter versuchen und den letzten Stand sichtbar lassen. In der normalen Oberfläche: Verwaltung der Display-Links (Einstellungen → „Dashboard-Displays“: anlegen, Link kopieren, widerrufen).
- **Namen der Storage Boxen**: `PATCH /dashboard/storage-boxes/{id}` `{ "name": "Polder 001" }` → `204` (Pool-Boxen nur Admin; Boxen aus Agent-Messungen der Eigentümer der messenden Geräte; Name je Nutzer bzw. für Pool-Boxen global). Server-Namen = Gerätenamen (umbenennen wie bisher über `PATCH /devices/{id}`). Sortierung im Dashboard alphabetisch nach Namen; die Server kann der Nutzer selbst anordnen (siehe „Dashboard: Anordnung der Server“).

Festlegungen von Server und Web (Displays, Namen):
- **Display-Links:** Token `ldd_` + 43 Zeichen base64url; die DB speichert nur SHA-256 (Suche über den Hash, Treffer zusätzlich mit `hash_equals` bestätigt). Kein Ablaufdatum – ein Link gilt bis zum Widerruf; gesperrter Nutzer → `401`, gelöschter Nutzer → Links entfallen. `label` 1…100 Zeichen ohne Steuerzeichen (`422`), `includeDesktops` optional (Standard `false`); höchstens 50 aktive Links je Konto (sonst `409 conflict`). `GET /dashboard/displays`: aktive zuerst, dann neueste; widerrufene bleiben sichtbar (`revokedAt`). `DELETE` auf ein schon widerrufenes Display → `204`, fremdes/unbekanntes → `404`. Der Link nutzt `PUBLIC_URL` (Standard `https://polder.example.org`). CLI: `polder dashboard:display list [--user=<id>]` zeigt nie Tokens; `create` gibt den Link einmalig aus.
- **`GET /display/dashboard`** liefert `{ "generatedAt", "label", "rotation": { "perPage", "seconds" }, "servers": [ { "ref", "device": { "name", "kind", "platform", "online", "lastSeenAt", "backup": { "lastSuccessAt", "lastRunStatus", "overdue" } | null }, "online", "lastMetricsAt", "current": { "cpuPercent", "load", "cores", "memoryPercent", "memoryUsedBytes", "memoryTotalBytes", "swapPercent", "rxBps", "txBps", "uptimeSeconds", "filesystems": [ { "mount", "usedPercent", "usedBytes", "totalBytes", "network" } ] } | null, "peaks": { wie /dashboard }, "backup": wie device.backup } ], "storageBoxes": [ { "ref", "name", "capacityBytes", "usedBytes", "usedPercent", "online", "measuredAt", "peaks": { "usedPercent": {…} }, "growthBytesPerDay30d", "fullInDays" } ] }` – ausschließlich diese Felder (Positivliste); keine `id`, kein `host`, keine `sources`. `network` (Boolean) ist das einzige Merkmal zur Art des Dateisystems (kein Typ, keine Quelle); die Web-Kachel zeigt damit die Platten-Anzeige: Belegung des am stärksten belegten **lokalen** Dateisystems (Netzlaufwerke und Storage Boxen zählen nicht; bei Gleichstand „/“, dann kürzerer Mountpunkt), Farbstufen 80 % gelb / 90 % rot wie bei den Dateisystem-Zeilen; Tooltip mit allen Dateisystemen, auf Displays nur mit den dort maskierten Mountnamen; bei der kleinsten Kachelstufe entfällt sie. Sortierung wie `/dashboard`. Der Standardname einer Box ohne eigenen Namen enthält ihre Kennung („Storage Box u123456“); auf Displays wird sie maskiert („Storage Box u••••56“, siehe „Dashboard: Betriebsdaten der Server“). Zusätzlich je Server `ops` (nur Zähler und Ampel) und in `peaks` `webRps`, `dbConnections`, `dbQps` – siehe unten.
- **`ref`:** `s_…` (Server) bzw. `b_…` (Box), 22 Zeichen base64url = HMAC-SHA256 (128 Bit) über Typ und ID mit einem Zufallsschlüssel des Displays – stabil für dieses Display, für jedes Display verschieden, nicht umkehrbar. `GET /display/series?ref=…&metric=…&range=24h|7d` (ohne `range`: `24h`; `30d`/`365d` → `400`; `metric` wie `/dashboard/series`, bei Boxen `usedPercent`/`usedBytes`); unbekannte/fremde/manipulierte `ref` oder Objekt nicht mehr im Display → `404`.
- **Öffentlicher Abruf:** nur `GET` (andere Methoden `405`); Token nur aus dem Header, nie aus Query/Pfad; ungültig/widerrufen/fehlend → `401 unauthorized`. Das Display zeigt die Sicht des Nutzers zum Zeitpunkt des Abrufs (Admin-Recht, aktive Geräte). nginx-Zone `polder_display` (60 Anfragen/min je IP, Spitze 40).
- **`PATCH /dashboard/storage-boxes/{id}`:** `name` 1…100 Zeichen ohne Steuerzeichen (getrimmt; `422`), Pflichtfeld; `null` oder `""` stellt den Standardnamen wieder her. Eine Box, die der Nutzer im Dashboard nicht sieht, → `404`. Ist sie (für einen Admin) eine Pool-Box, gilt der Name global für alle Admins, sonst nur für den Nutzer (andere Nutzer mit derselben Box behalten ihren Namen). Agent-Token → `403`.
- **Sortierung:** Server und Storage Boxen alphabetisch nach Namen (natürliche Sortierung ohne Groß-/Kleinschreibung, „Box 2“ vor „Box 10“; gleiche Namen nach ID/Kennung) – ersetzt „Reihenfolge wie `GET /devices`“ bzw. „Pool-Boxen nach Nummer“ oben. Hat der Nutzer die Server angeordnet, gilt seine Anordnung (für `/dashboard` und seine Displays, siehe „Dashboard: Anordnung der Server“); die Storage Boxen bleiben alphabetisch.
- **Web:** Display-Seite und normale Übersicht nutzen dasselbe Kachel-Layout auf einer Bildschirmseite (Größe nach Anzahl der Objekte und Fenstergröße; unter 560 px Breite gestapelt mit Scrollen). Die Display-Seite lädt alle 30 s, Verlaufslinien (CPU 24 h) höchstens alle 5 min; bei Fehlern bleibt der letzte Stand sichtbar und es wird nach 10/30/60 s erneut versucht, bei `401` alle 5 min. Verwaltung unter `#/einstellungen/dashboard-displays`.

### Dashboard: Anordnung der Server
[E] Der Nutzer kann die Reihenfolge der Server-Kacheln im Dashboard ändern. Die Anordnung wird **beim Nutzer auf dem Server** gespeichert (nicht im Browser): Sie gilt in jedem Browser und auf jedem Gerät und ebenso auf allen Display-Links des Nutzers (`GET /display/dashboard`).

- `PUT /dashboard/server-order` `{ "deviceIds": ["<Geräte-ID>", …] }` → `200 { "deviceIds": [gespeicherte Reihenfolge] }` · `DELETE /dashboard/server-order` → `204` (Anordnung verwerfen: wieder alphabetisch nach Namen).
- `GET /dashboard` liefert `servers` schon in dieser Reihenfolge und zusätzlich `"serverOrder": "custom" | "name"` (`custom` = eine gespeicherte Anordnung betrifft mindestens ein aktives Gerät). `GET /display/dashboard` liefert die Server ebenfalls in dieser Reihenfolge, aber ohne `serverOrder` (Positivliste unverändert).

Festlegungen von Server und Web (Anordnung):
- **Prüfung:** `deviceIds` Pflichtfeld, Liste von UUIDs (Groß-/Kleinschreibung egal), höchstens 500 Einträge, jedes Gerät höchstens einmal – sonst `422 validation_failed`. Leere Liste ist gültig (ändert nichts). Nur eigene aktive Agent-Geräte (Server und PCs – PCs erscheinen mit „PCs anzeigen“); fremde, unbekannte und entfernte Geräte werden **übergangen** (kein Fehler, nicht gespeichert; die Antwort zeigt, was gespeichert ist). Agent-Token → `403 forbidden`; ohne Sitzung `401`. Displays sind nur lesend: Über `X-Display-Token` gibt es keinen Schreibzugriff (`/display/*` nur `GET`, sonst `405`; `/dashboard/*` ohne Sitzung `401`).
- **Zusammenführen:** Die übergebenen Geräte bekommen in ihrer neuen Reihenfolge die Plätze, die sie bisher in der gespeicherten Anordnung hatten; Geräte ohne bisherigen Platz kommen ans Ende. Geräte mit gespeichertem Platz, die nicht übergeben wurden (z. B. ausgeblendete PCs), behalten ihren Platz. Gespeicherte Plätze entfernter Geräte fallen beim Speichern weg.
- **Anzeige:** zuerst die angeordneten Geräte in ihrer Reihenfolge, danach alle anderen (z. B. neu gekoppelte) in der Standardreihenfolge (alphabetisch nach Namen). Entfernte Geräte fallen heraus; gelöschte Geräte bzw. Nutzer nehmen ihre Plätze mit (`ON DELETE CASCADE`). Ein Ersatzgerät (Koppeln mit `replacesDeviceId`) übernimmt den Platz des alten. Umbenennen ändert eine gespeicherte Anordnung nicht.
- **Speicherung (Migration `0026_dashboard_server_order.sql`):** `dashboard_server_order (user_id, device_id, position)`; Speichern schreibt die Plätze des Nutzers lückenlos neu (0, 1, 2 …), gleichzeitiges Speichern desselben Nutzers läuft nacheinander.
- **Web:** Knopf „Server anordnen“ in der Werkzeugleiste (ab zwei Servern). Beim Anordnen zeigt eine Leiste über dem Raster Hinweis, Status (für Screenreader angesagt) sowie „Alphabetisch“, „Abbrechen“ (auch `Esc`) und „Speichern“; jede Server-Kachel trägt einen Griff mit ihrer Platznummer (Ziehen mit Maus/Stift; Pfeiltasten, `Pos1`/`Ende` mit der Tastatur) und die Knöpfe „Einen Platz nach vorn/hinten“ (gestapelt auf dem Handy: ↑/↓, sonst ‹/›). Links, Betriebsdetails und Umbenennen der Boxen ruhen solange, „PCs anzeigen“ ist gesperrt; Kachelgrößen und das Layout auf einer Seite bleiben gleich. Speichern zeigt die neue Reihenfolge sofort (bis `GET /dashboard` sie bestätigt); schlägt es fehl, erscheint eine Fehlermeldung und das Anordnen öffnet sich mit dem Entwurf wieder. Unverändert → keine Anfrage; „Alphabetisch“ + „Speichern“ → `DELETE`. Display-Seiten übernehmen eine neue Anordnung beim nächsten Neuladen (alle 30 s).

### Dashboard: Betriebsdaten der Server
Ergänzung des Dashboards um Auswertungsdaten der Server (Linux-Agent, `kind: server`; Windows/macOS und ältere Agents melden nichts davon – dann fehlen die Felder bzw. sind `null`, nichts bricht): Zustand wichtiger Dienste, Webserver-Anfragen/s und 5xx-Anteil, PHP-FPM, Datenbanken, TLS-Ablauf, ausstehende Paket-Updates, „Neustart erforderlich“. Weiterhin **eine Bildschirmseite** [E].

Grundsätze (Agent): nur lesen, **nichts am Server umkonfigurieren**; fehlt eine Quelle, fehlt der Wert. Programme nur mit festen Argumentlisten (keine Shell), mit Zeitlimit und begrenzter Ausgabe (4 MB). Datenbanken **streng nur lesend** [E: die Backup-Software schreibt niemals in Datenbanken]: `SHOW GLOBAL STATUS` bzw. `SELECT` auf `pg_stat_activity`/`pg_stat_database` in nur lesender Sitzung, über dieselben Zugangswege wie die Erkennung (vertrauenswürdige Sockets, `debian.cnf`, Plesk, `/root/.my.cnf`, peer, im Web hinterlegte Zugangsdaten), höchstens einmal pro Minute (Datenbank-Last der Betriebsdetails: zusätzlich alle 30 s eine kurze `SELECT`-Stichprobe der laufenden Abfragen, siehe „Betriebsdetails eines Servers“).

**Schnelle Werte (in `metrics` des Heartbeats, alle 20 s, alle optional):**
```json
"web": { "source": "nginx|apache|logs", "requestsPerSecond": 12.5, "maxRequestsPerSecond": 30, "errorPercent5xx": 0.4, "activeConnections": 9 },
"phpFpm": { "pools": 3, "processes": 14, "masters": 1 },
"databases": [ { "instance": "mysql-default", "engine": "mysql|mariadb|postgresql", "connections": 5, "queriesPerSecond": 30.2, "slowQueriesPerMinute": 0.0 } ]
```
- `web`: Anfragen/s aus einer **schon vorhandenen** Status-Seite auf `127.0.0.1` (nginx `stub_status` unter `/nginx_status`, `/stub_status`, `/basic_status`; Apache `server-status?auto` auf Port 80, 7080 (Plesk), 8080 – nur gefragt, wenn `/etc/nginx` bzw. `/etc/apache2` existiert; ohne Fund erst nach 6 h erneut), sonst aus den Zugriffsprotokollen (`source: logs`). `errorPercent5xx` nur aus den Zugriffsprotokollen (Combined/Common Log Format): Plesk je Domain `proxy_access*_log` (sonst `access*_log`) unter `/var/www/vhosts/system/*/logs` plus `/var/log/nginx/*access*.log`; ohne Plesk `/var/log/nginx/*access*.log`, sonst `/var/log/apache2/*access*.log` (keine Doppelzählung bei nginx vor Apache). Gelesen werden nur neu angehängte Zeilen (Rotation erkannt, höchstens 8 MB je Datei und 64 MB insgesamt je Messung, darüber hochgerechnet, höchstens 500 Dateien; FIFOs u. Ä. werden nicht gelesen); eigene Abrufe (User-Agent `polder-agent-status`) zählen nicht. Mittel/Maximum über das Intervall wie bei `cpu`. Fehlt beides, fehlt `web`.
- `phpFpm`: aus `/proc/*/cmdline` (`php-fpm: pool <Name>`, `php-fpm: master process`); Pools je Hauptprozess gezählt. In `phpFpm` nur Anzahlen; Pool-Namen (bei Plesk Domains) erscheinen nur in den Betriebsdetails des Eigentümers (`details.processes`).
- `databases`: höchstens 20 Instanzen; `connections` ohne die eigene Abfrage-Verbindung (MySQL `Threads_connected` − 1, PostgreSQL Client-Backends − 1), `queriesPerSecond` (MySQL `Questions`, PostgreSQL `xact_commit + xact_rollback`) und `slowQueriesPerMinute` (nur MySQL/MariaDB, `Slow_queries`) als Rate zwischen zwei Abfragen (fehlt bei der ersten bzw. nach Neustart der Datenbank). Anmeldung wird gemerkt und alle 30 min (ohne erreichbare Instanz alle 2 h, nach einem Fehler nach 5 min) neu ermittelt. Werte älter als 3 min werden nicht gemeldet.

**Seltene Werte (`ops`, neues Feld im Body von `POST /agent/heartbeat`):** nur bei Änderung, sonst spätestens alle 5 min (unbestätigte Meldung = Heartbeat fehlgeschlagen → beim nächsten Heartbeat erneut). Eine Meldung ersetzt den Stand vollständig; eine fehlende Gruppe heißt „auf diesem Server nicht ermittelbar“.
```json
"ops": {
  "services": { "units": [ { "name": "nginx", "unit": "nginx.service", "state": "active" } ], "failedCount": 0, "failedUnits": [] },
  "tls": { "certificates": 4, "earliestExpiry": "2026-11-30T12:00:00Z", "domain": "maps.example.org" },
  "updates": { "pending": 12, "security": 2, "checkedAt": "…" },
  "rebootRequired": false }
```
- `services` (jede Minute; `systemctl list-units --all --no-legend --plain`, für inaktive Kandidaten `systemctl show --property=Id,UnitFileState`): erkannt, falls vorhanden – `name` aus der festen Liste `nginx` (nginx.service), `apache2` (apache2/httpd), `php-fpm` (php*-fpm, plesk-php*-fpm), `mariadb`, `mysql` (mysql/mysqld), `postgresql` (postgresql@*; postgresql.service nur ohne Cluster-Units), `redis` (redis/redis-server, auch @…), `plesk` (sw-cp-server), `plesk-engine` (sw-engine), `psa`, `docker`. Gemeldet werden geladene Units, die laufen bzw. aktiviert sind (inaktiv und nicht aktiviert = absichtlich aus, z. B. apache2 neben nginx). `state` = ActiveState; ein Dienst in der Neustart-Schleife (`activating`/`auto-restart`) gilt als `failed`. `failedCount` = alle Units im Zustand `failed` (wie `systemctl --failed`), `failedUnits` deren Namen (höchstens 20). Höchstens 30 Units. Ohne systemd kein `services`.
- `tls` (stündlich): Zertifikate aus `ssl_certificate` (alle Dateien unter `/etc/nginx`, auch `plesk.conf.d`) und `SSLCertificateFile` (unter `/etc/apache2`; relative Pfade zum Konfigurationsverzeichnis, Pfade mit Variablen übersprungen) sowie von certbot verwaltete `/etc/letsencrypt/live/<Name>/cert.pem` (mit `renewal/<Name>.conf`). Gezählt wird je Blatt-Zertifikat einmal (SHA-256); `domain` = erster DNS-Name des Zertifikats mit dem frühesten Ablauf. Grenzen: 5000 Konfigurationsdateien (≤ 1 MB, Tiefe 6), 1000 Zertifikatsdateien. Ohne Zertifikate kein `tls`.
- `updates` (alle 6 h, erstmals 2 min nach dem Start): `apt list --upgradable` liest nur die vorhandenen Paketlisten – der Agent führt **nie** `apt update` aus (aktuell halten z. B. `unattended-upgrades`/apt-daily). Sicherheitsupdate = Suite endet auf `-security`. Ohne apt kein `updates`.
- `rebootRequired` (jede Minute): `/run/reboot-required` existiert oder in `/boot` liegt ein neuerer Kernel derselben Variante als der laufende.

**Prüfung (Server)** nachsichtig wie `metrics` (Unplausibles fällt weg, nie `422`, unbekannte Felder ignoriert; `ops` ohne Objekt → ignoriert, Stand bleibt): `web.requestsPerSecond` 0…10^8 (Pflicht der Gruppe), `maxRequestsPerSecond` ≥ Mittel, `errorPercent5xx` 0…100, `source` aus der Liste sonst `null`; `phpFpm` braucht `pools` und `processes`; Datenbank-Einträge brauchen `connections`, `engine` aus der Liste sonst `null`, `instance` `[a-z0-9][a-z0-9._-]*` (≤ 100) sonst `null`. `services.units[]`: `name` `[a-z0-9][a-z0-9._-]{0,39}`, `unit` gültiger systemd-Unit-Name mit Typ-Endung (sonst verworfen), `state` aus `active|reloading|refreshing|inactive|failed|activating|deactivating|maintenance`, sonst `unknown`; doppelte Units einmal; `failedCount` ≥ Anzahl `failedUnits`. `tls` braucht `certificates` (0…100000); `domain` nur als gültiger Hostname. `updates` braucht `pending`, `security` ≤ `pending` (sonst 0). `rebootRequired` nur bool.

**Speicherung (Migration `0015_server_ops.sql`):** `webRps` (Anfragen/s), `dbConnections` (Summe der Instanzen) und `dbQps` (Summe der Abfragen/s) als zusätzliche Spalten in `device_metrics` – dieselben 5-Minuten-/Stunden-/Tageseimer, Verdichtung, Aufbewahrung und Höchstwerte wie CPU & Co. (Gewicht nur der Meldungen, die den Wert enthielten). Der letzte `ops`-Stand je Gerät in `device_ops_latest`; älter als 24 h gilt er als nicht mehr gemeldet.

**`GET /dashboard`** – je Server zusätzlich (additiv):
```json
"ops": { "reportedAt": "…",
  "services": { "total": 6, "down": 0, "failedUnits": 0, "units": [ { "name", "unit", "state", "ok": true } ], "failedNames": [] } | null,
  "web": { "source", "requestsPerSecond", "errorPercent5xx", "activeConnections" } | null,
  "phpFpm": { "pools", "processes" } | null,
  "databases": { "instances", "connections", "queriesPerSecond", "slowQueriesPerMinute", "items": [ { "instance", "engine", "connections", "queriesPerSecond", "slowQueriesPerMinute" } ] } | null,
  "tls": { "certificates", "earliestExpiry", "daysLeft", "domain" } | null,
  "updates": { "pending", "security", "checkedAt" } | null,
  "rebootRequired": bool | null,
  "alerts": [ "service_down" | "tls_expiring" | "security_updates" | "reboot_required" ] } | null
```
und in `peaks` `webRps`, `dbConnections`, `dbQps` (wie die übrigen; ohne Daten `null`). `ops` ist `null`, wenn der Agent weder die schnellen Werte noch `ops` meldet. `web`/`phpFpm`/`databases` stammen aus der letzten Messung, der Rest aus der letzten `ops`-Meldung (`reportedAt`; `null`, wenn es keine gibt). `ok` = Zustand `active|reloading|refreshing|activating`; `down` = gemeldete Dienste, die nicht `ok` sind. `daysLeft` = ganze Tage bis zum Ablauf (abgerundet, negativ = abgelaufen). Rundung: Anfragen/s, Abfragen/s 1 Nachkommastelle, 5xx 1, langsame Abfragen 2. `alerts`: `service_down` bei `down` > 0 oder `failedUnits` > 0, `tls_expiring` bei `daysLeft` < 14, `security_updates` bei `security` > 0, `reboot_required`.
`GET /dashboard/series` (und `/display/series`) kennt zusätzlich `metric=webRps|dbConnections|dbQps` (Rundung 1 Nachkommastelle).

**Displays (`GET /display/dashboard`):** je Server `ops` als Positivliste nur mit Zählern und Ampel – `{ "services": { "total", "down", "failedUnits" }, "web": { "requestsPerSecond", "errorPercent5xx" }, "phpFpm": { "pools", "processes" }, "databases": { "instances", "connections", "queriesPerSecond", "slowQueriesPerMinute" }, "tls": { "certificates", "daysLeft" }, "updates": { "pending", "security" }, "rebootRequired", "alerts" }` (Gruppen jeweils auch `null`) und `peaks.webRps|dbConnections|dbQps`. **Nicht** auf Displays: Namen von Diensten/Units/Datenbank-Instanzen, Engines, Domains und Ablaufdatum der Zertifikate, Prüfzeitpunkte, Quelle der Webserver-Werte. In angezeigten Namen (Server- und Box-Namen, Mountpunkte, Schlüssel von `peaks.filesystems`) werden Kennungen von Storage Boxen (`u123456`, `u123456-sub1` → `u••••56`), Storage-Box-Hosts (`…your-storagebox.de` → Kennung maskiert bzw. `•••`) und IP-Adressen (`•.•.•.•`, IPv6 `•:•`) maskiert – auch in selbst vergebenen Namen; das angemeldete Dashboard zeigt sie unverändert.

**Web:** je Server-Kachel eine Zeile kompakter Kennzeichen direkt unter den Kennzahlen (höchstens drei Zeilen, Warnungen zuerst): „Dienste ok (6)“ bzw. „1 Dienst aus“/„2 Units fehlerhaft“ (rot, die Kachel bekommt einen roten Rahmen), „12,5 req/s · 5xx 0,4 %“ (5xx gelb ab 1 %, rot ab 5 %), „FPM 3/14“ (Pools/Prozesse), „DB 7 Verb. · 40 q/s“ (gelb ab 1 langsamen Abfrage/Min.), „TLS 54 Tage“ (gelb unter 14 Tagen, rot abgelaufen), „12 Updates“ bzw. „2 Sicherheits-Upd.“ (gelb), „Neustart nötig“ (gelb). Einzelheiten im Tooltip, in der Detailansicht die Karte „Betrieb“ und Verläufe für Anfragen/s, DB-Verbindungen und DB-Abfragen/s. Das Raster rechnet die Zeile ein (eine Seite, bei Platzmangel fallen Kurve/Höchstwerte/Laufwerke weg, nicht die Kennzeichen).

### Dashboard: Betriebsdetails eines Servers (Drill-down)
Zusätzlich zu den Zählern meldet der Agent (weiterhin **nur lesend**, nichts am Server ändern, keine Fernsteuerung) Detail-Listen. Sie sind **nur für den Eigentümer** über die Geräte-/Dashboard-Ansicht abrufbar, **nie** auf Displays, nie in Push/Mail.
- `ops.details` im Heartbeat (gleiche Regeln wie `ops`: nur bei Änderung, sonst höchstens alle 30 min; Größe ≤ 256 KB, sonst gekürzt mit `truncated: true`):
```json
"details": {
  "tls": [ { "names": ["*.example.com", "example.com"], "notAfter": "…", "notBefore": "…", "issuer": "R11", "selfSigned": false,
             "files": ["/etc/letsencrypt/live/example.com/cert.pem"], "certbotName": "example.com"|null,
             "usedBy": ["nginx"|"apache2"], "fingerprint": "sha256-hex",
             "usedIn": [ { "server": "apache2"|"nginx", "config": "/etc/apache2/sites-enabled/x.conf", "serverNames": ["x.example.com"], "active": true } ] } ],  // höchstens 500; usedIn höchstens 50
  "updates": [ { "package": "openssl", "installed": "3.0.15-1", "candidate": "3.0.17-1", "security": true, "origin": "Debian-Security" } ],  // höchstens 2000, Sicherheitsupdates zuerst
  "failedUnits": [ { "unit": "certbot.service", "description": "Certbot", "result": "exit-code", "since": "…", "execMainStatus": 1,
                     "packages": ["certbot"], "unitFile": "/lib/systemd/system/certbot.service",
                     "log": ["2026-10-15T12:00:01+0000 web1 certbot[123]: …"] } ],      // höchstens 50; Paket per dpkg -S der Unit-Datei;
                     // log: die letzten Zeilen von „journalctl -u <Unit>“ (bis zu 15 je Unit, für höchstens 10 Units; bereinigt wie die
                     // Fehlerprotokolle: keine Zugangsdaten, öffentliche Adressen maskiert; Server: höchstens 30 Zeilen à 400 Zeichen).
                     // Ändern sich die fehlgeschlagenen Units, schickt der Agent die Details sofort (ohne den Mindestabstand)
  "http5xx": { "source": "nginx|apache", "windowHours": 24,
               "top": [ { "host": "example.com", "method": "GET", "path": "/api/x", "status": 502, "count": 37, "lastAt": "…" } ],   // höchstens 100, nach count
               "recent": [ { "at": "…", "host", "method", "path", "status", "upstreamSeconds": 30.0|null } ] },                 // höchstens 200, neueste zuerst
  "errorLog": [ { "at": "…", "source": "nginx|apache2|php-fpm", "level": "error", "message": "…" } ],                         // höchstens 100, neueste zuerst
  "dbLoad": [ { "instance": "mysql-default", "engine": "mysql|mariadb|postgresql",                                              // höchstens 20 Instanzen
      "statements": { "source": "performance_schema|pg_stat_statements", "status": "ok|off|no_digests|not_loaded|no_extension|no_access|error",
                      "since": "…"|null, "checkedAt": "…",
                      "top": [ { "text": "SELECT * FROM `wp_postmeta` WHERE `meta_key` = ?", "db": "wordpress", "user": "web"|"",
                                 "calls": 120000, "totalSeconds": 5400.5, "meanSeconds": 0.045, "maxSeconds": 12.3|null, "rows": 98000000|null } ] } | null,   // höchstens 20, nach totalSeconds
      "running": { "intervalSeconds": 30, "thresholdSeconds": 1, "windowHours": 24, "samples": 2880, "sampledAt": "…",
                   "top": [ { "text": "…", "db": "wordpress", "user": "wp_shop", "state": "Sending data", "count": 37,
                              "totalSeconds": 412.0, "maxSeconds": 48.0, "lastAt": "…", "runningNow": true } ] } | null } ],   // höchstens 20, nach totalSeconds
  "processes": { "sampledAt": "…", "intervalSeconds": 60, "cores": 4, "windowHours": 24,
      "top":    [ { "pid": 812, "comm": "mariadbd", "user": "mysql", "kind": "pool|container|unit|user|kernel|other", "group": "mariadb.service",
                    "cpuPercent": 182.4, "rssBytes": 1610612736 } ],                                                           // höchstens 20 (10 nach CPU + 10 nach RSS)
      "groups": [ { "kind": "pool", "name": "shop.example.org", "user": "shopuser", "processes": 9, "cpuPercent": 95.5, "rssBytes": 734003200,
                    "comms": ["php-fpm8.3"] } ],                                                                              // höchstens 25 (15 + 10)
      "peaks":  [ { "kind", "name", "maxCpuPercent": 310.2, "maxCpuAt": "…", "avgCpuPercent": 12.5, "maxRssBytes": 2147483648, "maxRssAt": "…" } ], // 24 h, höchstens 30 (20 + 10)
      "hourly": [ { "hour": "…", "top": [ { "kind", "name", "maxCpuPercent": 182.4 } ] } ] } | null,                       // höchstens 24 Stunden, neueste zuerst, je 3
  "truncated": false }
```
  **Datenbank-Last (`dbLoad`, Agent):** über dieselben Anmeldungen wie die Zähler, **streng nur lesend** – nur `SELECT`, nie `SET GLOBAL`, kein Einschalten von Protokollen, `performance_schema`-Consumern oder Erweiterungen, keine Konfigurationsänderung. `running`: alle 30 s (Zeitlimit 8 s) eine Stichprobe der Abfragen, die seit ≥ `thresholdSeconds` laufen – MySQL/MariaDB `information_schema.PROCESSLIST` (ohne `Sleep`/`Daemon`/Replikation, ohne die eigene Verbindung, Spalte `HOST` wird nicht gelesen), PostgreSQL `pg_stat_activity` (`state = 'active'`, nur Client-Backends, ohne `client_addr`). Zusammengefasst je normalisiertem Text, Datenbank und Benutzer in Stundeneimern über `windowHours`; `count` = Ausführungen (dieselbe Verbindung mit gleichem Beginn ±2,5 s zählt einmal), `totalSeconds`/`maxSeconds` = beobachtete Laufzeit (Untergrenze), `state` = MySQL-`STATE` bzw. PostgreSQL `wait_event_type` der letzten Beobachtung, `runningNow` = in der letzten Stichprobe. Höchstens 200 Formen je Instanz im Speicher (die mit der kleinsten Gesamtzeit fallen weg). `statements`: alle 5 min (Zeitlimit 15 s; nach einem Fehler 30 min), nur wenn schon aktiv – MySQL/MariaDB `@@performance_schema` und `performance_schema.events_statements_summary_by_digest` (`since` = Start der Datenbank aus `Uptime`, `rows` = untersuchte Zeilen), PostgreSQL `pg_stat_statements` in der Datenbank `postgres` (`since` = `pg_stat_statements_info.stats_reset` ab 14, sonst Start des Servers; `rows` = gelieferte Zeilen). `status`: `off` = `performance_schema` aus, `no_digests` = Consumer `statements_digest` aus, `not_loaded` = nicht in `shared_preload_libraries`, `no_extension` = `CREATE EXTENSION` fehlt, `no_access` = keine Leserechte, `error` = sonstiger Fehler; dann ist `top` leer. **Jeder SQL-Text wird im Agent normalisiert, bevor er gespeichert oder gesendet wird:** Zeichenketten (`'…'`, bei MySQL auch `"…"`, `X'…'`, `_utf8mb4'…'`, PostgreSQL `E'…'`, `$tag$…$tag$`), Zahlen (auch `0x…`, `1e3`), Platzhalter (`$1`) → `?`; `(?, ?, …)` und `VALUES (…), (…)` → `(?)`; Kommentare (`--`, `#`, `/* */`) entfallen; Leerraum zusammengefasst, höchstens 300 Zeichen; nicht abgeschlossene Zeichenketten (gekürzter Text) gelten bis zum Ende als Wert. Bezeichner (`` `t` ``, `"T"`) bleiben.
  **Verursacher (`processes`, Agent):** jede Minute einmal `/proc/<pid>/stat` (CPU-Zeit, RSS, Elternprozess), `status` (UID → Name aus `/etc/passwd`) und `cgroup`; `cmdline` nur bei `php-fpm*` für den Pool-Namen. Gemeldet werden **nur** `comm` (≤ 32 Zeichen), Benutzer und Gruppe – **nie Befehlszeilen, Umgebungen oder Pfade**. `cpuPercent` wie `top`: 100 = ein Kern, Mittel über `intervalSeconds` (erst ab der zweiten Messung; ohne vorige Messung fehlt `processes`). Gruppe (`kind`/`name`): `pool` = PHP-FPM-Pool (bei Plesk die Domain), `container` = Docker/Podman/containerd (Name aus `/var/lib/docker/containers/<id>/config.v2.json`, nur das Feld `Name`, sonst die ersten 12 Zeichen der ID) bzw. LXC, `unit` = innerste systemd-Unit (`.service`/`.scope`, sonst die Slice), `user` = Benutzersitzung (`user-<UID>.slice` → Name), `kernel` = Kernel-Threads, `other` = Programmname (ohne cgroup). `groups[].user` = Benutzer mit der meisten CPU in der Gruppe, `comms` = bis zu 3 Programmnamen. `peaks`: je Gruppe über 24 h Höchstwert (mit Zeitpunkt der Minute), Mittel über alle Messungen (abwesend = 0) und größter RSS; `hourly`: je Stunde die 3 Gruppen mit dem höchsten Minutenmittel (≥ 1 %). Höchstens 400 Gruppen im Speicher (die am längsten nicht gesehenen fallen weg), höchstens 20 000 Prozesse je Messung. Nur im Speicher: nach einem Neustart des Agents beginnen die 24 h neu.
  `http5xx` aus den Zugriffsprotokollen, die der Agent für Anfragen/s ohnehin liest (nur Neues seit dem letzten Lesen, letzte 24 h): **Pfade ohne Query-String**, keine Client-IP, kein User-Agent, keine Header. `errorLog`: neueste Einträge der Fehlerprotokolle von nginx/Apache/PHP-FPM (Ebene `error` und schwerer), `message` gekürzt auf 300 Zeichen, Query-Strings, Client-IPs (`client: …`) und alles, was wie Zugangsdaten aussieht (`password=`, `token=`, `Authorization`, Basic-Auth in URLs), entfernt. Sonst keine Journal-/Log-Inhalte, keine Dateiinhalte außer den öffentlichen Zertifikaten (keine Schlüssel – private Schlüssel werden nie gelesen).
  Ergänzungen (Agent, verbindlich): **`details` fehlt** in einer `ops`-Meldung → der zuletzt gemeldete Details-Stand bleibt (nur die übrigen `ops`-Gruppen werden ersetzt); der Agent schickt `details` bei Änderung frühestens 5 min nach der letzten Details-Meldung, unverändert alle 30 min. `truncated: true` auch, wenn eine Liste an ihrer Höchstzahl gekürzt wurde. `tls` nur aus der **aktiven** Webserver-Konfiguration (nginx: `nginx.conf` und dessen `include`-Ziele; Apache: `apache2.conf`, `ports.conf`, `conf-enabled/`, `mods-enabled/`, `sites-enabled/` und deren `Include`/`IncludeOptional`, Links nur innerhalb des Konfigurationsverzeichnisses; Plesk-Verzeichnisse `plesk.conf.d`) plus certbot (`live/<Name>` mit `renewal/<Name>.conf`); Zertifikate, die nur in inaktiven Dateien stehen, werden nicht gemeldet. `usedBy` = Webserver mit aktiver Nutzung. `usedIn` = alle Blöcke (nginx `server`, Apache `VirtualHost`, bzw. die Datei bei Direktiven außerhalb von Blöcken), die die Zertifikatsdatei **oder** einen zugehörigen Schlüssel eintragen (Schlüssel, der irgendwo zusammen mit dem Zertifikat eingetragen ist bzw. im selben certbot-Verzeichnis liegt) – aktive mit `active: true`, Dateien außerhalb der aktiven Konfiguration (z. B. `sites-available` ohne Link) mit `active: false`; `config` = Pfad der Datei (bei Links der Link in `sites-enabled`, bei eingebundenen Schnipseln die einbindende Datei), `serverNames` aus `server_name` bzw. `ServerName`/`ServerAlias` (≤ 20); aktive zuerst. `certbotName` nur mit `renewal`-Datei, sonst `null`. `updates[].origin` = Suite aus `apt list --upgradable` (z. B. `trixie-security`, `trixie-updates`; die Ausgabe nennt kein Origin). `failedUnits`: `since` = `StateChangeTimestamp`, `since`/`execMainStatus` (nur `.service`)/`unitFile` ohne Angabe `null`, `packages` leer, wenn `dpkg -S` nichts findet. `http5xx.top[].host`/`recent[].host` leer, wenn weder die Zeile (vhost-Format `host:port …`) noch der Protokollpfad (Plesk-Domain, `<domain>-access.log`) ihn nennt; Pfade auch ohne `;Parameter` (z. B. `jsessionid`), `upstreamSeconds` aus `urt=`/`upstream_response_time=` (Summe), sonst `null`. `errorLog`: die neuesten 100 der letzten 24 h; zusätzlich entfernt: `[client …]`/`[remote …]`, `referrer`/`referer`/`host`-Angaben, `Cookie`, Bearer-Tokens; öffentliche IP-Adressen werden maskiert (`•.•.•.•`, `•:•`), Loopback/private Adressen (Upstreams) bleiben.
- `GET /devices/{id}/ops` (Eigentümer, Session-Token; Agent-Token → `403`) → `{ "reportedAt", "tls": […], "updates": […], "failedUnits": […], "http5xx": {…}|null, "errorLog": […], "dbLoad": […], "processes": {…}|null, "http": {…}|null, "truncated", "certIgnores": [ "fingerprint" ], "software": {…}|null, "runtime": {…}|null, "availability": {…} }` (`http`, `software`, `runtime`, `availability` siehe „Dashboard: Software, Dienste und HTTP-Statistik“ und „Dashboard: Verfügbarkeit der Server“).
- **Zertifikate „nicht mehr überwachen“** (Dashboard-Einstellung, ändert nichts am Server): `PUT /devices/{id}/ops/cert-ignores` `{ "fingerprints": ["sha256-hex", …] }` (≤ 500) → `204`. Ignorierte Zertifikate zählen nicht mehr für `tls.earliestExpiry`/Ampel/`tls_expiring`; abgelaufene, nicht ignorierte bleiben rot. Ein Fingerprint, der nicht mehr gemeldet wird, wird nach 30 Tagen aus der Liste entfernt.
- **Web:** Klick auf die TLS-/Update-/Units-Zeile einer Server-Kachel öffnet eine Detailansicht: Zertifikate (sortiert nach Ablauf, Namen, Aussteller, Quelle certbot/Datei, genutzt von nginx/apache, Ablauf rot/gelb/grün) mit Mehrfachauswahl „Behalten“/„Nicht mehr überwachen“ und für ausgewählte certbot-Zertifikate eine **kopierbare Befehlsliste** zum manuellen Entfernen (`certbot delete --cert-name <Name>` je Zertifikat, danach `nginx -t && systemctl reload nginx` bzw. `apachectl -t && systemctl reload apache2`, Hinweis: vorher prüfen, ob die Webserver-Konfiguration das Zertifikat noch nutzt – `usedBy`); Updates (Filter „nur Sicherheit“, Suche, kopierbar `apt update && apt upgrade` bzw. `apt install --only-upgrade <Pakete>`); fehlgeschlagene Units mit Paket und kopierbaren Befehlen (`systemctl status <unit>`, `journalctl -u <unit> -n 50`, `systemctl reset-failed <unit>`, Deinstallation `apt purge <Paket>` nur als Vorschlag). HTTP-Fehler: Klick auf die 5xx-Angabe öffnet Top-Pfade (Host, Methode, Pfad, Status, Anzahl, zuletzt), die letzten Fehler und die Einträge der Fehlerprotokolle (filterbar nach Quelle). **Datenbank-Last** (Reiter, Klick auf „DB … Verb.“): je Instanz Name, Engine und die Zähler der Kachel („6 Verb. · 15,9 q/s · 1 langsame Abfrage/Min.“), ein Hinweis, wenn `statements.status` nicht `ok` ist (was fehlt und dass es ein optionaler Schritt des Betreibers ist, Betriebshandbuch 15.3 – die Cloud schaltet nichts ein), die lange laufenden Abfragen (Text, Datenbank · Benutzer, Ausführungen, gesamt, längste, Zustand, zuletzt, „läuft gerade“) und – falls aktiv – die teuersten Abfrageformen (Aufrufe, gesamt, Ø, längste, Zeilen). **Prozesse** (Reiter, Klick auf „FPM …“ oder auf CPU/RAM/Load einer Server-Kachel mit Betriebsdaten): Verursacher jetzt (Gruppe mit Art, Benutzer, Prozessen, Programmen; CPU mit Balken = Anteil am ganzen Server, RAM), einzelne Prozesse, Spitzen der letzten 24 h (höchste CPU mit Uhrzeit, Ø CPU, höchster RAM) und die Hauptverursacher je Stunde. **Keine Ausführung aus der Cloud** – nur Anzeige und Befehle zum Kopieren.

Festlegungen von Server und Web (Betriebsdetails):
- **Nutzende Seiten je Zertifikat** (additiv): `tls[].usedIn: [ { "server": "nginx"|"apache2"|null, "config": "/etc/nginx/sites-enabled/example.com", "serverNames": ["example.com"], "active": true } ]` (höchstens 50 je Zertifikat, `serverNames` höchstens 20; Bedeutung siehe „Ergänzungen (Agent, verbindlich)“). `config` muss ein absoluter Pfad sein (sonst Eintrag verworfen); fehlt `active` oder ist es kein `false`, gilt die Seite als aktiv. Leerer `host` → `null`; `since`/`execMainStatus`/`unitFile` dürfen `null` sein.
- **Prüfung (Server)** nachsichtig wie `ops` (nie `422`, `details` ohne Objekt → ignoriert, Stand bleibt; fehlt `details`, bleibt der letzte Stand; eine Meldung ersetzt ihn vollständig): Zertifikate brauchen `notAfter`, `fingerprint` nur als 64 Hex-Zeichen (klein gespeichert, sonst `null`), doppelte Fingerprints einmal, sortiert nach `notAfter`; `names`/`serverNames` nur gültige Hostnamen, `files`/`unitFile`/`config` nur absolute Pfade, `certbotName` `[A-Za-z0-9][A-Za-z0-9._-]{0,199}`, `usedBy` aus `nginx|apache2`. Updates brauchen `package` (`[a-z0-9][a-z0-9+.-]*`, optional `:arch`), Versionen `[A-Za-z0-9.+:~_-]`, Sicherheitsupdates zuerst. Units brauchen einen gültigen Unit-Namen; `packages` nur gültige Paketnamen. `http5xx.top[]` braucht `path`, `status` 500…599 und `count`; `recent[]` `at`, `path`, `status`; Pfade beginnen mit `/` (Query-String und Fragment schneidet der Server zur Sicherheit ab). `errorLog[]` braucht `at` und `message` (≤ 300 Zeichen); der Server entfernt zusätzlich Client-IPs (`client: …`), Zugangsdaten in URLs, `password=`/`token=`/`secret=`/`api_key=`… und `Authorization: …`. Texte nur gültiges UTF-8 ohne Steuerzeichen. Größer als 256 KB → die jeweils größte Liste wird halbiert, bis es passt (`truncated: true`); ebenso bei Überschreiten der Anzahlen.
- **Prüfung `dbLoad`/`processes` (Server)**, ebenso nachsichtig: höchstens 20 Instanzen, je Name (`[a-z0-9][a-z0-9._-]*`, ≤ 100, sonst verworfen) nur einmal; `engine`/`source`/`status` nur aus den Listen, sonst `null`; `statements.top[]` braucht `text`, `calls` ≥ 0 und `totalSeconds` ≥ 0, `running.top[]` `text`, `count`, `totalSeconds` (je höchstens 20); Zeiten in Sekunden 0…10^12 (3 Nachkommastellen); `db`/`user`/`state` ≤ 64 Zeichen, leer → `null`; `runningNow` nur `true`. SQL-Texte ≤ 300 Zeichen; der Server ersetzt zusätzlich verbliebene Zeichenketten in `'…'` (auch offen am Ende), `$…$`-Zeichenketten und alleinstehende Zahlen durch `?`. `processes` braucht `sampledAt` (sonst `null`); `kind` aus `pool|container|unit|user|kernel|other` (sonst `other`); `top[]` braucht `comm` (≤ 32, höchstens 30 Einträge), `groups[]`/`peaks[]` `name` (≤ 128, je höchstens 40), `hourly[]` `hour` (höchstens 25, je höchstens 5 Gruppen); `comms` höchstens 3; fehlende/ungültige CPU- und Byte-Werte → 0. Die Listen zählen für die 256-KB-Grenze mit.
- **Speicherung (Migration `0024_server_ops_details.sql`, keine neue Migration):** `device_ops_details` (letzter Stand je Gerät, `dbLoad`/`processes` im selben JSON), `device_cert_ignores` (Fingerprint, `last_seen_at`). Älter als 24 h gilt der Stand als nicht gemeldet: `GET /devices/{id}/ops` liefert dann `reportedAt: null`, leere Listen, `http5xx: null`, `processes: null` (ebenso vor der ersten Meldung und bei älteren Agents); `certIgnores` immer. `dbLoad`/`processes` erscheinen wie alle Details nur hier – nicht in `GET /dashboard`, nicht auf Displays (`/display/*`), nie in Push/Mail.
- **`PUT /devices/{id}/ops/cert-ignores`** ersetzt die Liste; `fingerprints` Pflicht (Liste, ≤ 500, je 64 Hex-Zeichen, Groß-/Kleinschreibung egal, doppelte einmal), sonst `422`. Neue Einträge gelten ab dem Speichern als gesehen; jede Detail-Meldung, die den Fingerprint enthält, erneuert das. 30 Tage ohne Meldung → entfernt (beim nächsten Detail-Bericht des Geräts und im Job `metrics.rollup`). Agent-Token → `403`, fremdes Gerät → `404`.
- **Wirkung im Dashboard:** `ops.tls` zusätzlich `ignored` (Anzahl ignorierter, gemeldeter Zertifikate; nur angemeldet, nicht auf Displays). `certificates` zählt die Ignorierten nicht mit. Liegt das gemeldete `earliestExpiry` vor dem frühesten ignorierten Zertifikat, bleibt es; sonst gilt das früheste übrige Zertifikat aus den Details (keines → `earliestExpiry`/`daysLeft`/`domain` `null`, keine Warnung). Displays zeigen nur die so berechneten Zähler (`certificates`, `daysLeft`) und `alerts`. Push/Mail gibt es für Betriebsdaten nicht; die Details erscheinen nirgends außer in `GET /devices/{id}/ops`.
- **Web – Befehle zum Kopieren** werden nur aus geprüften Namen gebaut (Zertifikatsname `[A-Za-z0-9][A-Za-z0-9._-]*`, Paket wie oben, Unit-Name wie oben, Dateipfade nur `/[A-Za-z0-9._/@+-]`, ohne `..`) und immer in einfache Anführungszeichen gesetzt; andere Namen → kein Befehl, Hinweis statt dessen. **Lösch-Befehle** (certbot bzw. Datei) nur, wenn keine aktive Seite (`usedIn[].active`) das Zertifikat nutzt, sonst „Wird noch von … genutzt – erst dort ein anderes Zertifikat eintragen“. Für Datei-Zertifikate zuerst `grep -rln '<Datei>' /etc/apache2 /etc/nginx`, dann nur ein Vorschlag zum Verschieben (kein `rm`); vor jedem Neuladen `nginx -t`/`apachectl -t` (`&&`), nie `--deploy-hook` mit Reload.

### Dashboard: Software, Dienste und HTTP-Statistik
Weitere Teile der Betriebsdetails (Agent ≥ dieser Version, **nur lesend**, nur für den Eigentümer über `GET /devices/{id}/ops`, nie auf Displays, nie in Push/Mail). Nachsichtig geprüft wie `ops.details` (Unplausibles fällt weg, nie `422`, Texte/Listen begrenzt, zu groß → größte Listen gekürzt, `truncated: true`).
- **`ops.software`** (installierte Software; ermittelt beim Start des Agents und alle 6 h, gemeldet bei Änderung, unverändert alle 24 h; ≤ 384 KB, fehlt = unverändert; älter als 3 Tage gilt als nicht gemeldet):
```json
"software": { "collectedAt": "…", "os": { "name": "Debian GNU/Linux 12 (bookworm)", "id": "debian", "versionId": "12", "codename": "bookworm" },
  "kernel": "6.1.0-27-amd64", "rebootRequired": true, "rebootPackages": ["linux-image-6.1.0-28-amd64"], "plesk": "18.0.65 Debian 12.0 …"|null,
  "webServers": [ { "name": "apache2|nginx", "version": "2.4.62-1~deb12u2", "package": "apache2-bin", "running": true,
                    "modules": [ { "name": "rewrite", "source": "enabled|builtin|dynamic" } ] } ],                       // Module ≤ 300
  "php": [ { "version": "8.2", "flavor": "debian|plesk|alt", "path": "/etc/php/8.2", "package": "php8.2-common", "packageVersion": "8.2.26-1~deb12u1",
             "sapis": [ { "name": "cli|fpm|apache2|cli/fpm", "extensions": ["mysqli", "opcache"] } ] } ],              // ≤ 40 Versionen, ≤ 200 Erweiterungen je SAPI
  "databases": [ { "instance": "mysql-default", "engine": "mariadb", "version": "10.11.9",
                   "plugins": [ { "name": "server_audit", "version": "2.4", "type": "AUDIT" } ],                           // MySQL/MariaDB, aktive, ohne INFORMATION SCHEMA
                   "extensions": [ { "database": "shop", "name": "postgis", "version": "3.5.0" } ], "error": null } ],    // PostgreSQL, je Datenbank (≤ 50 Datenbanken)
  "containers": { "docker": "5:27.3.1-1~debian.12~bookworm", "containerd": "1.7.22-1", "podman": null } | null,
  "runtimes": [ { "name": "node|python3|java|go", "version": "…", "source": "nodejs|/usr/local/go" } ],
  "keyPackages": [ { "name": "openssl", "version": "3.0.15-1~deb12u1" } ],                                              // wichtige Pakete, ≤ 500
  "apps": [ { "category": "mail|cache|proxy|security|tls|dns|files|backup|panel|search|monitoring|runtime", "name": "Postfix", "version": "3.7.11-0+deb12u1",
              "source": "postfix"|"/root/.acme.sh", "extensions": ["npm@10.8.2"], "extensionsLabel": "globale Module"|null, "extensionsTotal": 1 } ],    // ≤ 150, Erweiterungen ≤ 300
  "packages": [ { "name", "version" } ], "packagesTotal": 1843, "truncated": false }                                    // alle installierten (dpkg), ≤ 5000
```
  **Quellen (Agent):** nur Dateien: `/var/lib/dpkg/status` (installierte Pakete), `/etc/os-release` (nur die vier Felder), `/proc/sys/kernel/osrelease`, `/run/reboot-required(.pkgs)`, `/usr/local/psa/version`; Apache: `mods-enabled/*.load`; nginx: Version und einkompilierte Module aus der Programmdatei (die Zeichenkette „configure arguments:“, die `nginx -V` ausgibt – nginx wird nicht ausgeführt), dynamische aus `modules-enabled/*.conf`; PHP: Debian `/etc/php/<Version>/<SAPI>/{php.ini,conf.d/*.ini}` (nur SAPIs mit installiertem Paket), Plesk `/opt/plesk/php/<Version>/etc/{php.ini,php.d}`, TuxCare/CloudLinux `/opt/alt/phpNN/etc/{php.ini,php.d}` – nur die Zeilen `extension=`/`zend_extension=` (fest einkompilierte Erweiterungen erscheinen daher nicht; bewusst kein `php -m`, das den Interpreter samt Erweiterungen starten würde). Datenbanken über die bestehenden Anmeldungen, nur `SELECT` auf `information_schema.PLUGINS` bzw. `pg_database`/`pg_extension`. **`apps`**: weitere wichtige Software je Kategorie aus dpkg (nur installierte; z. B. Postfix/Exim/Dovecot/Rspamd/SpamAssassin, Redis/Valkey/Memcached/RabbitMQ, HAProxy/Varnish/Traefik, OpenSSH/fail2ban/ufw/nftables/CrowdSec/imunify*, OpenSSL/certbot, BIND/Unbound, Samba/ProFTPD/Pure-FTPd/vsftpd/NFS, restic/Borg, Plesk/Webmin, Elasticsearch/OpenSearch, Node/Python/Ruby/Perl/Java/Go) bzw. Datei (Traefik-Programm, acme.sh: nur `VER=` aus `/root/.acme.sh/acme.sh`, `/usr/local/go/VERSION`). Erweiterungen nur aus lesbaren Dateien: globale Node-Module (`/usr/{local/,}lib/node_modules/*/package.json`: name/version), systemweit per pip installierte Python-Pakete (Namen der `*.dist-info`/`*.egg-info` unter `/usr/local/lib/python3*`), aktive fail2ban-Jails (Abschnittsnamen mit `enabled = true` aus `jail.conf`, `jail.d`, `jail.local`), Redis-Module (Dateiname aus `loadmodule`, ohne Argumente), Plesk-Erweiterungen (`/usr/local/psa/admin/plib/modules/*/meta.xml`: id/version). Keine Konfigurationsinhalte, nur Namen und Versionen.
  `GET /devices/{id}/ops` liefert `software` **ohne** `packages` (dazu `reportedAt`); die vollständige Liste gibt es getrennt: `GET /devices/{id}/ops/packages` (Eigentümer; Agent-Token → `403`, fremd → `404`) → `{ "reportedAt"|null, "packages": [ { "name", "version" } ], "total", "truncated" }`.
- **`ops.runtime`** (was läuft; alle 5 min ermittelt, gemeldet bei Änderung frühestens 5 min nach der letzten Meldung – Speicher und Timer-Zeiten zählen dabei nicht als Änderung –, sonst alle 30 min; ≤ 192 KB, fehlt = unverändert, älter als 24 h gilt als nicht gemeldet):
```json
"runtime": { "collectedAt": "…",
  "services": [ { "unit": "nginx.service", "description": "…", "sub": "running", "since": "…", "mainPid": 700, "memoryBytes": 52428800|null,
                  "restarts": 2|null, "enabled": "enabled|static|…" } ],                                                // laufende Dienste, ≤ 300
  "timers": [ { "unit": "certbot.timer", "description": "…", "activates": "certbot.service", "active": true, "next": "…"|null, "last": "…"|null } ], // ≤ 100
  "ports": [ { "proto": "tcp|udp", "address": "0.0.0.0", "port": 443, "pid": 700|null, "process": "nginx", "user": "root",
               "kind": "unit|container|pool|user|kernel|other"|null, "group": "nginx.service" } ],                       // ≤ 200
  "containers": [ { "engine": "docker|podman|lxc", "name": "shop-web-1", "image": "ghcr.io/example/shop:2.4.1", "state": "running|paused|restarting|exited|dead|created|stopped",
                    "health": "healthy"|null, "startedAt": "…", "finishedAt": "…"|null, "exitCode": 137|null, "restartCount": 3,
                    "composeProject": "shop"|null, "composeService": "web"|null, "ports": [ { "containerPort": 80, "hostPort": 8080, "proto": "tcp|udp|sctp" } ] } ], // ≤ 200, Ports ≤ 20
  "truncated": false }
```
  **Quellen (Agent):** `systemctl show` (feste Eigenschaften, nur lesend) für laufende Dienste und alle Timer; Ports aus `/proc/net/{tcp,tcp6,udp,udp6}` – nur TCP `LISTEN` und nicht verbundene UDP-Sockets, **nur die Bind-Adresse, nie Gegenstellen** –, Prozess über die Socket-Inode in `/proc/<pid>/fd`, Gruppe wie bei `processes` (keine Befehlszeilen); Container: Docker aus `/var/lib/docker/containers/<id>/config.v2.json` (nur Name, Abbild, Zustand, Zeiten, Neustarts, von den Labels nur `com.docker.compose.project`/`service`, veröffentlichte Ports ohne Host-IP – bei gestoppten aus `hostconfig.json`; Umgebung, Befehl, Mounts, übrige Labels werden nicht übernommen), Podman (rootful) aus `/var/lib/containers/storage/overlay-containers/containers.json` (Name, Abbild; läuft = Prozess in `libpod-<id>.scope`, sonst `stopped`), LXC aus `/var/lib/lxc/<Name>/config` (Name, Distribution aus `lxc.include`; läuft = Prozess in `lxc.payload.<Name>`). Ports in Containern mit eigenem Netzwerk-Namensraum erscheinen über `docker-proxy`.
- **`ops.details.http`** (HTTP-Statistik der letzten 24 h, mit den Details gemeldet; ergänzt `http5xx`):
```json
"http": { "source": "nginx|apache", "windowHours": 24, "total": 200229,
  "counts": { "2xx": 182340, "3xx": 12034, "404": 5230, "401_403": 412, "429": 37, "499": 88, "4xx": 21, "500": 14, "502": 41, "503": 3, "504": 9, "5xx": 0 },
  "hosts": [ { "host": "shop.example.org"|null, "total": 120000, "counts": { … } } ],                                   // ≤ 50, nach Anfragen
  "hourly": [ { "hour": "…", "total": 8123, "err4xx": 210, "err5xx": 3 } ],                                             // ≤ 25, älteste zuerst
  "top": [ { "host", "method", "path", "status": 404, "count": 1200, "lastAt": "…" } ],                                  // 4xx (auch 499), ≤ 100
  "recent": [ { "at": "…", "host", "method", "path", "status": 401 } ] }                                                // 4xx ohne 404, ≤ 100, neueste zuerst
```
  Aus denselben Zugriffsprotokollen wie Anfragen/s und `http5xx` (nur neu Geschriebenes; bei sehr viel neuem Text nur das Ende, gezählt werden die gelesenen Zeilen). `4xx`/`5xx` = übrige Status der Klasse, 1xx zählen zu `2xx`. Host aus dem Protokollnamen (Plesk je Domain) bzw. dem vhost-Format (`host:port` am Zeilenanfang), sonst `null`. **Pfade ohne Query-String, keine Client-IP, kein Benutzer, kein Referer, kein User-Agent.** Der Server bildet `total` als Summe von `counts` und nimmt in `top`/`recent` nur Status 400–499 an.
- **Web:** Reiter „Dienste“ (fehlgeschlagene Units wie bisher, darunter „Was läuft“ mit Umschalter Dienste/Timer/Ports/Container und Suche), „Software“ (Überblick, Webserver mit Modulen, PHP mit gemeinsamen und SAPI-spezifischen Erweiterungen, Datenbanken, wichtige Pakete; „Paketliste laden und durchsuchen“ ruft `…/ops/packages`), „HTTP-Fehler“ zusätzlich mit Kennzahlen, Statusgruppen, Verlauf je Stunde, Tabelle je Site und häufigsten/letzten 4xx. „Neustart nötig“ auf der Kachel öffnet „Software“.

### Dashboard: Verfügbarkeit der Server
Maßgeblich ist die Sicht der Cloud: Jeder Heartbeat setzt `devices.last_seen_at`. Liegen zwischen zwei Heartbeats eines **Servers** (Geräteart `server`; PCs schlafen und werden nicht erfasst) mehr als **90 s** (mehr als drei Takte à 20 s plus Spielraum), war er in dieser Zeit nicht erreichbar: Der Ausfall wird beim ersten Kontakt danach gespeichert (Beginn = letzter Kontakt davor, Ende = erster Kontakt danach). **Ursache (geschätzt):** Startzeit des Rechners weicht um mehr als 120 s von der vorigen ab (ohne vorige: liegt nach dem letzten Kontakt) → `reboot` („Neustart“); sonst Startzeit des Agents geändert (> 5 s bzw. nach dem letzten Kontakt) → `agent_restart` („Agent neu gestartet“); sonst `network` („Verbindung unterbrochen“). Ein **laufender** Ausfall (seit `last_seen_at`, länger als 90 s) wird beim Lesen ergänzt (`ongoing: true`, `endedAt`/`cause` `null`). Aufbewahrung 365 Tage (`metrics.rollup`). Gezählt wird ab `trackingSince` (erster Heartbeat nach Einführung bzw. der Kontakt davor). Der bisherige Online-Stand (`online` = Kontakt in den letzten 180 s) und die Displays bleiben unverändert; neue Push-/Mail-Hinweise gibt es nicht.
- **Heartbeat (Agent → Server):** zusätzliches Feld `connectivity` (jeder Heartbeat, klein):
```json
"connectivity": { "bootTime": "…", "agentStartedAt": "…",
  "failures": { "windowHours": 24, "total": 7, "byKind": { "timeout": 4, "dns": 1, "refused": 0, "reset": 2, "tls": 0, "http5xx": 0, "other": 0 },
                "lastAt": "…"|null, "lastKind": "timeout"|null,
                "lastStreak": { "from": "…", "to": "…", "attempts": 5, "kind": "timeout" }|null } | null }
```
  `failures`: fehlgeschlagene Versuche des Agents, die Cloud zu erreichen (Heartbeat, Einstellungen laden) der letzten 24 h je Art – Zeitlimit, DNS, Verbindung abgelehnt/abgebrochen, TLS, HTTP 5xx der Cloud, sonstige; Antworten der Cloud wie 401/404/422 zählen nicht. Nur im Speicher des Agents, gemeldet mit dem nächsten erfolgreichen Heartbeat (so ist auch eine wackelige Verbindung ohne Ausfall sichtbar); Fehlermeldungen selbst verlassen den Rechner nicht. `lastStreak` = letzte abgeschlossene Folge von Fehlschlägen. Ohne `connectivity` (ältere Agents) gilt die Startzeit aus `metrics.uptimeSeconds`. Unplausible Zeiten (vor 2000, mehr als 1 Tag in der Zukunft) fallen weg.
- **`GET /devices/{id}/ops` → `availability`:**
```json
"availability": { "checkedAt": "…", "tracked": true, "gapSeconds": 90, "trackingSince": "…"|null, "lastSeenAt": "…"|null,
  "online": true, "onlineSince": "…"|null, "sinceTrackingStart": false, "offlineSince": "…"|null, "bootTime": "…"|null, "agentStartedAt": "…"|null,
  "windows": { "h24": { "availabilityPercent": 98.889|null, "outages": 2, "downtimeSeconds": 960, "coveredSeconds": 86400 }, "d7": { … }, "d30": { … } },
  "lastOutage": { "startedAt": "…", "endedAt": "…"|null, "durationSeconds": 960, "cause": "reboot|agent_restart|network"|null, "ongoing": false } | null,
  "outages": [ … ],                                                                                                     // neueste zuerst, ≤ 50 (+ laufender)
  "agentFailures": { … wie connectivity.failures … } | null }
```
  `availabilityPercent` = 100 × (1 − Ausfallzeit / erfasste Zeit) im Fenster (überlappende Ausfälle zählen einmal; erfasst = ab `trackingSince`), 3 Nachkommastellen; `null` ohne erfasste Zeit. `onlineSince` = Ende des letzten Ausfalls bzw. `trackingSince` (`sinceTrackingStart: true` → „mindestens seit“).
- **`GET /dashboard` (nur angemeldet, nicht auf Displays):** je Server zusätzlich `connectivity: { "onlineSince", "sinceTrackingStart", "offlineSince", "lastOutage", "outages24h", "downtime24hSeconds", "availability24h" } | null` (`null` für PCs). `GET /display/dashboard` übernimmt das Feld nicht (Positivliste des DisplayPresenter).
- **Web:** Kachel des Eigentümers „online seit 30 Min.“ in der Unterzeile (Tooltip: letzter Ausfall), Kennzeichen „2 Ausfälle 24 h“ (öffnet „Verfügbarkeit“); Reiter „Verfügbarkeit“ mit Zustand, Laufzeit von Server und Agent, Verfügbarkeit 24 h/7 d/30 d, letztem Ausfall, Liste der Ausfälle und den Verbindungsfehlern laut Agent.

### Dashboard: Systemzustand
Weitere Betriebsdetails (nur lesend, nur für den Eigentümer über `GET /devices/{id}/ops`, nie auf Displays; Push/Mail nur der Alarm bei RAID/SMART, s. u.). Nachsichtig geprüft (Unplausibles fällt weg, nie `422`).
- **`ops.details.system`** (Agent, alle 5 min; SMART alle 6 h, Kernel/Zeit/Cron/SSH alle 15 min):
```json
"system": { "checkedAt": "…",
  "raid": [ { "name": "md1", "level": "raid1", "state": "active|inactive", "devices": ["nvme1n1p3", "nvme0n1p3 (ausgefallen)"], "status": "_U",
              "degraded": true, "syncAction": "resync|recovery|check|reshape|repair"|null, "syncPercent": 42.5|null,
              "sizeBytes": 965467456000|null } ],      // /proc/mdstat (nutzbare Größe aus den 1-KiB-Blöcken, sonst /sys/block/mdX/size × 512), ≤ 32
  "disks": [ { "device": "/dev/sda", "type": "sat", "model": "WDC WD40EFRX", "passed": true|null, "standby": false, "temperatureC": 34,
               "reallocated": 0, "pending": 0, "uncorrectable": 0, "percentUsed": 7|null, "mediaErrors": 0|null, "powerOnHours": 31000, "sizeBytes": 4000787030016|null } ], // ≤ 32, ohne Seriennummer
  "blocks": [ { "name": "nvme0n1", "kind": "nvme|scsi|virtio|mmc|raid|lvm|crypt|dm", "model": "…"|null, "sizeBytes": 1000204886016, "rotational": false|null } ], // ≤ 64
  "filesystems": [ { "mount": "/", "fsType": "ext4|xfs|…|network", "device": "vg0-root"|null, "totalBytes": 0, "usedBytes": 0 } ],          // ≤ 50
  "disksAt": "…"|null,
  "kernel": { "windowHours": 24, "counts": { "oom": 2, "segfault": 1, "io": 0, "fs": 0, "ata": 0 },
              "recent": [ { "at": "…", "kind": "oom|segfault|io|fs|ata", "subject": "php-fpm8.2" } ] } | null,                    // ≤ 50; nur Prozessname bzw. Gerät
  "timeSync": { "source": "timesyncd|chrony|ntp|none", "synchronized": true, "ntpEnabled": true, "offsetSeconds": 0.0035 } | null,
  "cron": [ { "file": "/etc/cron.d/certbot", "user": "root", "schedule": "0 */12 * * *" } ],                                // ≤ 300, nie der Befehl
  "mailQueue": { "mta": "postfix|exim", "total": 12, "active": 2|null, "deferred": 10|null, "hold": 0|null } | null,
  "ssh": { "windowHours": 24, "failed": 312, "invalidUsers": 120, "accepted": 4 } | null,
  "fail2ban": [ { "jail": "sshd", "currentlyBanned": 3, "totalBanned": 41, "currentlyFailed": 1, "totalFailed": 900 } ],  // ≤ 50, keine Adressen
  "truncated": false }
```
  **Größen und Dateisysteme:** `blocks` stammt aus `/sys/block/<Gerät>/size` (immer 512-Byte-Einheiten) für `nvme*n*`, `sd*`, `vd*`, `xvd*`, `mmcblk*` (physisch: `nvme`, `scsi` = SATA/SAS/USB, `virtio`, `mmc`) sowie `md*` (`raid`) und `dm-*` (`lvm`, `crypt`, sonst `dm`; Name aus `dm/name`); `loop`, `ram`, `zram`, `sr`, `fd`, `nbd`, Partitionen und Geräte der Größe 0 fehlen. `disks[].sizeBytes` kommt aus `blocks` (`/dev/nvme0` = Summe der Namensräume), sonst aus `smartctl` (`user_capacity`). `filesystems` übernimmt die Dateisysteme der Metriken (Mountpunkt, Typ, Größe, belegt) und ergänzt das Gerät nur als Name ohne `/dev/` und `mapper/`; Netzlaufwerke und Storage Boxen (CIFS, NFS, SSHFS, WebDAV …) erscheinen ausschließlich mit `fsType: "network"` und `device: null` – nie Host, Freigabe oder Quelle. Der Server prüft Namen, Arten und Typen gegen eine Positivliste (`kind` ∈ obige Liste, Typ `^[a-z0-9][a-z0-9._+-]{0,23}$`, Größen ≥ 1, `usedBytes` ≤ `totalBytes`), Unplausibles fällt weg. Rechte wie alle Systemdaten: `dashboard.ops.system`.
  **Quellen (Agent, feste Argumente, Zeitlimit, nie über eine Shell):** `/proc/mdstat`; `smartctl --scan -j` und je Gerät `smartctl -H -A -j -n standby <Gerät>` (schlafende Platten werden nicht geweckt; Seriennummer/WWN werden nicht übernommen); `journalctl -k --since=-24h -o short-unix` (OOM-Kill, segfault, `I/O error, dev …`, EXT4/BTRFS-`error (device …)`, XFS-Korruption/Abschaltung, ATA-Fehler – gemeldet nur Art, Zeit und Prozessname bzw. Gerät, nie die Meldung); `timedatectl show` und `timedatectl timesync-status` bzw. `chronyc -c tracking` (nur Synchronisiert/Abweichung, keine Server-Namen/Adressen); `/etc/crontab`, `/etc/cron.d/*`, `/var/spool/cron/crontabs/*`, `/etc/cron.{hourly,daily,weekly,monthly}/*` (nur Zeitplan, Benutzer, Datei – Variablen und Befehle werden übergangen; einen Exit-Status schreibt cron nicht ins Journal, er fehlt daher); `postqueue -j` (nur `queue_name` gezählt) bzw. `exim -bpc`; `journalctl -u ssh.service -u sshd.service --since=-24h -o cat` (nur gezählt); `fail2ban-client status [<Jail>]` (nur die Zähler, nie die Liste gebannter Adressen).
- **`ops.storage`** (Kurzfassung im seltenen `ops`, bei Änderung sofort): `{ "raidDegraded": ["md1"], "smartFailing": ["sda"] }`. Dashboard des Eigentümers: `ops.storage`, Warnungen `raid_degraded`/`smart_failing` (Kachel rot). **Alarm** über den bestehenden Weg (Notifier wie „Server-Backup überfällig“): „RAID md1 degradiert“ (kritisch, entprellt 6 h je Array) bzw. „Datenträger sda: SMART-Fehler“ (Warnung, entprellt 24 h) – im Text nur Server, Array bzw. Gerät. Displays: unverändert (die Warnungen gehören nicht zu ihrer Positivliste).
- **Ende der Unterstützung (`eol`, Server):** statische Tabelle im Repository (`server/src/Metrics/EolTable.php`, Stand 2026-11: Debian/Ubuntu, PHP, PostgreSQL, MariaDB, MySQL, Node.js, Python) gegen den Software-Bestand (OS, PHP-Versionen, Datenbank-Versionen bzw. Pakete, Node/Python). `GET /devices/{id}/ops` → `"eol": [ { "product": "php", "label": "PHP 8.1", "cycle": "8.1", "source": "/etc/php/8.1", "eol": "2025-12-31", "daysLeft": -312, "level": "expired|soon|ok", "via": "Debian 13"|null, "upstreamEol": "2026-04-30"|null } ]` (früheste zuerst; `soon` = höchstens 90 Tage). Dashboard: `ops.eol` (nur `expired`/`soon`) und Warnung `eol`. Maßgeblich ist das Ende der Hersteller-Sicherheitsupdates (Debian/Ubuntu: LTS). Ausnahme: Pakete, die Debian selbst in dieser Version ausliefert (`DEBIAN_SHIPS`, z. B. nodejs 20 in Debian 13, php8.2 in Debian 12) und deren Paketversion keine Fremdquelle erkennen lässt (NodeSource, PGDG, Sury, MariaDB-Repo; Plesk-/alt-PHP), zählen bis zum Ende des Debian-Releases – dann `via` = „Debian N“ und `upstreamEol` = Hersteller-Ende.
- **Änderungsverlauf (`changes`, Server):** beim Speichern von `software` bzw. `runtime` der Unterschied zum vorigen Stand: `package_added|package_removed|package_changed` (nicht bei gekürzter Paketliste), `container_added|container_removed|container_image` (Engine:Name), `service_added|service_removed` (nur Dienste mit `enabled`; die erste Meldung ist der Ausgangsstand). `GET /devices/{id}/ops` → `"changes": [ { "at", "kind", "name", "old", "new" } ]` (neueste 300). Höchstens 500 je Meldung und 2000 je Gerät, 90 Tage aufbewahrt (`metrics.rollup`).
- **Domain-Ablauf (`domains`, Server):** Job `domains.check` (Queue `maintenance`, täglich 05:10 UTC) sammelt die registrierbaren Domains (eTLD+1, kleine Liste mehrteiliger Endungen wie `co.uk`; ohne IPs, `.local`/`.lan`/`.internal`, Storage-Box-Hosts) aus den Zertifikatsnamen und Hosts der HTTP-Statistik aller aktiven Server und fragt je Domain höchstens einmal am Tag per RDAP (IANA-Bootstrap `data.iana.org/rdap/dns.json`, eine Woche zwischengespeichert; nur `https`, Zeitlimit 10 s, höchstens 200 Abfragen je Lauf) das Ereignis `expiration` ab; Tabelle `domain_expiry` (öffentliche Angaben, je Domain einmal für alle Nutzer, nach 30 Tagen ohne Meldung entfernt). `GET /devices/{id}/ops` → `"domains": [ { "domain", "expiresAt"|null, "daysLeft"|null, "level": "expired|soon|ok|unknown", "checkedAt", "error"|null } ]` (`soon` = höchstens 30 Tage). Dashboard: `ops.domains` (nur `soon`/`expired`), Warnung `domain_expiring`.
- **Web:** Reiter „System“ (Datenträger, Kernel-Fehler, Zeit und Mail, Sicherheit mit SSH/fail2ban, Cron) und „Änderungen“ (je Meldung, Filter Pakete/Container/Dienste, Suche); „Software“ zeigt die Unterstützung (EOL), „Zertifikate“ die Domain-Registrierungen. Kennzeichen der Kachel (nur Eigentümer): „RAID md1 degradiert“, „SMART: sda“ (→ System), „EOL: 2 abgelaufen“ (→ Software), „Domain example.org: 9 T.“ (→ Zertifikate). Eine Erkennung von Angriffen aus den Zugriffsprotokollen gibt es bewusst nicht.

### Datenbanken (MySQL/MariaDB/PostgreSQL auf Servern)
Grundsatz [E]: Der Agent **liest** Datenbanken nur (`mysqldump --single-transaction`, `pg_dump`/`pg_dumpall --globals-only`) und schreibt **niemals** hinein; es gibt keine Wiederherstellungsfunktion – Dumps werden im Web als `.sql` heruntergeladen und von Hand eingespielt. Nur MySQL, MariaDB und PostgreSQL [E].

**Erkennung (Agent):** Instanzen über Dienste/Sockets/Ports (`/run/mysqld/mysqld.sock`, `/var/run/mysqld`, `127.0.0.1:3306`; PostgreSQL über `pg_lsclusters` bzw. Sockets in `/var/run/postgresql`). Zugangsdaten automatisch in dieser Reihenfolge: MySQL/MariaDB – root über Unix-Socket ohne Passwort, `/etc/mysql/debian.cnf`, Plesk `/etc/psa/.psa.shadow` (Benutzer `admin`), `/root/.my.cnf`; PostgreSQL – Systembenutzer `postgres` (peer). Sonst manuell im Web (siehe unten). Bestand wird beim Start, nach jedem Backup und per Befehl `db_scan` gemeldet.

**DbInventory** (vom Agent gemeldet, vom Server gespeichert):
```json
{ "scannedAt": "…", "instances": [ {
    "id": "mysql-default",                       // stabil: <engine>-<port|socket-name|cluster>
    "engine": "mysql|mariadb|postgresql", "version": "10.11.6", "endpoint": "/run/mysqld/mysqld.sock",
    "credentialSource": "socket|debian.cnf|plesk|my.cnf|peer|manual|none", "error": null,
    "databases": [ { "name": "wordpress", "sizeBytes": 123, "tables": [ { "name": "wp_posts", "kind": "table|view", "engine": "InnoDB", "rows": 1234, "sizeBytes": 456 } ] } ] } ] }
```
Systemdatenbanken (`information_schema`, `performance_schema`, `sys`, `mysql` → nur Struktur+Inhalt von `mysql` als eigene Datei, `template0/1`) erscheinen mit `"system": true`.

**Einstellungen** `settings.databases` (optional, Standard unten; ersetzt das bisherige `databaseDumps`, das als `enabled` weiter angenommen wird):
```json
{ "enabled": true, "defaultMode": "full",
  "instances": { "mysql-default": { "enabled": true } },
  "rules": [ { "instance": "mysql-default", "database": "logs", "table": null, "mode": "full|structure|skip", "contentEveryDays": 7 } ] }
```
- Auflösung je Tabelle: Regel für die Tabelle → Regel für die Datenbank (`table: null`) → `defaultMode`. Neue Datenbanken/Tabellen fallen automatisch unter `defaultMode` (Standard `full`) [E].
- `mode`: `full` = Struktur + Inhalt, `structure` = nur Struktur (`--no-data` bzw. `--schema-only`), `skip` = gar nicht. `contentEveryDays` (1…365, nur bei `full`): Inhalt nur, wenn der letzte Dump mit Inhalt dieser Tabelle mindestens so alt ist, sonst nur Struktur. Höchstens 2000 Regeln.
- **Intervall der Tabelle richtet sich nach der Datenbank** [E]: Die Datenbank hat ein wirksames Inhalts-Intervall `D` (Datenbankregel `contentEveryDays`, ohne Intervall = jedes Backup, gerechnet als `D = 1`). Eine Tabellenregel mit `full` darf nur `contentEveryDays: null` („Immer“ = bei jedem Inhalts-Dump der Datenbank) oder ein **Vielfaches von `D` größer `D`** haben (bei `D = 7`: 14, 21, 28 …; höchstens 365), sonst `422` am Feld `settings.databases.rules.<i>.contentEveryDays`. Ausführung: Eine Tabelle bekommt Inhalt nur in Läufen, in denen ihre Datenbank Inhalt bekommt, und zusätzlich nur, wenn ihr letzter Inhalts-Dump mindestens `contentEveryDays − D/2` Tage zurückliegt (Toleranz gegen Zeitversatz der Läufe) – so laufen Tabelle und Datenbank im gleichen Takt. Ändert sich `D`, werden nicht mehr passende Tabellenwerte beim Speichern abgelehnt (Web bietet nur passende an).

**Ablauf beim Backup:** je Datenbank ein Dump, direkt in restic gestreamt (`restic backup --stdin-from-command --stdin-filename /luma-db/<instance>/<database>.sql --tag luma-db --tag db:<instance>/<database>`), ohne Zwischendatei; je Instanz zusätzlich Rollen/Benutzer (`/luma-db/<instance>/_globals.sql`). Ergebnis je Datenbank im Lauf-`summary.databases` (`[{instance, database, bytes, tablesFull, tablesStructure, skipped, error}]`). Fehler einer Datenbank → Lauf `warning`, übrige laufen weiter. Aufbewahrung gilt je Datei (prune gruppiert nach Pfaden).

**Endpunkte:**
- `PUT /agent/databases` (Agent) `DbInventory` → `204`
- `GET /devices/{id}/databases` → `{ "inventory": DbInventory|null, "settings": {…databases}, "lastContentDump": { "<instance>/<db>/<table>": "…" } }`
- `POST /devices/{id}/databases/scan` → `202` (Befehl `db_scan`)
- `PUT /devices/{id}/databases/credentials` `{ "instance": "…", "user": "…", "password": "…" }` → `204` (mit KEK verschlüsselt gespeichert, Agent erhält sie über `/agent/config` → `dbCredentials: [{instance,user,password}]`; nur mit Nutzer-Sitzung; `DELETE …/credentials?instance=…` entfernt). Empfehlung im Web: einen nur lesenden Benutzer anlegen.
- `GET /devices/{id}/database-dumps` (Unlock nötig wie Snapshots) → `{ "dumps": [ { "instance", "database", "snapshotId", "time", "bytes" } ] }` neueste zuerst; Download über `GET /devices/{id}/snapshots/{snapshotId}/download?path=/luma-db/<instance>/<database>.sql`.

Festlegungen des Webs (so schreibt und liest die Oberfläche die Felder; Server und Agent sollen es genauso auslegen):
- `settings.databases.instances`: Eine Instanz **ohne** Eintrag gilt als eingeschaltet (Standard `{}`); das Web schreibt nur Einträge mit Abweichung (`{ "enabled": false }`). `enabled: false` (Datenbanken ganz aus) und ausgeschaltete Instanzen überstimmen alle Regeln – es wird nichts gesichert.
- `rules`: Das Web sendet nur minimale Regeln (keine, die nur den Wert der Datenbank bzw. von `defaultMode` wiederholt; eine Tabellenregel schlägt die Datenbankregel auch bei `skip`) und immer alle fünf Felder, `table: null` für Datenbankregeln und `contentEveryDays: null` ohne Intervall (und bei `structure`/`skip`). `defaultMode` kennt kein Intervall. Bei `full` ohne `contentEveryDays` wird der Inhalt bei jedem Backup gesichert. Regeln für Instanzen/Datenbanken/Tabellen, die es nicht mehr gibt, bleiben erhalten, bis der Nutzer sie im Web aufräumt.
- `databaseDumps` (älteres Feld) wird vom Web mit `databases.enabled` im Gleichklang gesendet, solange die Einstellungen es enthalten; maßgeblich ist `databases.enabled`.
- `POST …/databases/scan` antwortet `202` ohne Inhalt; das Web fragt danach alle 3 s `GET …/databases` ab, bis `inventory.scannedAt` neuer ist als vorher (höchstens 150 s). Nach dem Speichern von Zugangsdaten stößt das Web ein erneutes Einlesen an. Offline-Gerät: `409 device_offline` (das Web sperrt den Knopf schon vorher).
- `lastContentDump`-Schlüssel: `<instance>/<database>/<table>`; das Web zeigt daraus „Inhalt zuletzt …“ und „nächster ab …“: der nächste Inhalts-Dump einer Tabelle ist der früheste Inhalts-Lauf ihrer Datenbank (Takt `D` ab dem jüngsten `lastContentDump` irgendeiner Tabelle der Datenbank), an dem `letzter + contentEveryDays − D/2` erreicht ist; bei „Immer“ (`null`) gilt `contentEveryDays = D`.
- Intervall (Web): Bei der Datenbank ist `contentEveryDays` frei (1…365; Auswahl „Bei jedem Backup“, 2, 3, 7, 14, 30, 60, 90, 180, 365 oder „Anderer Wert …“). Bei einer Tabelle mit `full` bietet das Web nur „Immer (mit der Datenbank)“ (`null`) und Vielfache von `D` größer `D` bis 365 an (bei `D = 1`: 2, 3, 4, 5, 6, 7, 14, 21, 30, 60, 90, 180, 365; sonst die ersten 12 Vielfachen, Vielfache nahe 30/60/90/180/365 und das größte Vielfache ≤ 365). `D` ist `contentEveryDays` der Datenbankregel; ist der wirksame Modus der Datenbank nicht `full` (auch der Standard) oder fehlt das Intervall, gilt `D = 1`. Eine Tabellenregel, die nur den Wert ihrer Datenbank wiederholt, sendet das Web nicht.
- Ändert der Nutzer `D`, rundet das Web **nichts stillschweigend**: Nicht mehr passende Tabellenwerte werden in der Zeile als „Passt nicht mehr zum Datenbank-Intervall (alle D Tage) – bitte neu wählen“ markiert, die Datenbank-Zeile zeigt die Anzahl samt Knopf „Auf passende Werte runden“ (aufs nächste Vielfache von `D` aufrunden, höchstens 365; passt keines, „Immer“), und das Speichern wird im Browser verhindert, bis alles passt. Die Mehrfachaktion für gefilterte Tabellen bietet nur Werte an, die für alle betroffenen Datenbanken passen (Vielfache ihres kleinsten gemeinsamen Vielfachen).
- Snapshot-Art im Web: `kind` (`db`|`files`), falls geliefert; sonst Tag `luma-db` bzw. alle Pfade unter `/luma-db`.

Festlegungen von Server und Agent (Datenbanken):
- **Instanz-IDs:** MySQL/MariaDB immer mit Präfix `mysql-` (die Engine steht in `engine`, sie ist erst nach der Anmeldung bekannt – so bleibt die ID stabil): Standard-Socket (`mysqld.sock`/`mysql.sock`) = `mysql-default`, weitere Sockets `mysql-<Name ohne .sock>`, nur TCP `mysql-3306`. PostgreSQL nach Port: `postgresql-<port>` (bleibt beim Upgrade des Clusters gleich). Erkennung nur unter Linux.
- **Zugangsdaten:** Im Web hinterlegte (`manual`) versucht der Agent **zuerst** (der Nutzer hat sie bewusst angelegt, z. B. einen nur lesenden Benutzer), danach die automatische Reihenfolge. PostgreSQL manuell über TCP `127.0.0.1:<port>`. Passwörter nur über temporäre Dateien (0600, `<Agent-Daten>/db-tmp`, nach dem Aufruf gelöscht: MySQL `--defaults-file`, PostgreSQL `PGPASSFILE`); nur ein MySQL-Passwort mit `"` **und** `'` geht über `MYSQL_PWD` (Umgebung des Kindprozesses). Nach `PUT …/credentials` legt der Server selbst einen Befehl `db_scan` an.
- **`settings.databases`:** Standard `enabled` = `kind == server` (wie bisher `databaseDumps`); `instances`/`rules` dürfen fehlen (= `{}`/`[]`), `table`/`contentEveryDays` in Regeln ebenso (= `null`). Doppelte Regeln (gleiche Instanz/Datenbank/Tabelle) → `422`. Fehlt `databases` im `PATCH` (ältere Clients), bleibt der gespeicherte Stand; ein mitgesendetes `databaseDumps` schaltet dann nur `enabled`. Sind beide da, gilt `databases`. Geliefert wird nur `databases` – außer in `/agent/config`, dort zusätzlich `databaseDumps` (= `enabled`) für ältere Agents.
- **Datenbank-Takt (Agent):** Eine Datenbank mit Intervall `D > 1` bekommt Inhalt, wenn ihr jüngster Inhalts-Dump (über alle ihre Tabellen) mindestens `D` Tage minus 12 h zurückliegt (bzw. es keinen gibt). Stand = jüngerer Zeitpunkt aus `lastContentDump` (Server) und lokalem Zustand des Agents. Sichten bekommen nie Inhalt. Systemdatenbanken `information_schema`, `performance_schema`, `sys`, `template0`, `template1` werden nie gedumpt; `mysql` und `postgres` wie jede andere Datenbank (Regeln gelten).
- **`DbInventory`:** Tabellen bei PostgreSQL als `schema.tabelle`; `rows`/`sizeBytes` sind Schätzwerte (Information-Schema bzw. `reltuples`/`pg_total_relation_size`, negative → `null`); `kind: view` auch für materialisierte Sichten. Je Datenbank optional `tablesTruncated: true`. Prüfung streng (keine unbekannten Felder, `422` mit `fields`), Body höchstens 16 MB. `GET …/databases` liefert zusätzlich `credentials: [{instance, user, updatedAt}]` (ohne Passwörter). `POST …/scan` antwortet `202 { "id", "type": "db_scan" }`, offline `409 device_offline`. Alle Endpunkte unter `/devices/{id}/databases…` und `…/database-dumps` mit Agent-Token → `403 forbidden`; Bestand eines entfernten Geräts bleibt lesbar, Scan/Zugangsdaten speichern → `404`.
- **Namen in Pfad und Tag:** Der Datenbankname ist kodiert (`%`, `/`, `\`, `,`, Steuerzeichen und ein führendes `_` bzw. `.` als `%XX`), z. B. `/luma-db/mysql-default/word%2Cpress.sql`, Tag `db:mysql-default/word%2Cpress`; `_globals` ist unkodiert (eine Datenbank namens `_globals` hieße `%5Fglobals`). Tag von `_globals.sql`: `db:<instance>/_globals`.
- **`summary.databases`:** `tablesFull`, `tablesStructure`, `skipped` sind **Listen von Tabellennamen** (der Server übernimmt `tablesFull` erfolgreicher Einträge als `lastContentDump`, Zeitpunkt = Beginn des Laufs, nur bei `success`/`warning`); `bytes` = verarbeitete Bytes des Dumps, zusätzlich `snapshotId`. Je Instanz ein Eintrag mit `database: "_globals"`. Wird `summary` zu groß (64 KB), kürzt der Agent die Listen (erst `tablesStructure`/`skipped`, dann `tablesFull` außer Tabellen mit Intervall) und setzt `truncated: true`.
- **restic 0.18.0** kann `--stdin-filename` mit Ordnern nicht speichern (restic #5324, behoben in 0.18.1): Der Agent nimmt dann den Ausweichnamen `/luma-db_<instance>_<database>.sql` (Lauf `warning` mit Hinweis); `install.sh` installiert 0.18.1. Der Server liefert in `database-dumps` den echten Pfad als `path` und bildet beim Download den dokumentierten Pfad `/luma-db/<instance>/<database>.sql` (kodiert oder – wie das Web ihn bildet – mit unkodiertem Namen) über den Tag auf den Snapshot-Pfad ab.
- **`database-dumps`:** Einträge zusätzlich mit `kind: database|globals` und `path` (Pfad im Snapshot); `bytes` aus der Snapshot-Zusammenfassung (`total_bytes_processed`), `null`, wenn restic keine liefert.
- **Snapshot-Liste:** `GET /devices/{id}/snapshots` liefert je Snapshot `kind: "files"|"database"` (Tag `luma-db`); optional `?kind=files|database` filtert (sonst `400`). `snapshotCount` am Gerät zählt beide Arten.
- **Aufbewahrung:** `backup.prune` nutzt `restic forget --group-by paths` (nicht `host`: Umbenennen bzw. Ersetzen des Geräts setzt die Gruppen fort). Eine Gruppe ohne neue Snapshots (gelöschte Datenbank, geänderte Ordnerauswahl) behält ihren letzten Stand samt Aufbewahrung relativ zu ihm.
- **Ersetzen eines Geräts** (`replacesDeviceId`): `databases` und `lastContentDump` werden übernommen, Zugangsdaten nicht (an das alte Gerät gebunden).
- **Dump-Programme (nur lesen):** MySQL/MariaDB `--single-transaction --quick --skip-lock-tables --hex-blob --default-character-set=utf8mb4 --no-tablespaces` (+ `--routines --events --triggers` im Inhaltsteil, `--no-data --triggers` im Strukturteil), mysqldump von MySQL zusätzlich `--set-gtid-purged=OFF` (sonst setzt es bei GTID-Servern ab 8.0.32 `FLUSH TABLES WITH READ LOCK` ab) und gegen MariaDB `--column-statistics=0`; Datenbankname nach `--`. Rollen/Benutzer: MariaDB `mariadb-dump --system=users`, MySQL `SHOW CREATE USER`/`SHOW GRANTS`, PostgreSQL `pg_dumpall --globals-only` (ohne peer mit `--no-role-passwords`). PostgreSQL `pg_dump --format=plain --lock-wait-timeout=30000` in einer Sitzung mit `default_transaction_read_only=on` und `lock_timeout` 30 s (lieber bricht der Dump ab, als dass Schemaänderungen und dahinter Kundenabfragen warten); Datenbank als `dbname='…'`. Keine Dump-Datei auf der Platte (`/var/backups/polder-agent` enthält nur noch die Paketlisten).

### Ordnerauswahl (Web: Was soll gesichert werden?)
Das Web blättert live durch die Ordner eines **online** Agent-Geräts (nur eigene Geräte, nicht widerrufen; nur Ordner, keine Dateien, keine Inhalte):
- `POST /devices/{id}/browse` `{ "path": "" }` → `202 { "requestId", "state": "pending" }` – `path` leer = Wurzeln (Windows: alle lokalen Laufwerke `C:\`, `D:\` …; macOS/Linux: `/`). Gerät offline → `409 device_offline`. Höchstens 10 offene Anfragen je Gerät (`429`).
- `GET /devices/{id}/browse/{requestId}` → `{ "state": "pending|done|error|expired", "path", "entries": [BrowseEntry], "truncated": false, "error": null }` – Web fragt alle 500 ms nach (bis zu 60 s; der Agent holt die Anfrage spätestens mit dem nächsten Heartbeat ab, danach im Sekundentakt). Anfragen verfallen nach 2 min, Ergebnisse werden nach 10 min gelöscht.
- `BrowseEntry`: `{ "name": "Dokumente", "path": "C:\\Users\\Max\\Documents", "type": "dir|drive|mount", "hasChildren": true, "defaultExcluded": false, "excludeReason": null|"system|cache|temp|database|mount|other" }` – `defaultExcluded`: fällt unter die eingebauten Ausschlüsse des Agents (Systemordner usw.), wird ohne ausdrückliche Auswahl nicht gesichert. Symbolische Links werden nicht verfolgt.
- Speichern der Auswahl über `PATCH /devices/{id}` (`scope`, `includePaths`, `excludePaths`). Regeln beim Backup: gesichert wird `scope=computer` (alle Wurzeln mit eingebauten Ausschlüssen) bzw. `includePaths`, plus `includePaths` außerhalb der Wurzeln; ausdrücklich in `includePaths` stehende Ordner werden gesichert, auch wenn sie unter einen eingebauten Ausschluss fallen; `excludePaths` (und alles darunter) wird nie gesichert.
- Festlegungen des Webs (so schreibt und liest die Oberfläche die Felder; der Agent soll es genauso auslegen): (1) Ein Ausschluss schlägt jeden Einschluss darüber und darunter; wählt man in der Oberfläche einen Unterordner eines ausgeschlossenen Ordners an, ersetzt sie den Ausschluss durch Ausschlüsse der übrigen Unterordner. (2) Eine eingebaute Ausnahme (`defaultExcluded`, Mountpunkte) gilt für ihren ganzen Teilbaum; ein Eintrag in `includePaths`, der im Ausnahme-Ordner selbst oder darunter liegt, hebt sie für seinen Teilbaum auf, ein Eintrag oberhalb nicht (`includePaths: ["/var"]` sichert `/var/cache` also weiterhin nicht, wohl aber `["/var", "/var/cache"]`). (3) Das Web schreibt nur normalisierte absolute Pfade (Windows mit `\` und ohne abschließenden Trenner, Wurzel `C:\`; POSIX mit `/`), vergleicht unter Windows ohne Beachtung der Groß-/Kleinschreibung, hält die Listen frei von Doppelten und von Pfaden, die ein anderer Eintrag schon abdeckt (Ausschluss unter Ausschluss, Einschluss unter Ausschluss). (4) `scope=folders` verlangt mindestens einen Eintrag in `includePaths`; höchstens 100 Einschlüsse und 500 Ausschlüsse (die Oberfläche prüft das vorab).

### Snapshots und Wiederherstellung (Web, App, Desktop)
Backups durchsuchen erst **nach Eingabe des Backup-Passworts**:
- `POST /backup/unlock` `{ "password": "…" }` → `{ "unlockToken": "lbu_…", "expiresAt": "…" }` (15 min gültig, bei Nutzung verlängert, an die Sitzung gebunden; falsches Passwort → `403 backup_password_wrong`, Rate-Limit 5/min)
- Die drei Endpunkte unten verlangen Header `X-Backup-Unlock: lbu_…`, sonst `403 backup_locked` (Client fragt das Passwort ab). Der Service Worker des Webs setzt den Header wie den Bearer-Token.
- Ohne festgelegtes Backup-Passwort → `409 conflict`. Rate-Limit: nginx 5/min je IP, zusätzlich höchstens 5 Fehlversuche je Konto und Minute (sonst `429 rate_limited`, `Retry-After: 60`). Während eines Passwortwechsels gilt das alte und das neue Passwort. Ein Passwortwechsel beendet alle Freischaltungen.
- Reihenfolge der Prüfung: zuerst die Freischaltung (`403 backup_locked`), dann das Gerät (`404` bei fremden).
- Agents (eigene Wiederherstellung über restic) brauchen keinen Unlock; die Desktop-Oberfläche fragt das Passwort trotzdem ab und lässt es vom Agent prüfen (lokale Schnittstelle).
- `GET /devices/{id}/snapshots` → `{ "snapshots": [ { "id", "shortId", "kind": "files|database", "time", "hostname", "paths": [...], "tags": [...], "summary": { "filesNew", "filesChanged", "dataAdded", "totalFilesProcessed", "totalBytesProcessed" } } ] }` (neueste zuerst; `?kind=files|database` filtert, siehe „Datenbanken“)
- `GET /devices/{id}/snapshots/{snapshotId}/ls?path=/` → `{ "path": "/", "entries": [ { "name", "type": "dir|file|symlink", "size", "mtime", "path" } ] }`
- `GET /devices/{id}/snapshots/{snapshotId}/download?path=/etc/nginx/nginx.conf` → Datei; bei Ordnern ZIP
- `snapshotId`: volle ID oder Kurzform (≥ 8 Hex). `path` absolut, ohne `.`/`..` (sonst `400`), wird normalisiert (doppelte/abschließende `/` entfallen; Antwort nennt den normalisierten Pfad). `ls` listet nicht rekursiv, Ordner zuerst, `size` nur bei Dateien (sonst `null`); andere Typen (Geräte, FIFOs) fehlen. Unbekannter Snapshot/Pfad oder Datei statt Ordner → `404`. Windows-Snapshots haben Pfade wie `/C/Users/…`.
- Download: `Content-Disposition: attachment; filename*=UTF-8''<Name>` (Ordner: `<Name>.zip`, Wurzel: `snapshot-<kurz>.zip`), `Content-Length` nur bei Dateien. `503 storage_unavailable`, wenn die Box nicht erreichbar ist.
- **Schnelles Durchsuchen (Ordnerbaum-Zwischenspeicher):** `ls` nimmt zusätzlich `depth=1…3` (Standard 1). Bei `depth > 1` enthalten Ordner-Einträge `"children": [ … ]` (gleiche Form, rekursiv bis zur Tiefe; `"childrenTruncated": true`, wenn ein Ordner mehr als 500 Einträge hat – dann fehlen seine `children` und der Client fragt ihn einzeln an). Antwort zusätzlich `"cached": bool`.
  - Der Server liest beim ersten `ls` eines Snapshots dessen **komplette Struktur mit einem restic-Lauf** (`ls --recursive`, nur Metadaten, keine Inhalte) und legt sie **verschlüsselt** im Zwischenspeicher auf der Server-SSD ab (AEAD, Schlüssel aus dem Hauptschlüssel abgeleitet, gebunden an Nutzer, Repository und Snapshot-ID; Dateinamen nie im Klartext auf der Platte, nie in Logs). Weitere `ls` dieses Snapshots kommen ohne restic aus dem Zwischenspeicher. Dauert der Aufbau länger als ~3 s (sehr große Snapshots), antwortet der Server für diese Anfrage mit dem direkten `ls` (`cached: false`) und baut im Hintergrund weiter (höchstens ein Aufbau je Repository gleichzeitig, niedrige Priorität).
  - Zugriff **immer** erst nach Freischaltung und Geräte-Prüfung wie bisher (der Zwischenspeicher ersetzt keine Prüfung). Entfernt beim Passwortwechsel des Backups, beim Vergessen/Aufräumen des Snapshots (prune/forget), beim Löschen von Repository/Gerät/Konto; sonst nach 7 Tagen ohne Nutzung; Gesamtgröße begrenzt (`BACKUP_TREE_CACHE_MB`, Standard 512), älteste zuerst. Grenze je Snapshot: 2 000 000 Einträge (darüber kein Zwischenspeicher, weiter direktes `ls`).
  - Einzelheiten (Server): `depth` außerhalb 1…3 → `400`. `children` gibt es nur bis zur angefragten Tiefe; dort steht bei Ordnern entweder `children` mit `"childrenTruncated": false` oder nur `"childrenTruncated": true` – das gilt auch, wenn alle `children` einer Antwort zusammen 10 000 Einträge überschreiten würden (Rest einzeln anfragen) und bei `cached: false` (dann haben bei `depth > 1` alle Ordner `childrenTruncated: true`). Der Zwischenspeicher gilt nur für Snapshots, die der Server schon kennt (Liste `GET …/snapshots`); Kurzformen werden darüber zur vollen ID aufgelöst. Ordner mit mehr als 100 000 Einträgen kommen direkt von restic (`cached: false`).
  - Clients (App, Web) fragen `depth=2` an, halten die Antworten für die Dauer der Freischaltung im Speicher (nicht auf Platte/`localStorage`) und laden die nächste Ebene des gerade sichtbaren Ordners im Hintergrund vor (höchstens 2 parallel; bei `cached: false` nicht vorausladen).
  - Festlegungen der Clients (Web, App): Der Speicher gilt für Gerät + Snapshot + Freischaltungs-Token und wird beim Sperren, Abmelden, Ablauf der Freischaltung und beim Verlassen des Backup-Browsers verworfen. Bekannte Ordner erscheinen ohne Ladeanzeige. Vorausgeladen werden je sichtbarem Ordner höchstens 30 Unterordner (Anzeigereihenfolge), und nur solche, deren Inhalt oder deren Unterordner noch unbekannt sind (`ls <Unterordner>` mit `depth=2`); fehlt `cached` (älterer Server), wird nicht vorausgeladen. Höchstens rund 300 000 Einträge im Speicher (älteste Ordner fallen zuerst heraus). Hintergrund-Anfragen ohne Wiederholung, Fehler bleiben still; `403 backup_locked` beendet die Freischaltung. Öffnet man einen Ordner, der gerade vorausgeladen wird, wartet die Anzeige auf diese Anfrage. „Aktualisieren“ in der App fragt den Ordner neu an.
- Snapshots löschen ist **nicht** möglich (nur über die Aufbewahrungsregeln).

### Versionen einer Datei (Web, App, Desktop)
Alle unterschiedlichen Stände einer Datei über alle Datei-Snapshots des Geräts (Historie, „Versionen“ im Backup-Browser):
- `GET /devices/{id}/versions?path=/C/Users/Max/Dokumente/Plan.xlsx` (Header `X-Backup-Unlock` wie `ls`) →
```json
{ "path": "/C/Users/Max/Dokumente/Plan.xlsx", "latestSnapshotId": "64 hex", "latestSnapshotTime": "…", "snapshotsSearched": 120,
  "deletedInLatest": false, "deletedSince": null, "truncated": false,
  "versions": [ { "snapshotId": "64 hex", "time": "…", "firstSnapshotId": "64 hex", "from": "…", "until": "…",
                  "snapshotCount": 3, "mtime": "…", "size": 12345, "current": true } ] }
```
- `versions` neueste zuerst. Eine Version = aufeinanderfolgende Datei-Snapshots, in denen die Datei mit gleicher Änderungszeit (`mtime`, als Zeitpunkt verglichen) und gleicher Größe vorkommt: `from`/`firstSnapshotId` = erster, `until`/`snapshotId`/`time` = letzter dieser Snapshots, `snapshotCount` = Anzahl. Fehlt die Datei in einem Snapshot dazwischen (gelöscht und wieder angelegt), beginnt danach eine neue Version. `current` = Stand des neuesten Datei-Snapshots. Herunterladen einer Version: `GET /devices/{id}/snapshots/{snapshotId}/download?path=…` (gleicher Pfad).
- `deletedInLatest`: Die Datei fehlt im neuesten Datei-Snapshot (gelöscht oder nicht mehr in der Auswahl); `deletedSince` = Zeit des ersten Snapshots ohne sie nach ihrer letzten Version (sonst `null`). Gelöschte Dateien bleiben über ältere Snapshots im Browser erreichbar.
- Grundlage: die Snapshot-Liste wie `GET …/snapshots?kind=files` (Datenbank-Dumps zählen nicht; deren Stände liefert `…/database-dumps`); `snapshotsSearched` = deren Anzahl. Höchstens 1000 Versionen (`truncated: true`, wenn es mehr gibt).
- Eine Inhalts-Kennung gibt es nicht: restic liefert sie nicht ohne jeden Stand zu lesen. Änderungen zwischen zwei Sicherungen werden nicht einzeln erfasst – die Feinheit bestimmt der Sicherungstakt (`intervalHours`, ab 1 h), die Dauer die Aufbewahrung (`retention`).
- Fehler: Reihenfolge wie bei `ls` (zuerst `403 backup_locked`, dann fremdes/unbekanntes Gerät bzw. Gerät ohne Repository `404`); `path` fehlt, ist `/`, relativ, enthält `.`/`..` oder Steuerzeichen → `400`; Datei in keinem Datei-Snapshot (oder nur als Ordner) bzw. noch kein Datei-Snapshot → `404`; Agent-Token → `403 forbidden`; Box nicht erreichbar → `503 storage_unavailable`. Läuft für denselben Nutzer schon eine Suche (nicht aus dem Cache) → `429 rate_limited` mit `Retry-After: 10`. Schlägt `restic find` fehl (auch Zeitüberschreitung) → `503 storage_unavailable` mit `Retry-After: 120`; dieser Fehlschlag gilt 2 min für das Repository im selben Snapshot-Stand (auch für andere Pfade), ohne dass restic erneut läuft.
- Server: ein Aufruf `restic find --json --no-lock <Muster>` über alle Snapshots (das Muster ist der Pfad mit `*`, `?`, `[`, `\` als Zeichenklasse `[*]` …, trifft also genau diese Datei; restic liest nur die Ordner entlang des Pfads), ohne Shell, Zeitlimit 5 min (weit unter `fastcgi_read_timeout` von nginx und `request_terminate_timeout` von PHP-FPM, je 3600 s; restic läuft unter coreutils `timeout` mit 15 s Spielraum und endet so auch, wenn PHP es nicht mehr beenden kann). Höchstens eine Suche je Nutzer gleichzeitig (`pg_try_advisory_lock`). Ergebnis 5 min zwischengespeichert (Schlüssel enthält den neuesten Snapshot; Inhalt mit einem aus dem Backup-Passwort abgeleiteten Schlüssel verschlüsselt); abgelaufene Einträge löscht `maintenance.cleanup` stündlich.

### Versionen & Historie: Aufbewahrung in Web und Desktop
- `retention` bleibt unverändert (Prüfung wie oben). `restic forget --group-by paths --keep-within <keepWithinDays>d --keep-within-daily <dailyDays>d --keep-within-weekly <weeklyDays>d --keep-within-monthly <monthlyDays>d` (Stufen mit 0 entfallen) läuft nachts je Repository mit der **aktuellen** Einstellung seines Geräts (nach `replacesDeviceId` die des neuen Geräts): Eine Änderung gilt ab dem nächsten Lauf. Die Dauern zählen ab dem neuesten Snapshot der Gruppe; ein Verkürzen entfernt nur Stände außerhalb der neuen Dauer.
- Voreinstellungen (Web schreibt genau diese Werte, Web/Desktop erkennen sie daran; alles andere = „Benutzerdefiniert“ mit den vier Feldern):
  „30 Tage“ `{30, 0, 0, 0}` · „90 Tage“ `{14, 90, 0, 0}` · „1 Jahr“ `{14, 90, 365, 0}` · „5 Jahre“ (Standard) `{14, 90, 365, 1825}` (Reihenfolge `keepWithinDays, dailyDays, weeklyDays, monthlyDays`).
- Wiederherstellbar zurück bis = neuester Snapshot (`backup.lastSuccessAt`, sonst jetzt) − größte Dauer; angezeigt als „ältester wiederherstellbarer Stand“ = der spätere Zeitpunkt aus diesem und `backup.oldestSnapshotAt` (ältester Datei-Snapshot laut Server, Ergänzung im Device: `backup.oldestSnapshotAt`, `null` ohne Snapshot). Liegt `oldestSnapshotAt` davor, entfallen die älteren Stände bei der nächsten nächtlichen Bereinigung.
- Sicherungstakt: Das Web bietet „Stündlich“, „Alle 2/4/6/12 Stunden“, „Täglich“, „Wöchentlich“ und einen freien Wert (1…168).

### Backup-Passwort
- `GET /backup/password` → `{ "set": bool, "updatedAt": "…|null", "changing": bool }` (`changing`: Wechsel läuft noch)
- `PUT /backup/password` `{ "password": "…" }` (mind. 12 Zeichen) → `204`, nur wenn noch keins gesetzt ist (sonst `409`)
  Regeln (auch für `newPassword`): 12…1024 Zeichen, keine Steuerzeichen, kein Leerzeichen am Anfang/Ende (sonst `422`).
- `POST /backup/password/change` `{ "oldPassword", "newPassword" }` → `202 { "changing": true }` (Server fügt in allen Repos den neuen Schlüssel hinzu und entfernt den alten; Job)
  Falsches `oldPassword` → `403 backup_password_wrong` (Fehlversuche zählen für das Limit je Konto wie bei `/backup/unlock`), gleiches Passwort → `422`, Wechsel läuft schon bzw. kein Passwort → `409`. Ablauf (Job `backup.password_change`, wiederaufnehmbar): je Repository `restic key add` + Prüfung mit dem neuen Passwort (`restic cat config`), danach `restic key remove` des alten Schlüssels – erst, wenn das Repository keine aktive Sperre mehr hat (laufendes Backup). Erst wenn alle Repositories umgestellt sind, gilt das neue Passwort (`changing: false`); bis dahin sind beide verschlüsselt gespeichert.

### Admin
- `GET /admin/storage` (nur `is_admin`) → `{ "boxes": [ { "id", "name", "capacityBytes", "usedBytes", "acceptsNew", "online", "blobCount", "repoCount" } ] }`
  Festlegungen: `id` = Box-Nummer (Zahl, Box 1 = Box aus der Einrichtung), sortiert nach `id`; `capacityBytes`/`usedBytes` = zuletzt gemessene Werte (statvfs, höchstens 10 Minuten alt) bzw. `null`, solange die Box noch nie erreichbar gemessen wurde; `online` = Box eingebunden und erreichbar (Watchdog); `blobCount` = Blobs auf der Box, die nicht endgültig gelöscht sind; `repoCount` = Backup-Repositories auf der Box (ohne gelöschte). Andere Nutzer → `404`.

### Agent-Downloads (statisch, nginx)
- `GET /agent/install.sh` – Linux-Installer · `GET /agent/polder-agent-linux-amd64`, `…-linux-arm64` (+ `.sha256`)

### Agent-Verhalten (polder-agent, Paket G)
Festlegungen des Clients zu Punkten, die der Vertrag offen lässt:
- Heartbeat alle 60 s, solange ein Backup, eine Wiederherstellung oder eine Übertragung läuft alle 10 s (Fortschritt, schnelle Reaktion auf `cancel`). Befehle werden beim Start der Ausführung quittiert (`cancel` nach dem Abbrechen); ein erneut gelieferter Befehl mit gleicher `id` wird nicht noch einmal ausgeführt.
- `PATCH /agent/runs/{id}`: `status` `warning`, wenn restic einzelne Dateien nicht lesen konnte (Exit-Code 3) oder ein Datenbank-Dump fehlschlug; `error` enthält dann die Hinweise (zeilenweise, ≤ 4000 Zeichen). `summary` = restic-Zusammenfassung in camelCase: `filesNew`, `filesChanged`, `filesUnmodified`, `dirsNew`, `dirsChanged`, `dirsUnmodified`, `dataBlobs`, `treeBlobs`, `dataAdded`, `dataAddedPacked`, `totalFilesProcessed`, `totalBytesProcessed`, `totalDuration` (s), `backupStart`, `backupEnd`, `errorCount`, optional `dumps` (Pfade der Dump-Dateien).
- `PATCH /devices/{id}` mit Agent-Token sendet nur `{ "settings": { "syncFolders": [...] } }`.
- Ein abgebrochener Lauf (`cancelled`) zählt für die Wiederholung wie ein Fehler (nächster automatischer Versuch nach 15 min); vor dem nächsten Lauf entfernt der Agent verwaiste Sperren (`restic unlock`).

## Push-Nachrichten (FCM)
Nur an Geräte von Konten mit `is_admin`. Notification-Payload (`title`, `body`) + Data `{ "type": "alert", "level": "info|warning|critical" }`, Android-Kanal `alerts`. Keine Dateinamen oder Bilder.
Ausnahme Workspaces: Link-Uploads gehen an **alle Geräte des Eigentümers** (Sitzungen mit FCM-Token), `title` „Workspace“, `body` „N Dateien über ‚<Workspace>‘ hochgeladen“, Data `{ "type": "workspace", "workspaceId": "uuid" }`, Android-Kanal `alerts`.
