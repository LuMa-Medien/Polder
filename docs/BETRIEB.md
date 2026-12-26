# Polder – Betrieb

Anleitung für Installation, Betrieb, Backups und Fehlersuche einer Polder-Instanz. Beispiele nutzen
`polder.example.org` als Domain, `admin@example.org` als Betreiber-Adresse und `u123456` als Kennung eines
Netzwerkspeichers (Hetzner-Storage-Box-Schema); IP-Adressen stammen aus den Dokumentationsbereichen
(`192.0.2.x`, `2001:db8::/32`).

## 1. Überblick

| Teil | Wo | Aufgabe |
|---|---|---|
| nginx | `/etc/nginx/sites-available/<domain>.conf` | TLS, Web-Oberfläche (`/opt/polder/web`), API (`/api/v1/`), restic (`/restic/`), Agent (`/agent/`), Downloads (`/downloads/`) |
| PHP-FPM | Pool `polder` (Benutzer `polder-api`) | API |
| Worker | `polder-worker@<queue>` (Benutzer `polder`) | Speichern, Prüfen, Vorschauen, Pakete, Wartung, Import, Geräte-Backups |
| Scheduler | `polder-scheduler.timer` (alle 5 min) | wiederkehrende Jobs |
| PostgreSQL | Datenbank und Rolle nach Wahl (Standard `polder`), Peer-Authentifizierung über den Unix-Socket | Metadaten |
| Daten-Speicher | lokales Verzeichnis (z. B. `/srv/polder/data`) **oder** Netzwerkspeicher `/mnt/storagebox` (SMB/CIFS bzw. SFTP über rclone) | verschlüsselte Originale, Vorschauen, Pakete, restic-Repositories |
| Backup-Speicher | lokales Verzeichnis (z. B. `/srv/polder/backup`) **oder** `/mnt/storagebox-backup` | pgBackRest, Konfigurations-Backup (bei lokalem Backup-Speicher auch die Geräte-Backups) |
| Watchdog | `polder-storage-watchdog.service` | prüft die Marker der Speicher, bindet Netzwerk-Mounts neu ein, schreibt `/run/polder/*.state` |
| rest-server | `polder-rest-server@<N>` | restic-Repositories der Geräte-Backups (nur über nginx erreichbar) |
| Konfiguration | `/etc/polder/polder.env` (Startwerte), `/etc/polder/install.conf` (Antworten von install.sh), Verwaltung in der Weboberfläche (Datenbank) | |
| Schlüssel | `/etc/polder/keys/kek-<n>` | Hauptschlüssel (KEK), nie auf den Speicher, nie ins Backup |

Systembenutzer: `polder` (Worker, CLI, Besitzer der Daten), `polder-api` (PHP-FPM), Gruppe `polder-keys` (Lesen des
Hauptschlüssels). Der Benutzer `postgres` besitzt die Server-Backups; `polder` hat darauf keinen Zugriff.

CLI: `sudo -u polder /opt/polder/server/bin/polder help`.

## 2. Erstaufbau

Voraussetzungen: ein Server mit Debian 13 (2 vCPU und 4 GB RAM genügen für eine Familie bzw. ein kleines Team),
eine Domain mit A-/AAAA-Eintrag auf den Server, Port 80/443 erreichbar, ein SSH-Schlüssel für root.
Für den Speicher: entweder genug Platz auf dem Server (am besten eine eigene Platte für Backups) oder ein
Netzwerkspeicher mit SMB/CIFS oder SFTP.

### 2.1 Netzwerkspeicher vorbereiten (optional)

Nur, wenn Daten und/oder Backups nicht lokal liegen sollen. Allgemein gilt:

- **SMB/CIFS:** Host, Freigabe, Benutzer, Passwort (nur Buchstaben und Ziffern empfohlen). Verbunden wird mit SMB 3.1.1
  und Verschlüsselung (`seal`).
- **SFTP:** Host, Benutzer, SSH-Zugang per Schlüssel. install.sh erzeugt je Zugang ein Schlüsselpaar unter
  `/etc/polder/storagebox-keys/`. Bei einer Hetzner Storage Box lädt es den öffentlichen Schlüssel selbst hoch
  (`install-ssh-key`, einmalig mit Passwort); bei anderen SFTP-Servern den angezeigten Schlüssel vorher in
  `~/.ssh/authorized_keys` des Zugangs eintragen. Die SSH-Host-Schlüssel werden angezeigt und müssen bestätigt
  werden (oder vorab per `STORAGEBOX_HOSTKEY_SHA256`).
- Getrennte Zugänge für Daten und Backups sind empfehlenswert (bei der Storage Box: zwei Sub-Accounts, z. B.
  `u123456-sub1` mit Basisverzeichnis `polder`, `u123456-sub2` mit Basisverzeichnis `backup`); ohne eigenen
  Backup-Zugang liegen Daten in `polder/` und Backups in `backup/` desselben Zugangs.
- Snapshots des Speicheranbieters (falls vorhanden) einschalten; sie schützen vor versehentlichem Löschen.

### 2.2 Server installieren

```
apt-get update && apt-get install -y git
git clone https://github.com/LuMa-Medien/polder.git /opt/polder
/opt/polder/deploy/install.sh all
```

`install.sh all` fragt zuerst (Vorschläge in eckigen Klammern, Enter übernimmt):

| Frage | Bedeutung |
|---|---|
| Domain | z. B. `polder.example.org`; DNS muss auf den Server zeigen (Let's Encrypt) |
| E-Mail des Betreibers | Let's Encrypt, Empfänger kritischer Alarme |
| Datenbank / Rolle | Standard `polder` / `polder`; Anmeldung ohne Passwort über den Unix-Socket (Peer) |
| Daten-Speicher | `local` (Verzeichnis), `smb` oder `sftp` |
| Backup-Speicher | `local` (Verzeichnis, besser eine andere Platte), `smb` oder `sftp` |
| Zugang zum Netzwerkspeicher | Host, Benutzer, ggf. Freigabe und eigener Backup-Benutzer (nur bei `smb`/`sftp`) |
| Module | Mehrfachauswahl, mindestens eines: `backup`, `dashboard`, `photos`, `drive` (Standard alle; bei Übernahme die mit Daten bzw. bisher aktiven). Auch `--modules=backup,photos` oder `MODULES=…`; später unter Verwaltung → Module änderbar (Abschnitt 2.10) |
| SMTP, Absender | optional, später in der Weboberfläche änderbar |
| Google-Anmeldung | optional: Web- und Android-Client-IDs des eigenen Google-Cloud-Projekts (2.4) |
| Firebase | optional: Projekt-ID, Sender-ID, Android-App-ID, API-Schlüssel, Dienstkonto-Datei (2.5) |
| Android-App bauen | `0`/`1` (2.8) |

Danach installiert das Skript Pakete, legt Benutzer und Verzeichnisse an, richtet Speicher, PostgreSQL, PHP,
nginx, TLS, Dienste, Härtung (nftables, SSH nur mit Schlüssel, fail2ban, unattended-upgrades) und Backups ein und
baut den Agent. Es **erzeugt** dabei:

- den Hauptschlüssel `/etc/polder/keys/kek-1` (wird einmal angezeigt – offline sichern, Abschnitt 3),
- die Passphrase des pgBackRest-Repositorys (`/etc/pgbackrest/conf.d/10-cipher.conf`, wird einmal angezeigt),
- je Netzwerk-Zugang ein SSH-Schlüsselpaar (SFTP) bzw. eine Zugangsdatei (SMB, `0600 root`),
- bei `android=1` einen eigenen Signaturschlüssel der App (`/etc/polder/android/`),
- am Ende den **Einrichtungs-Key** für die Web-Einrichtung (2.3).

Eine Datenbank braucht kein Passwort: PHP-FPM und Worker melden sich per Peer-Authentifizierung über den Socket an,
TCP-Zugang zur Datenbank gibt es nicht.

Nicht interaktiv (z. B. aus einer Automatisierung):

```
DOMAIN=polder.example.org ADMIN_EMAIL=admin@example.org \
  /opt/polder/deploy/install.sh all --data=local:/srv/polder/data --backup=local:/mnt/backup/polder --yes
```

Weitere Variablen und Optionen: `install.sh help`. Alle Schritte sind einzeln wiederholbar (`install.sh nginx`,
`install.sh services` …) und ändern nur, was abweicht. Antworten stehen in `/etc/polder/install.conf`
(0600 root) und sind bei einem erneuten Lauf vorbelegt (`install.sh configure` fragt neu).

**Übernahme einer bestehenden Installation:** Findet install.sh eine Konfiguration, Datenbank, Speicher oder
Schlüssel vor, nutzt es diese weiter („Übernahme“), schlägt die gefundenen Werte vor und löscht oder überschreibt
nichts (vorhandene Werte in `polder.env` bleiben, ein vorhandener Hauptschlüssel wird nie ersetzt). Auch dann zeigt
es am Ende einen Einrichtungs-Key; die Web-Einrichtung läuft dann als Übernahme (vorhandenen Administrator bestätigen).

### 2.3 Web-Einrichtung

Am Ende von `install.sh all` steht ein Einrichtungs-Key in fünf Gruppen (z. B. `7KQ2M-…`). Dann
`https://polder.example.org/` öffnen:

1. Key eingeben (Groß-/Kleinschreibung, Leerzeichen und Bindestriche egal).
2. Neue Instanz: erstes Administrator-Konto anlegen (Name, E-Mail, Passwort mit mindestens 10 Zeichen).
   Übernahme: einen vorhandenen Administrator wählen und mit seinem Passwort bestätigen; hatte er bisher keins
   (z. B. nur Google), legt die Einrichtung es fest.
3. Grundeinstellungen: Name der Instanz, öffentliche Adresse, Registrierung neuer Konten und die **Module** (aus `install.sh` vorbelegt, bei Übernahme mit den Modulen, die Daten haben; mindestens eines).

Der Key steht nur als SHA-256 in der Datenbank, gilt nur bis zum Abschluss und ist gegen Durchprobieren begrenzt
(10 Fehlversuche je IP bzw. 100 insgesamt in 15 Minuten). Danach ist die Einrichtung geschlossen (`GET /setup` → 404).
Neuer Key, solange die Einrichtung nicht abgeschlossen ist:

```
sudo -u polder /opt/polder/server/bin/polder setup:key
```

Ohne Weboberfläche lässt sich das erste Konto auch per CLI anlegen:
`sudo -u polder /opt/polder/server/bin/polder user:create --email=admin@example.org --admin` (Passwort wird
ausgegeben bzw. mit `--password-stdin` gelesen).

### 2.4 Anmeldung mit Google (optional)

Ohne Google gibt es die Anmeldung mit E-Mail und Passwort. Für „Mit Google anmelden“ braucht jede Instanz ein
**eigenes** Google-Cloud-Projekt:

1. Google Cloud Console → APIs & Dienste → OAuth-Zustimmungsbildschirm einrichten (extern; im Status „Testing“
   die Google-Konten der Nutzer als Testnutzer eintragen).
2. Anmeldedaten → OAuth-Client „Webanwendung“: autorisierte JavaScript-Quelle `https://polder.example.org`.
   Die Client-ID ist `GOOGLE_WEB_CLIENT_ID`.
3. Für die Android-App je Signaturschlüssel ein OAuth-Client „Android“ (Paket `com.lumamedien.polder`, SHA-1 aus
   `install.sh clients android` bzw. `keytool -list -v -keystore /etc/polder/android/release.jks`). Diese IDs sind
   `GOOGLE_ANDROID_CLIENT_IDS` (kommagetrennt).
4. Werte unter Verwaltung → Einstellungen → „Anmeldung mit Google“ eintragen. Web und App holen die Client-ID vom
   Server (`GET /api/v1/auth/config`); fest eingebaut ist nichts.

### 2.4a Anmeldung mit LDAP (optional)

Benutzername und Passwort aus OpenLDAP, Active Directory, FreeIPA u. a. Voraussetzung: PHP-Erweiterung `ldap`
(`apt-get install php<VERSION>-ldap`, dann `systemctl reload php<VERSION>-fpm`; der Installer bringt sie mit).

1. Verwaltung → Einstellungen → „Anmeldung mit LDAP“: Server-Adresse (`ldaps://…` oder `ldap://…` mit StartTLS), bei eigener
   Zertifizierungsstelle deren PEM-Zertifikat, Dienstkonto (Bind-DN + Passwort, darf Nutzer und Gruppen suchen), Basis-DN der
   Nutzer, bei Bedarf Filter/Attribute (Active Directory: `(&(objectClass=user)(sAMAccountName={username}))`).
   Unverschlüsselt (ohne StartTLS/ldaps) nur nach ausdrücklicher Bestätigung; das Serverzertifikat wird immer geprüft.
2. „Verbindung testen“ mit einem Testnutzer (optional mit dessen Passwort): zeigt Schritt für Schritt, wo es hakt, samt
   Gruppen und dem Ergebnis der Zuordnung. Danach „LDAP-Anmeldung einschalten“.
3. Konten: entweder „automatisch anlegen“ (erste Anmeldung) oder in Konten ein LDAP-Konto mit Anmeldenamen vorbereiten.
   Das Konto hängt an der stabilen Kennung des Eintrags (entryUUID/objectGUID), überlebt also Umbenennen im Verzeichnis.
4. Gruppen-Zuordnung (optional): LDAP-Gruppe → Polder-Rolle, Organisation + Rolle oder Instanz-Administrator. Administrator
   gibt es nur über eine ausdrückliche Zuordnung und nie wird der letzte aktive Administrator entzogen. Ein lokaler
   Administrator bleibt als Notzugang: lokale Konten funktionieren auch bei ausgefallenem Verzeichnis (sonst `503`).

Grenze: OpenLDAP bildet den TLS-Kontext je PHP-Prozess einmal; nach Änderung der CA `systemctl reload php<VERSION>-fpm`.
Bind-Passwort und Anmeldepasswörter stehen in keinem Log und keinem Protokolleintrag.

### 2.5 Push-Nachrichten (Firebase, optional)

Ohne Firebase gibt es keine Push-Nachrichten (Alarme gehen dann nur per Mail). Mit einem eigenen Firebase-Projekt:

1. Firebase Console → Projekt anlegen → Android-App mit Paketname `com.lumamedien.polder` hinzufügen. Aus der
   angezeigten Konfiguration: Projekt-ID, Projektnummer (Sender-ID), App-ID (`1:…:android:…`) und API-Schlüssel.
2. Projekteinstellungen → Dienstkonten → neuen privaten Schlüssel erzeugen (JSON).
3. Unter Verwaltung → Einstellungen → „Push-Nachrichten“ die vier öffentlichen Werte eintragen und den Inhalt der
   JSON-Datei einfügen (wird mit dem Hauptschlüssel verschlüsselt gespeichert). Alternativ beim install.sh-Lauf.
4. Den API-Schlüssel in der Google Cloud Console auf die Android-App beschränken. Die App initialisiert Firebase zur
   Laufzeit mit den Werten des Servers; eine `google-services.json` gibt es nicht.

### 2.6 Mail (SMTP)

Verwaltung → Einstellungen → Mail: SMTP-Zugang als DSN (`smtp://benutzer:passwort@smtp.example.org:587`,
Sonderzeichen URL-kodiert), Absenderadresse, Empfänger kritischer Alarme. Test:
`sudo -u polder /opt/polder/server/bin/polder notify:test`.

### 2.7 Nach der Installation

`install.sh` zeigt am Ende eine Checkliste. Wichtig:

- Hauptschlüssel und pgBackRest-Passphrase offline sichern (Abschnitt 3, 8).
- Für das Konfigurations-Backup ein age-Schlüsselpaar auf dem **eigenen** Rechner erzeugen
  (`age-keygen -o polder-backup.key`), den öffentlichen Schlüssel in `/etc/polder/backup-recipient.txt`
  eintragen, `install.sh backup` wiederholen.
- Firewall des Hosters (falls vorhanden): eingehend nur 22, 80, 443.
- Eigene IP in `/etc/fail2ban/jail.d/polder.local` als `ignoreip`.
- `polder-healthcheck` ausführen, einen Neustart testen, danach erneut `polder-healthcheck`.

### 2.8 Apps und Agent

Agent und Apps baut die Installation selbst (`polder-build-clients`, aufgerufen von `install.sh agent` und
`polder-update`, nur bei neuem Quellstand, mit niedriger Priorität und Speichergrenze). Die Weboberfläche bietet sie
unter „Geräte → Gerät hinzufügen“ mit SHA-256 zum Download an (`/downloads/`):

| Client | Bau | Bedarf |
|---|---|---|
| Agent Linux (amd64, arm64), Windows, macOS (CLI) | Go, ohne CGO | ca. 20 s je Ziel, ~13 MB je Datei, Go-Cache ~0,5 GB |
| Windows-Desktop-App `Polder-Setup.exe` | Wails-Cross-Build (WebView2) + NSIS, unsigniert | Wails-CLI einmalig ~1 min, Build ~30 s, NSIS ~15 s, Installer ~8 MB |
| Android-APK | Gradle mit eigenem Signaturschlüssel | `install.sh clients android`: JDK + Android-SDK ca. 2–4 GB Platte, Build 10–20 min und 2–3 GB RAM |
| macOS-Desktop-App | nur auf einem Mac: Befehl aus Verwaltung → Einstellungen → Apps und Agent (Einmal-Token, 2 Stunden; lädt den Quellstand von `/var/lib/polder/clients/macos-src.tar.gz`, baut, lädt `Polder.pkg` hoch und räumt auf) | – |

Ein- und ausschalten: Verwaltung → Einstellungen → „Apps und Agent“. Von Hand: `polder-build-clients [--only
agent|windows|android] [--force]`. Die Apps fragen beim Koppeln bzw. Anmelden nach der Adresse des Servers und
holen alle weiteren Werte von dort.

restic für die Windows- und macOS-App wird gegen fest hinterlegte Prüfsummen geprüft (nicht gegen die `SHA256SUMS`
derselben Quelle). Der Upload von `Polder.pkg` verträgt Wiederholungen eines Teils (`curl --retry`).

Root-Skripte (`install.sh`, `polder-build-clients`) legen in Bereichen, die der Dienstnutzer `polder` beschreiben kann
(`/var/lib/polder`, `/var/log/polder`, `/var/cache/polder`, lokaler Daten-Speicher), Ordner und Dateien nur als `polder`
an und folgen dort keinen Symlinks (`deploy/lib/polder-fs.sh`; Test `deploy/tests/polder-fs-test.sh`).

### 2.9 Konten

Neue Konten: je nach Einstellung „Neue Konten“ registrieren sich Personen selbst und warten auf Freischaltung
(Standard), sind sofort aktiv oder werden nur von Administratoren angelegt. Verwaltung in der Weboberfläche unter
Verwaltung → Konten (freischalten, sperren, wieder aktivieren, Administrator-Recht, Passwort setzen) bzw. per CLI
(Abschnitt 4). Es bleibt immer mindestens ein aktiver Administrator.

### 2.10 Module an- und abschalten

Eine Instanz muss nicht alles anbieten. Es gibt vier Module: **Backups** (`backup`: Geräte- und Server-Backups per Agent),
**Dashboard** (`dashboard`: Auslastung, Betriebsdetails, Display-Links), **Fotos** (`photos`: Foto-Backup mit der
Android-App, Galerie) und **Drive** (`drive`: Dateien, Desktop-Sync, Freigaben, Workspaces). „Geräte“ (Kopplung,
Geräteliste) ist die gemeinsame Basis und aktiv, sobald Backups oder Dashboard aktiv ist.

Ändern: Weboberfläche → Verwaltung → **Module** (Mehrfachauswahl, mindestens eines), per CLI
`sudo -u polder /opt/polder/server/bin/polder modules backup,photos` (ohne Argument: Zustand und welche Module Daten
haben; `--suggest`: Vorschlag) oder `sudo /opt/polder/deploy/install.sh modules backup,photos`.

Was **Abschalten** bewirkt:

- Der Bereich verschwindet aus Navigation, Menü und Apps; ruft jemand seine Adresse direkt auf, erscheint eine Seite
  „nicht aktiviert“.
- Die API-Routen des Moduls antworten `404 module_disabled` (Verwaltung, Anmeldung, Konto und Speicher bleiben immer
  erreichbar – ein Administrator kann jederzeit wieder einschalten).
- Zeitpläne (Scheduler) und Hintergrund-Jobs des Moduls pausieren: Wartende Jobs bleiben unverändert in der Warteschlange
  (kein Versuch wird verbraucht) und laufen nach dem Einschalten; verpasste Zeitpläne holt der nächste Takt nach.
  Speicher-, Wartungs- und Überwachungsjobs laufen immer.
- Der Agent bekommt die Module mit `/agent/config` und im Heartbeat: Backups aus = keine Sicherungen, kein
  Datenbank-Bestand; Dashboard aus = keine Messwerte und Betriebsdaten; Drive aus = kein Datei-Sync. Der Zugriff auf die
  restic-Repositories (`/restic/`) ist bei abgeschalteten Backups gesperrt. Die Android-App richtet Tabs, Menü und
  Hintergrundarbeiten nach `GET /auth/config` aus.
- **Alle Daten, Einstellungen und Geräte bleiben erhalten** – beim Wiedereinschalten ist alles sofort wieder da.
  Ein „Entfernen inklusive Daten“ gibt es bewusst nicht; Daten löscht man nur von Hand (z. B. Papierkorb, Gerät entfernen).

**Startseite:** Verwaltung → Module legt die Standard-Startseite fest (ein aktiver Bereich: Geräte, Backups, Dashboard,
Fotos, Dateien) und ob Nutzer ihre Startseite selbst wählen dürfen (Mein Konto, serverseitig je Konto gespeichert).
Fällt der gewählte Bereich weg, öffnet sich der Standard der Instanz, sonst der erste aktive Bereich.

### 2.10a Organisationen, Rollen, Rechte und Limits

Unter **Verwaltung → Organisationen** und **Rollen und Rechte** (Rechte `admin.orgs`, `admin.users`) steuerst du, wer was darf:

- **Rollen** sind Vorlagen mit Rechtebaum und Limits. Mitgeliefert: *Standard* (so viel wie normale Konten schon immer durften: alles außer
  Verwaltung), *Betrachter* (nur ansehen) und *Administrator* (alles). Eigene Rollen legst du dazu an; Rolle eines Kontos und einzelne
  Rechte/Limits je Konto stellst du unter **Konten → Rechte und Limits** ein (erlauben / verbieten / von der Rolle erben).
- **Rechte sind hierarchisch**: Ein Unterrecht (z. B. *Prozesse* unter *Betriebsdetails*) gilt nur, wenn auch das übergeordnete Recht gilt.
  Rechte eines abgeschalteten Moduls wirken nicht. Instanz-Administratoren (`is_admin`) haben immer alles.
- **Organisationen** gruppieren Konten. Die Rolle in der Organisation (Eigentümer, Administrator, Mitglied, Betrachter) legt fest, was jemand
  an Geräten der Organisation darf: Eigentümer und Administratoren verwalten sie, Betrachter sehen sie, Mitglieder sehen nur ihre eigenen.
  Ein Gerät ordnet sein Eigentümer im Web seiner Organisation zu. Die Sicherungen selbst (Durchsuchen, Wiederherstellen) bleiben beim
  Eigentümer: sie sind mit seinem Backup-Passwort verschlüsselt.
- **Limits** (leer = unbegrenzt): Backup-Server, Backup-PCs, Speicher für Backups/Fotos/Dateien, Display-Links, Freigaben, längste Aufbewahrung,
  Upload-Bandbreite der Agents. Wird ein Limit gesenkt, bleiben vorhandene Daten bestehen; blockiert wird nur Neues (Antwort
  `409 limit_reached`). Beim Backup-Speicher lehnt der Zugriffsfilter (`/internal/restic-auth`) neue Daten ab, sobald die zuletzt
  gemessene Belegung das Limit erreicht hat (die Belegung aktualisiert der Hintergrundjob alle paar Minuten, nicht sofort).
- **Protokoll**: Änderungen an Rollen, Rechten, Limits und Organisationen stehen unter **Verwaltung → Protokoll** (`audit_log`).
- **Update einer bestehenden Installation**: Die Migration legt die drei Rollen und eine Standard-Organisation (Name der Instanz) an. Alle
  Konten werden Mitglied (Instanz-Administratoren als Eigentümer, Rolle *Administrator*; alle anderen *Standard*). Geräte bleiben
  persönlich – für bestehende Konten ändert sich nichts. Stand `START_PAGE_USER_CHOICE=false` in der Verwaltung, fehlt der Standardrolle
  das Recht *Startseite wählen*.

### 2.11 Web-Oberfläche

Die Web-Oberfläche (`web/` im Repository) ist eine reine Browser-Anwendung ohne Build-Schritt: HTML, CSS und JavaScript-Module, die nginx direkt aus dem Checkout `/opt/polder/web` unter `https://polder.example.org/` ausliefert. Auf dem Server läuft dafür nichts zusätzlich (kein Node). Die API bleibt unverändert unter `/api/v1/`. Aufbau und Sicherheitsentscheidungen: `docs/KONZEPT.md`, Abschnitt 12.

Mit Anmeldung über Google: die Domain als „Autorisierte JavaScript-Quelle“ im OAuth-Client eintragen (Abschnitt 2.4).

**Auf einem bestehenden Server einschalten bzw. aktualisieren** (als root):

```
polder-update
/opt/polder/deploy/install.sh nginx
```

`polder-update` holt den Code (die Web-Oberfläche kommt damit automatisch mit), `install.sh nginx` installiert die erweiterte nginx-Konfiguration samt `/etc/nginx/snippets/polder-web-headers.conf`, prüft sie mit `nginx -t` und lädt nginx neu (bei einem Fehler bleibt die alte Konfiguration aktiv). Kontrolle:

```
curl -sI https://polder.example.org/ | grep -iE '^(HTTP|content-security-policy|cache-control)'
curl -s https://polder.example.org/api/v1/health
```

Erwartet: `HTTP/2 200`, eine `content-security-policy` und `cache-control: no-cache` für die Seite sowie `{"status":"ok"}` für die API. Danach im Browser `https://polder.example.org` öffnen und anmelden. Ein selbst registriertes Konto ist (Standard) zunächst „wartend“ (Freischaltung Abschnitt 4).

Was nginx für die Web-Oberfläche tut (`deploy/nginx/polder.conf`):

- `/` und alle unbekannten Pfade (`/alben`, `/papierkorb` …) liefern `index.html` (Single-Page-App); `/js/…` und `/css/…` liefern bei fehlenden Dateien echte 404.
- Nur `GET`/`HEAD`; gzip nur für die statischen Dateien (die API bleibt ohne Kompression).
- Header aus `polder-web-headers.conf`: strikte CSP (nur eigene Skripte und `accounts.google.com/gsi/…` für die Google-Anmeldung, keine fremden CDNs, `frame-ancestors 'none'`), `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy` (Kamera, Mikrofon, Standort … aus), `Cross-Origin-Opener-Policy: same-origin-allow-popups` (Google-Popup), HSTS, `nosniff`.
- `Cache-Control: no-cache`: Ohne Build gibt es keine Dateinamen mit Hash; der Browser fragt bei jedem Laden per ETag nach (meist `304`), dadurch gilt nach einem Update sofort der neue Stand.
- `/_sw/…` gibt es nur im Service Worker des Browsers (Video-Streaming und Downloads); kommt eine Anfrage bei nginx an, antwortet es mit 404.
- Die API-Orte (`/api/`, Downloads ohne Pufferung, Upload-Stücke, Ratenbegrenzung, Fehlerseiten 413/429) sind unverändert.

Dateien, Geräte und Backups (Web): Die Seite „Gerät hinzufügen“ bietet die von diesem Server gebauten Installer an (`GET /api/v1/clients`, Abschnitt 2.8); der Linux-Befehl nutzt die Adresse, unter der die Seite aufgerufen wurde. Datei- und ZIP-Downloads (`/api/v1/files/nodes/<id>/content|zip`, `POST /api/v1/files/zip`) sowie Snapshot-Downloads (`/api/v1/devices/<id>/snapshots/<snap>/download`) werden gestreamt; wie bei den Originalen sollten sie in nginx ohne Pufferung (`fastcgi_buffering off`) laufen. Die CSP der Web-Oberfläche muss dafür nicht angepasst werden.

Ratenbegrenzung: Die Web-Oberfläche hält sich selbst unter der API-Grenze (20 Anfragen/s je IP): einzelne Vorschauen höchstens 8/s, Vorschau-Pakete höchstens 2 gleichzeitig, die Medienliste wird in Seiten zu 1000 geladen. Statische Dateien zählen nicht zur Grenze.

Daten im Browser: Mit „Angemeldet bleiben“ (Standard) liegen Token (`localStorage`) und die schlanke Medienliste (IndexedDB, ohne Bilder) im Browser; ohne Haken nur das Token im `sessionStorage` des Tabs. Vorschaubilder und Originale liegen nur im Arbeitsspeicher bzw. im normalen HTTP-Cache des Browsers. „Abmelden“ widerruft die Sitzung auf dem Server und löscht Token und Medienliste; der Browser erscheint unter „Sicherung & Geräte“ wie ein Handy (eine Sitzung je Browser über die `installationId`) und lässt sich dort auch aus der Ferne abmelden.

## 3. Hauptschlüssel offline sichern

Der Hauptschlüssel (KEK) liegt nur auf dem Server und wird **nie** auf die Storage Box kopiert (auch nicht im Konfigurations-Backup). **Geht er verloren, sind alle Fotos und Videos unwiederbringlich verloren (Totalverlust).** Auch ein Backup der Datenbank hilft dann nicht.

Der Schlüssel wird beim Erzeugen einmal im Terminal angezeigt. Danach Datei auf den eigenen Rechner holen und dort drucken:

```
scp root@polder.example.org:/etc/polder/keys/kek-1 .
cat kek-1
qrencode -t PNG -o kek-1.png -r kek-1
```

Sicherungsregeln:

- **Papier:** Base64-Zeile und QR-Code ausdrucken, Version im Dateinamen/auf dem Blatt vermerken.
- **USB-Stick:** Datei `kek-1` kopieren, Stick abziehen und wegschließen.
- **Zwei getrennte Orte** (z. B. Tresor und Bankschließfach). Nie in Cloud-Speicher, nie per Mail.
- Dasselbe gilt für die **pgBackRest-Passphrase** (`/etc/pgbackrest/conf.d/10-cipher.conf`) und den **privaten age-Schlüssel**. Bei jeder Schlüsselrotation (Abschnitt 10) kommt die neue Datei dazu; alte Versionen **bleiben** aufbewahrt, denn ältere Datenbank-Backups brauchen sie.
- Die Sicherung prüfen: Base64 vom Papier abtippen bzw. QR scannen und mit `kek-1` vergleichen.

```
diff <(cat kek-1) <(printf '%s\n' '…abgetippter Schlüssel…')
```

Lokale Kopien danach löschen:

```
shred -u kek-1 kek-1.png
```

## 4. Konten freischalten, sperren, Admin

Am einfachsten in der Weboberfläche unter Verwaltung → Konten. Per CLI:

```
sudo -u polder /opt/polder/server/bin/polder user:list [--status=pending]
sudo -u polder /opt/polder/server/bin/polder user:set <id> --status=active          # freischalten
sudo -u polder /opt/polder/server/bin/polder user:set <id> --status=blocked         # sperren (beendet alle Sitzungen)
sudo -u polder /opt/polder/server/bin/polder user:set <id> --admin=1                # Administrator (erhält Alarme)
sudo -u polder /opt/polder/server/bin/polder user:create --email=… [--name=…] [--admin]
sudo -u polder /opt/polder/server/bin/polder user:password <id> [--password-stdin]  # beendet die Sitzungen
```

Änderungen stehen im `audit_log` (wer, was; ohne Passwörter). Das eigene Konto lässt sich nicht sperren oder
herabstufen, und der letzte aktive Administrator bleibt erhalten.

## 5. Sitzungen widerrufen

```
sudo -u polder /opt/polder/server/bin/polder session:list
sudo -u polder /opt/polder/server/bin/polder session:revoke <id>
```

Verlorenes Handy: Sitzung des Geräts widerrufen; bei Verdacht auf Missbrauch zusätzlich das Konto sperren (Abschnitt 4).

Dashboard-Displays (Links, die das Dashboard ohne Anmeldung zeigen; sonst im Web unter Dashboard → „Dashboard-Displays“):

```
sudo -u polder /opt/polder/server/bin/polder dashboard:display create --user=<id> --label="Büro-Monitor" [--desktops]
sudo -u polder /opt/polder/server/bin/polder dashboard:display list [--user=<id>]
sudo -u polder /opt/polder/server/bin/polder dashboard:display revoke <id>
```

`create` gibt den Link einmalig aus (in der DB steht nur der Hash). Abrufe laufen über `/api/v1/display/` mit eigener nginx-Zone `polder_display`; das Token steht im Header `X-Display-Token` und erscheint nicht im Access-Log. Die Reihenfolge der Server-Kacheln legt jeder Nutzer im Web selbst fest (Dashboard → „Server anordnen“); sie gilt auch auf seinen Displays (nach spätestens 30 s). Zurücksetzen auf alphabetisch im Web („Alphabetisch“) oder per SQL `DELETE FROM dashboard_server_order WHERE user_id = <id>;` (Migration `0026_dashboard_server_order.sql`, `polder-update` genügt; keine nginx-Änderung).

## 6. Google-Takeout-Import

Die ZIPs kommen nie auf die Storage Box (Snapshots würden die Klartext-Kopien aufbewahren), sondern auf ein temporäres Volume.

Der Import kennt drei **Produktgruppen** (`--products=photos,drive,other`, Standard: alle drei): **Google Fotos** → Fotos/Videos wie bisher, **Google Drive** (`Takeout/Drive/…`, inkl. „Computer“-Sicherungen) → „Dateien/Google Drive/…“ mit Originalstruktur und Änderungszeit, **übrige Produkte** (Mail, Kalender, YouTube, Chrome …) → je Produkt ein stark komprimiertes Archiv „Dateien/Google Takeout/<Produkt>.tar.xz“. Für einen kompletten Export mit allen Produkten (z. B. mehrere TB) gilt zusätzlich Abschnitt 6.1.

**Export bei Google vorbereiten.** Format: **ZIP** (nicht `.tgz`, andere Archive liest der Import nicht), Größe pro Datei z. B. 2, 10 oder 50 GB. Sollen nur Fotos übernommen werden, unter takeout.google.com zuerst „Alle auswählen“ abwählen und **nur „Google Fotos“** auswählen und den Import mit `--products=photos` starten – ein Export mit allen Google-Produkten ist deutlich größer als die Fotomenge.

1. Beim Hoster ein **Volume** (bzw. eine zusätzliche Platte) anlegen und an den Server anhängen (Dateisystem ext4). Größe nach der **tatsächlichen Fotomenge**: Summe der hochzuladenden ZIPs plus ca. 10 %, mindestens 10 GB. Ein Volume lässt sich später vergrößern, aber nicht verkleinern.
2. Auf dem Server einbinden (die Gerätekennung steht in der Console):

```
mkdir -p /mnt/import
mount -o discard,defaults /dev/disk/by-id/scsi-0HC_Volume_<id> /mnt/import
```

3. Die Takeout-ZIPs per SFTP als root nach `/mnt/import` hochladen. Vorher prüfen, dass das Volume wirklich eingebunden ist, sonst landen die Dateien auf der Systemplatte (40 GB!):

```
findmnt /mnt/import
```

Danach sicherstellen, dass `polder` sie lesen darf:

```
chmod -R a+rX /mnt/import
```

4. Benutzer-ID des Ziel-Kontos ermitteln und den Import starten. **Immer mit `--max-pending-gb=5`**: Der Standard (20 GB) ist auf kleinen Server-SSDs (40 GB) zu groß; der Wert begrenzt, wie viel Klartext gleichzeitig im Spool auf die Storage Box wartet.

```
sudo -u polder psql polder -Atc "SELECT id, email FROM users;"
sudo -u polder /opt/polder/server/bin/polder import:takeout --user=<id> --max-pending-gb=5 /mnt/import
```

Der Befehl legt den Lauf an (gibt die Lauf-ID aus) und plant den Job `import.run` ein; die Arbeit macht der Dienst `polder-worker@import` im Hintergrund (läuft auch nach Abbruch der SSH-Sitzung weiter, der Befehl selbst ist sofort fertig). Fortschritt und Protokoll:

```
sudo -u polder /opt/polder/server/bin/polder import:status
sudo -u polder /opt/polder/server/bin/polder import:status <run-id>
journalctl -fu polder-worker@import
```

Im Job-Betrieb zeigt das Journal nur Phasenwechsel, Wartezeiten und Fehler; Zeilen je Datei und den xz-Fortschritt gibt es nur mit `--foreground` (siehe unten und 6.1). Den Fortschritt je Produktgruppe zeigt `import:status <run-id>`.

Liegen im Importverzeichnis außer den ZIP-Dateien noch andere Dateien (halb kopierte Downloads wie `*.crdownload`/`*.part`, fremde Daten auf einer Freigabe), warnt der Befehl beim Anlegen: Sie würden als entpackter Export mitgelesen (Fotos/Videos als Medien, der Rest nach „Sonstiges.tar.xz“). Dann den Lauf nicht weiterlaufen lassen, aufräumen bzw. die ZIPs in ein eigenes Verzeichnis legen und neu anlegen.

Alternativ im Vordergrund, geschützt vor SSH-Abbruch durch systemd (`--foreground` ist dabei nötig, sonst wird nur der Job eingeplant):

```
systemd-run --unit=polder-takeout --uid=polder --gid=polder --working-directory=/opt/polder/server /opt/polder/server/bin/polder import:takeout --user=<id> --max-pending-gb=5 --foreground /mnt/import
journalctl -fu polder-takeout
```

5. Bericht ansehen (importiert, Duplikate, ohne JSON, Fehler):

```
sudo -u polder /opt/polder/server/bin/polder import:report <run-id>
```

6. Der Import ist fortsetzbar. Bei Abbruch **nicht** denselben Befehl noch einmal mit `--user` starten (das legt einen neuen Lauf an), sondern den vorhandenen fortsetzen:

```
sudo -u polder /opt/polder/server/bin/polder import:takeout --resume=<run-id> --max-pending-gb=5
```

Währenddessen den Spool beobachten (`polder-healthcheck`); der Import wartet, bis der Worker hinterherkommt. Bei knappem Platz (Spool unter 15 % frei) wartet er ebenfalls.
7. Nach erfolgreichem Import **Volume aushängen und in der Hetzner Console löschen** (enthält Klartext):

```
umount /mnt/import
```

### 6.1 Kompletter Export: Fotos, Drive und übrige Produkte

Beispiel: 605 ZIP-Dateien à 2 GB (3,5 TB, 64 Produkte inkl. Drive mit „Computer“-Sicherungen) auf einer CIFS-Freigabe unter `/mnt/import`; der Server hat 40 GB SSD und 4 GB RAM. Der Import liest jede ZIP-Datei direkt von der Freigabe (nichts wird vorher entpackt) und ist jederzeit abbrechbar und fortsetzbar.

**Ablauf** (ein Lauf, die Phasen folgen automatisch aufeinander; `polder import:status <run-id>` zeigt die aktuelle Phase):

1. **Indizieren** – alle ZIP-Verzeichnisse lesen, jeden Eintrag einer Produktgruppe zuordnen (`Takeout/Google Fotos|Google Photos/…` → Fotos, `Takeout/Drive/…` bzw. `Takeout/Google Drive/…` → Drive, jeder andere Ordner unter `Takeout/` → übriges Produkt mit diesem Namen, Dateien direkt in `Takeout/` wie `archive_browser.html` → Produkt „Takeout“, Unerwartetes außerhalb von `Takeout/` → Produkt „Sonstiges“).
2. **Fotos** zuordnen und importieren (wie bisher, Spool-Grenze `--max-pending-gb`).
3. **Drive**: jede Datei wird aus dem ZIP in den Spool gestreamt (SHA-256 beim Kopieren) und unter „Dateien/Google Drive/<Pfad unterhalb von Drive/>“ abgelegt; leere Ordner werden angelegt. Namen, die in „Dateien“ nicht erlaubt sind (Steuerzeichen, `\`, über 255 Byte), werden bereinigt; Namen, die sich nur in Groß-/Kleinschreibung unterscheiden, und Datei/Ordner gleichen Namens bekommen „Name (2)“ – beides steht im Bericht. Gleicher Pfad in zwei ZIP-Teilen: gleicher Inhalt → nichts Neues, anderer Inhalt → neue Version.
4. **Übrige Produkte → Arbeitsfläche**: Die Einträge werden je Produkt an ein TAR auf der **Arbeitsfläche** angehängt (Standard `<quelle>/.luma-staging/<run-id>/`, also auf der Import-Freigabe, **nie** auf der Server-SSD; anders mit `--staging-dir=<pfad>`). Der Import überspringt diesen Ordner beim Lesen der Quelle.
5. **Packen** (Phase `packing`, erst wenn alle ZIPs gelesen sind): je Produkt `xz -9 -T2 --memlimit-compress=1500MiB` → `<Produkt>.tar.xz` (wegen des Speicherlimits läuft `-9` mit einem Thread). Besteht ein Teil zu mindestens 90 % aus schon komprimierten Dateien (Videos, Fotos, Audio, ZIP, Office, PDF – typisch YouTube), nimmt der Import `xz -0 -T2`: gleich groß, aber etwa viermal so schnell. Produkte über 20 GB (unkomprimiert, `--part-gb`) werden an Eintragsgrenzen geteilt: `<Produkt> Teil 1.tar.xz`, `Teil 2` … Jede fertige Datei wird nach „Dateien/Google Takeout/“ übernommen (Kopie in den Spool, dann wie jede Datei verschlüsselt auf die Storage Box) und sofort von der Arbeitsfläche gelöscht. Passt eine gepackte Datei als Ganzes nicht in den Spool (z. B. ein einzelnes großes Postfach, das sich nicht an Eintragsgrenzen teilen lässt), wird sie in Stücke geteilt, die in den freien Spool passen: `Mail.tar.xz.001`, `.002` … (wiederherstellen: `cat Mail.tar.xz.0* > Mail.tar.xz`). Am Ende wird die Arbeitsfläche entfernt.

**Freigabe einbinden.** Die Freigabe muss für `polder` **beschreibbar** sein (Arbeitsfläche), z. B.:

```
mount -t cifs //<server>/<freigabe> /mnt/import -o credentials=/root/import.cred,uid=polder,gid=polder,file_mode=0660,dir_mode=0770,vers=3.1.1
findmnt /mnt/import
```

Die Freigabe wird nach einem Neustart nicht von selbst wieder eingebunden (bei Bedarf Eintrag in `/etc/fstab` mit `_netdev,nofail`). Fehlt sie, hält der Import an („Freigabe nicht eingebunden?“, Lauf `failed`), statt jede Datei als Fehler zu vermerken: einbinden und mit `--resume` fortsetzen.

Ist die Freigabe eine Hetzner Storage Box: ZIPs und Arbeitsfläche sind Klartext. Dort die automatischen Snapshots ausschalten und nach dem Löschen der ZIPs vorhandene Snapshots löschen; nie in das Verzeichnis von `/mnt/storagebox` legen. Liegt sie auf derselben Box wie der Polder-Speicher, zählen ZIPs und Arbeitsfläche gegen deren Kontingent – vorher prüfen, dass ZIPs + Arbeitsfläche + die verschlüsselten Kopien aller übernommenen Daten hineinpassen (`polder storage:status`).

**Platzbedarf.**
- *Import-Freigabe:* zusätzlich zu den ZIPs ≈ **Größe der übrigen Produkte (unkomprimiert)** plus die größte gepackte Datei (höchstens 20 GB). Die TARs aller übrigen Produkte liegen bis zur Phase `packing` vollständig auf der Arbeitsfläche; beim Packen schrumpft der Bedarf Teil für Teil. Die Größe zeigt `polder import:status <run-id>` nach dem Indizieren in der Zeile „Übrige Produkte“ (Spalte „Daten“, hintere Zahl). Ist die Arbeitsfläche voll, bricht der Import mit „Arbeitsfläche … voll“ ab; Platz schaffen und fortsetzen.
- *Server-SSD (Spool):* wie bisher höchstens `--max-pending-gb` (5 GB) wartende Dateien. Jede Datei muss **als Ganzes** in den Spool passen (Größe plus `SPOOL_MIN_FREE_PERCENT`, bei 40 GB also rund 6 GB Reserve). Passt sie nicht, wartet der Import zuerst auf den Storage-Worker. Eine gepackte Datei der übrigen Produkte wird danach in passende Stücke geteilt (siehe oben, Punkt 5). **Seit dem Direktmodus (14.1)** gehen Fotos/Videos und Drive-Dateien ab `SPOOL_DIRECT_THRESHOLD_GB` (4 GB) bzw. jede, die gerade nicht in den Spool passt, beim Lesen aus dem ZIP verschlüsselt direkt auf die Box – auch Dateien größer als die SSD (z. B. die 24/31-GB-Videos oder VM-Abbilder einer „Computer“-Sicherung). Frühere Fehler „… passt nicht in den Spool“ holt `--resume` nach (wiederholt Fehler-Einträge). Bricht die Übertragung eines solchen Eintrags ab, beginnt er beim nächsten Versuch von vorn; ist die Box weg, hält der Import an. Nur die gepackten übrigen Produkte (TAR-Teile) brauchen weiterhin Platz im Spool.
- *RAM:* xz braucht mit `-9` bis zu 1,5 GB (mit `-0` wenige MB), der Import selbst wenig (alles wird gestreamt).

**Dauer.** Lesen der ZIPs über CIFS ≈ Netzwerkdurchsatz (bei 50–100 MB/s rund 10–20 h für 3,5 TB). xz ist der Engpass: `-9` (Text: Mail, Kalender, Aktivitäten …) schafft auf einem kleinen Server (2 vCPU) grob 1–1,5 MB/s (**etwa 4–5 GB pro Stunde**), `-0` mit 2 Threads für schon komprimierte Inhalte grob 5 MB/s (**etwa 15–20 GB pro Stunde**) – 1 TB YouTube-Videos dauert also rund 2–3 Tage, 50 GB Mail etwa einen halben Tag. In dieser Zeit sind beide Kerne ausgelastet. Das Protokoll zeigt den xz-Fortschritt etwa jede Minute („xz 42 % …“, nur mit `--foreground`). Abbrechen (Strg-C bzw. `systemctl stop`) ist jederzeit möglich; ein angefangener xz-Teil beginnt beim Fortsetzen von vorn, fertige Teile und übernommene Stücke bleiben.

**Vor dem Start:** alle ZIP-Dateien **vollständig** auf die Freigabe kopieren (Anzahl mit der Liste bei Google vergleichen) und sonst nichts in `/mnt/import` ablegen. ZIPs, die erst während des Laufs dazukommen, sieht der Lauf zunächst nicht; `import:status` meldet sie dann („Quelle(n) noch nicht gelesen“), `--resume` übernimmt sie.

**Starten** (am besten in `screen` mit `--foreground`, damit der Import das Abmelden übersteht und jede Datei sowie der xz-Fortschritt sichtbar sind; ohne `--foreground` wird nur der Job für `polder-worker@import` eingeplant und der Befehl ist sofort fertig – auch das ist möglich, Fortschritt dann nur über `import:status`):

```
apt install screen          # falls nicht vorhanden
screen -S takeout
sudo -u polder /opt/polder/server/bin/polder import:takeout --user=<id> --max-pending-gb=5 --foreground /mnt/import
# lösen: Strg-A, dann D – wieder verbinden: screen -r takeout
```

Mögliche Zusatzoptionen beim Anlegen: `--products=drive,other` (nur bestimmte Gruppen), `--staging-dir=/mnt/anderes/polder-staging` (Arbeitsfläche woanders, muss außerhalb der Quelle liegen), `--part-gb=20`. Sie stehen danach beim Lauf fest. Fortsetzen nach Abbruch, Neustart oder Fehler (fehlerhafte Einträge werden dabei erneut versucht):

```
sudo -u polder /opt/polder/server/bin/polder import:takeout --resume=<run-id> --max-pending-gb=5 --foreground
```

**Status prüfen.**

```
sudo -u polder /opt/polder/server/bin/polder import:status <run-id>   # Phase, Fortschritt je Produktgruppe
sudo -u polder /opt/polder/server/bin/polder import:report <run-id>   # zusätzlich Archive, Problemfälle (--csv=<datei>)
```

Beide zeigen je Produktgruppe Einträge, übernommen, offen (bei den übrigen Produkten: davon im TAR, Archive fertig/gesamt), Fehler und Datenmenge, und am Ende entweder **„Alle drei Produktgruppen fertig – ZIP-Dateien können gelöscht werden.“** oder „Noch nicht fertig – ZIP-Dateien NICHT löschen:“ mit der Liste, was fehlt (offene Einträge, Fehler, nicht übernommene Archive, nicht lesbare oder noch nicht gelesene ZIPs, nicht ausgewählte Produktgruppen, übernommene Dateien, die noch nicht geprüft auf der Storage Box liegen). Dateien im Google-Fotos-Ordner, die keine Fotos/Videos sind, landen in „Google Takeout/Google Fotos.tar.xz“.

**Wann die ZIPs gelöscht werden dürfen.** Erst wenn `import:report` die Zeile „Alle drei Produktgruppen fertig“ zeigt – direkt nach dem Ende des Laufs meist noch nicht, weil der Storage-Worker die letzten Dateien noch auf die Storage Box schreibt; einige Stunden später erneut prüfen. Bleiben Fehler übrig, die sich auch mit `--resume` nicht beheben lassen (z. B. defekter Eintrag im Export), die Liste mit `sudo -u polder … import:report <run-id> --csv=/tmp/takeout-probleme.csv` sichern (`polder` darf nicht nach `/root` schreiben), bewusst entscheiden und die betroffenen Dateien ggf. bei Google erneut exportieren.

**Aufräumen.**
- Die Arbeitsfläche entfernt der Import selbst, sobald alle Archive übernommen sind. Reste eines abgebrochenen oder verworfenen Laufs: `rm -r /mnt/import/.luma-staging/<run-id>` (nur wenn dieser Lauf nicht mehr fortgesetzt wird). Fehlt die Arbeitsfläche eines laufenden Laufs ganz, hält der Import mit „Arbeitsfläche … fehlt (Freigabe nicht eingebunden?)“ an; ist sie wirklich verloren, das Verzeichnis leer anlegen (`sudo -u polder mkdir -p …`) und fortsetzen – die betroffenen Einträge werden dann erneut gelesen.
- ZIPs löschen (siehe oben), danach Freigabe aushängen: `umount /mnt/import`, Zugangsdaten (`/root/import.cred`) löschen.

### 6.2 Import-Freigabe per SFTP (rclone) statt Kernel-SMB

Der Takeout-Import kann seine Quelle auch über einen eigenen rclone-Mount lesen – dann teilt er sich keine Kernel-SMB-Sitzung mehr mit den Polder-Mounts (beim Ausfall hingen alle SMB-Mounts gemeinsam). Voraussetzung: ein **eigener Sub-Account** für den Import (z. B. `u123456-sub3`, Basisverzeichnis `google import`) mit **SSH-Support** in der Hetzner Console; nie den Daten-Sub-Account verwenden. Laufende Downloads vorher beenden und eine handgemachte CIFS-Einbindung aushängen (`umount /mnt/import`). Dann:

```
IMPORT_USER=u123456-sub3 /opt/polder/deploy/install.sh import-mount
```

Host wie die übrigen Mounts (`IMPORT_HOST`), Passwort für den einmaligen Schlüssel-Upload aus `IMPORT_PASSWORD`, `/root/import.cred` oder per Abfrage. `IMPORT_PATH` ist der Pfad **relativ zum Basisverzeichnis** des Sub-Accounts: leer, wenn das Basisverzeichnis selbst „google import“ ist; mit dem Haupt-Account z. B. `IMPORT_PATH="google import"` (Leerzeichen sind erlaubt). Ergebnis: Dienst `polder-storagebox@import`, Mount `/mnt/import` (Besitzer `polder`, schreibbar), startet nach einem Neustart von selbst, wird vom Watchdog nicht überwacht. Entfernen: `systemctl disable --now polder-storagebox@import && rm /etc/polder/rclone/import.env`.

**Parallele Downloads begrenzen.** Dieser Mount arbeitet mit `--vfs-cache-mode writes` (Browser-Downloads schreiben verstreut und benennen um): **Jede Datei liegt zuerst vollständig in `/var/cache/polder-rclone/import` auf der 40-GB-SSD** und wird 5 s nach dem Schließen hochgeladen; noch nicht hochgeladene Dateien kann rclone nicht verdrängen. 247 parallele Downloads à 2 GB passen nicht – höchstens **3–5 gleichzeitig** (in Chromium: nicht alle Links auf einmal anklicken; `chrome://downloads` beobachten) und `df -h /` im Blick behalten; der Spool braucht seinen Platz (`SPOOL_MIN_FREE_PERCENT`). Größere Mengen besser direkt auf die Box laden (z. B. vom eigenen Rechner per SFTP, Port 23) statt über den Server.

**Arbeitsfläche nicht auf diesem Mount.** Der Import hängt an die TARs der übrigen Produkte immer wieder an (`c+b`/`r+b`); auf einem rclone-Mount würde dabei jedes Mal das ganze TAR herunter- und wieder hochgeladen. Für Läufe mit übrigen Produkten die Arbeitsfläche auf ein Hetzner-Volume legen (`--staging-dir=/mnt/volume/polder-staging`, Abschnitt 6) oder nur `--products=photos,drive` über diesen Mount importieren. Das Lesen der ZIPs (wahlfreier Zugriff) funktioniert direkt.

## 7. Updates

```
polder-update
```

`<VERSION>` steht in dieser Anleitung für die PHP-Version des Servers (Standard 8.4 auf Debian 13; mit `PHP_VERSION=…` beim Installieren änderbar). Pool, Socket, Unit und die Skripte (`polder-update`, `polder-healthcheck`, `polder-storage-add`) nutzen diese Version bzw. erkennen sie am vorhandenen Pool.

Das Skript führt aus: Scheduler und Worker anhalten (laufende Jobs werden sauber beendet, bis zu 120 s), `git pull --ff-only`, `composer install --no-dev --optimize-autoloader`, `db:migrate`, PHP-FPM neu laden, Worker und Scheduler wieder starten, danach den polder-agent neu bauen (nur bei neuem Stand, Abschnitt 15.1). Die Worker laufen also nie mit altem Code gegen das neue Schema; PHP-FPM liefert bis zum Neuladen den alten Code aus (`opcache.validate_timestamps=0` im Pool – Änderungen an PHP-Dateien wirken deshalb immer erst nach `systemctl reload php<VERSION>-fpm`). Bricht das Skript ab (z. B. Migration fehlgeschlagen), bleiben Worker und Scheduler angehalten; die Meldung nennt den Befehl, um sie wieder zu starten. Die Web-Oberfläche (`web/`) wird direkt aus dem Checkout ausgeliefert und ist mit dem `git pull` aktualisiert; offene Browser-Tabs laden den neuen Stand beim nächsten Neuladen (der Service Worker aktualisiert sich selbst). Es bricht bei lokalen Änderungen im Checkout ab. Hat sich etwas unter `deploy/` geändert (Units, nginx, PHP-Konfiguration), weist es darauf hin; dann die passenden Schritte wiederholen:

```
/opt/polder/deploy/install.sh services
/opt/polder/deploy/install.sh nginx
/opt/polder/deploy/install.sh app
```

Nach `install.sh services` die geänderten Units übernehmen: `systemctl restart polder-storage-watchdog 'polder-worker@*'` (Worker beenden laufende Jobs sauber).

### Storage-Box-Aufteilung oder Zugangsdaten ändern

Wird an den Mounts etwas geändert (anderer Sub-Account, anderes Layout), stehen Dienste still, bis die Mounts neu sind. `install.sh storagebox` bricht ab, wenn noch ein anderes Layout eingebunden ist (Meldung nennt Quelle und Erwartung):

```
systemctl stop polder-scheduler.timer polder-storage-watchdog polder-worker@{storage,media,packs,maintenance,import,backup} 'polder-rest-server@*' php<VERSION>-fpm
systemctl stop mnt-storagebox.automount mnt-storagebox.mount 'mnt-storagebox\x2dverify.automount' 'mnt-storagebox\x2dverify.mount' 'mnt-storagebox\x2dbackup.automount' 'mnt-storagebox\x2dbackup.mount'
findmnt -t cifs
```

`findmnt` muss leer sein (sonst `umount -l <Pfad>`). Dann `STORAGEBOX_*`-Variablen setzen und `install.sh storagebox`, `services`, `backup` ausführen. Bei SFTP statt der Mount-Units die Dienste stoppen (`systemctl stop 'polder-storagebox@*'`); die Zugänge stehen in `/etc/polder/rclone/<instanz>.env`. Pfade in `polder.env`: `STORAGE_DIR=/mnt/storagebox`, `STORAGE_MARKER=/mnt/storagebox/.polder-mount-marker`, `STORAGE_VERIFY_DIR=/mnt/storagebox-verify`.

Betriebssystem-Sicherheitsupdates laufen automatisch (unattended-upgrades, ohne automatischen Neustart). Nach Kernel-Updates gelegentlich neu starten; Worker und Mount kommen von selbst wieder.

### Weitere Storage Box anbinden

Reicht der Platz nicht mehr, kommt eine weitere Storage Box in den **Speicherpool** (Konzept: `docs/KONZEPT-DATEIEN-BACKUP.md`, Abschnitt 2). Es wird **nur aufgefüllt**, nicht gespiegelt: Vorhandene Dateien bleiben, wo sie sind; neue Dateien (Originale, Vorschau-Pakete, Dateien) und neue Geräte-Backup-Repositories kommen auf die erreichbare Box mit dem **meisten freien Platz**, die neue Dateien annimmt. Frei heißt: Kapazität − belegt − Reserve (5 % der Kapazität, mindestens 50 GB; einstellbar mit `STORAGE_RESERVE_PERCENT` und `STORAGE_RESERVE_MIN_GB` in `polder.env`). Kapazität und Belegung misst der Server alle 10 Minuten auf dem Mount (`statvfs`, die Storage Box meldet ihre echte Größe).

Wann: Die Push-Warnung „Storage Box fast voll“ kommt, sobald die Box mit dem meisten Platz zu 85 % belegt ist. Ist auf keiner Box mehr Platz, kommt die kritische Meldung (Push + Mail) „Speicher voll – weitere Storage Box anbinden“, und neue Uploads werden mit `507 insufficient_storage` abgelehnt (die App versucht es später erneut). Übersicht jederzeit:

```
sudo -u polder /opt/polder/server/bin/polder storage:list
```

Die bestehende Box ist **Box 1** (Pfade aus `polder.env`). Weitere Boxen bekommen die Nummern 2, 3, … Die Nummer bestimmt Mountpunkte, Unit-Namen und den Port des rest-servers für Geräte-Backups (`8100 + Nummer`). Datenbank- und Konfigurations-Backups bleiben auf Box 1; eine weitere Box braucht **nur einen Daten-Sub-Account**.

**1. Hetzner Console** (console.hetzner.com → Projekt „Polder“ → Storage Boxes):

1. Beim Anbieter einen weiteren Speicher anlegen (z. B. „Storage Box erstellen“ im selben Rechenzentrum wie der Server), Name z. B. `polder-box2`. Hostname der neuen Box notieren (`uYYYYYY.your-storagebox.de`).
2. In der neuen Box unter **Einstellungen**: **SSH-Support** an (SMB-Modus: **Samba-Unterstützung**), **Externe Erreichbarkeit** aus. Unter **Snapshots** einen **automatischen Snapshot-Plan** anlegen (täglich, 14 Snapshots) – Snapshots sind die Sicherung der Originale und gelten je Box.
3. Unter **Sub-Accounts** → „Sub-Account erstellen“: **Basisverzeichnis `polder`**, SSH-Support an (SMB-Modus: Samba an), Externe Erreichbarkeit aus, nicht auf „nur lesen“ stellen. **Passwort nur aus Buchstaben und Ziffern**, mindestens 20 Zeichen. Den Benutzernamen notieren (`uYYYYYY-sub1`). Den Haupt-Account der Box nicht auf dem Server verwenden.

**2. Server** (als root):

```
polder-storage-add 2 uYYYYYY.your-storagebox.de uYYYYYY-sub1
```

Das Skript fragt das Passwort des Sub-Accounts verdeckt ab (zweimal) und

- schreibt die Zugangsdaten nach `/etc/polder/storagebox-2.cred` (0600 root),
- erzeugt die Units `mnt-storagebox\x2d2.mount/.automount` (Daten, `/mnt/storagebox-2`) und `mnt-storagebox\x2dverify\x2d2.mount/.automount` (schreibgeschützter Prüf-Mount ohne Cache, `/mnt/storagebox-verify-2`) mit denselben Optionen wie Box 1 (SMB 3.1.1, `seal`) und aktiviert sie,
- legt Marker, `data/` und `restic/` auf der Box an und prüft Schreiben/Lesen sowie den Schreibschutz des Prüf-Mounts,
- schreibt `/etc/polder/storageboxes.d/box2.conf` (Pfade, Units, Zustandsdateien) für Watchdog und Healthcheck und startet den Watchdog neu,
- trägt die Box im Speicherpool ein (`polder storage:register`) und zeigt `polder storage:list`.
- ergänzt `/mnt/storagebox-<nr>/` in `open_basedir` des PHP-FPM-Pools, falls noch nicht enthalten (die Vorlage enthält die Boxen 2–9), und lädt PHP-FPM neu – sonst könnte die API Dateien dieser Box nicht ausliefern,
- richtet `polder-rest-server@<nr>` (Port `8100 + nr`) für die Geräte-Backups ein.

Läuft Box 1 per SFTP (Standard), bindet das Skript die neue Box ebenfalls per SFTP ein: statt Zugangsdatei und Mount-Units ein SSH-Schlüssel `/etc/polder/storagebox-<user>.key` (Upload per `install-ssh-key` mit dem abgefragten Passwort, Host-Key-Abgleich wie bei `install.sh`) und die Dienste `polder-storagebox@box<nr>` (Daten) und `polder-storagebox@verify-box<nr>` (Prüf-Mount); `STORAGEBOX_TRANSPORT=smb|sftp` erzwingt einen Weg. Erneut aufrufen ist gefahrlos (vorhandene Zugangsdaten werden weiterverwendet, Units und Eintrag aktualisiert). Sonderfälle wie bei `install.sh`: `STORAGEBOX_PASSWORD` (statt Abfrage), `STORAGEBOX_SHARE`, `STORAGEBOX_DATA_SUBDIR`.

**3. Prüfen:**

```
polder-healthcheck
cat /run/polder/storage-2.state /run/polder/verify-2.state
sudo -u polder /opt/polder/server/bin/polder storage:status --box=box2
```

Eine Box für Neues sperren (z. B. weil sie geräumt werden soll) bzw. wieder freigeben – vorhandene Dateien bleiben dort und werden weiter gelesen und geprüft:

```
sudo -u polder /opt/polder/server/bin/polder storage:set box2 --accepts-new=0
sudo -u polder /opt/polder/server/bin/polder storage:set box2 --accepts-new=1
```

Ohne Skript (z. B. eigene Mounts) lässt sich eine Box auch direkt eintragen: `polder storage:register --name=box2 --data-dir=/mnt/storagebox-2 --verify-dir=/mnt/storagebox-verify-2 --marker=/mnt/storagebox-2/.polder-mount-marker [--state-file=… --verify-state-file=…]`. Ein Entfernen von Boxen ist nicht vorgesehen; Dateien werden nicht zwischen Boxen verschoben.

**Ausfall einer Box:** Watchdog, Healthcheck, `monitor.check`, Scrubbing, `recover:scan` und `storage:status` arbeiten je Box. Fällt Box 2 aus, kommt „Storage Box box2 nicht erreichbar“; nur Dateien dieser Box sind betroffen (Lesen `503`, ihre Speicher-, Prüf- und Löschjobs warten, Scrubbing holt sie eine Stunde später nach). Neue Uploads gehen auf die übrigen Boxen. `GET /api/v1/health` meldet `degraded`, solange eine Box mit Daten fehlt oder keine Box Neues annehmen kann (welche, steht nur im Log). Neu einbinden wie unter „Storage Box nicht erreichbar“ (Abschnitt 11) mit `/mnt/storagebox-2` und `mnt-storagebox\x2d2.*`.

**Wiederherstellung:** Das Konfigurations-Backup enthält `/etc/polder` (Zugangsdaten, `storageboxes.d/`) und die Units weiterer Boxen. Auf einem neuen Server (8.2) nach dem Einspielen des Konfigurations-Backups je Box `polder-storage-add <nr> <host> <user>` aufrufen (die Zugangsdaten werden übernommen). Ist die Datenbank verloren (8.3), die Boxen **vor** `recover:scan` wieder eintragen:

```
for f in /etc/polder/storageboxes.d/box*.conf; do sudo -u polder /opt/polder/server/bin/polder storage:register --conf="$f"; done
sudo -u polder /opt/polder/server/bin/polder recover:scan
```

### Storage Box per SFTP (rclone): Aufbau, Umstellung, Rückweg

**Warum.** Am Abend des Ausfalls (ab 21:10 UTC) lehnte die Box die SMB-Anmeldungen der Sub-Accounts mit `STATUS_LOGON_FAILURE (-13)` ab; danach hing **jeder** neue Kernel-SMB-Mount, auch mit dem Haupt-Account, über IPv4 und mit `nosharesock`. Der alte Watchdog startete alle paar Sekunden einen neuen Versuch: über 1300 `mount.cifs`-Prozesse im Zustand D, die sich nicht beenden ließen. SFTP (Port 23) funktionierte die ganze Zeit; geholfen hat nur ein Neustart. Kernel-SMB hält Sitzungen im Kernel – hängt dort etwas, lässt es sich nicht abbrechen. Deshalb laufen die Mounts jetzt standardmäßig als **`rclone mount` über SFTP** (FUSE, Benutzerprozess): Wird der Dienst gestoppt oder die FUSE-Verbindung abgebrochen, kehren alle wartenden Zugriffe sofort mit einem Fehler zurück, der Mount ist im laufenden Betrieb neu startbar. Der Watchdog startet außerdem nie mehr als einen Wiederherstellungsversuch gleichzeitig (Sperre, Wartezeit wächst bis 10 min) und meldet hängende Prozesse, statt nachzustarten.

**Aufbau** (Instanzen der Template-Unit `polder-storagebox@.service`, Konfiguration je Instanz in `/etc/polder/rclone/<instanz>.env`, Vorlagen in `deploy/rclone/`):

| Instanz | Mountpunkt | Sub-Account | Modus | Besitzer |
|---|---|---|---|---|
| `data` | `/mnt/storagebox` | Daten (`u…-sub1`) | schreibend, `--vfs-cache-mode minimal`, 4 SSH-Verbindungen | `polder`, 0660/0770 |
| `verify` | `/mnt/storagebox-verify` | Daten (`u…-sub1`) | nur lesend, ohne Cache (`off`, `--direct-io`, Verzeichnis-Cache 1 s), 2 Verbindungen | `polder`, nur lesbar |
| `backup` | `/mnt/storagebox-backup` | Backup (`u…-sub2`) | schreibend, `minimal`, MD5-Prüfung nach jedem Upload, 3 Verbindungen | `postgres`, 0600/0700 |
| `box<N>`, `verify-box<N>` | `/mnt/storagebox-<N>`, `/mnt/storagebox-verify-<N>` | weitere Boxen | wie `data`/`verify` | `polder` |
| `import` (optional) | `/mnt/import` | Import (`u…-sub3`) | `writes` (Browser-Downloads), 4 Verbindungen | `polder` |

- **SSH-Schlüssel** je Sub-Account: `/etc/polder/storagebox-<user>.key` (ed25519, 0600 root). Die Passwörter werden nur noch einmalig zum Hochladen des Schlüssels gebraucht (`install-ssh-key` an Port 23, aus der vorhandenen `.cred`-Datei oder per Abfrage, mit Rückfrage).
- **Host-Schlüssel** fest in `/etc/polder/storagebox.known_hosts` (Einträge `[uXXXXXX.your-storagebox.de]:23`). Beim Einrichten zeigt `install.sh` die Fingerabdrücke und fragt nach (mit Hetzner abgleichen) oder prüft sie gegen `STORAGEBOX_HOSTKEY_SHA256="SHA256:… SHA256:…"`. Kein `StrictHostKeyChecking=no`; ein geänderter Host-Schlüssel lässt den Mount scheitern (Eintrag dann bewusst prüfen und mit `ssh-keygen -R '[host]:23' -f /etc/polder/storagebox.known_hosts` entfernen, `install.sh storagebox` erneut).
- **Robustheit** (feste Optionen in der Unit): `--contimeout=20s` (Verbindungsaufbau), `--timeout=60s` (eine Verbindung ohne Daten gilt als tot – ein Zugriff hängt also höchstens rund eine Minute, dann `EIO`), `--low-level-retries=3`, `--sftp-idle-timeout=45s`, `--allow-other --default-permissions` (der Kernel prüft Besitzer und Rechte; ohne `default_permissions` dürfte jeder Benutzer alles). Neustarts mit wachsender Wartezeit (`RestartSteps`, bis 10 min), `ExecStop=fusermount3 -uz`, Speichergrenze 800 MB.
- **Kapazität:** Die Box beantwortet `statvfs@openssh.com` (wie `df` im sftp-Client), rclone `about` nutzt das, sonst `df -k` über die eingeschränkte Shell. `statvfs` auf dem FUSE-Mount liefert dieselben Werte, meldet aber 16 EiB, wenn die Abfrage scheitert. Deshalb misst der Watchdog alle 10 min per `rclone about` und schreibt `/run/polder/storage.usage` (weitere Boxen `storage-<N>.usage`); der Speicherpool nimmt diese Datei, solange sie jünger als 30 min ist, sonst `statvfs` – unplausible Werte (≥ 1 EiB, frei > gesamt) gelten als „nicht messbar“.

**Hetzner und rclone – geprüfte Fakten** (Stand Oktober 2026):
- Die Storage Box spricht SFTP auf **Port 22** (nur SFTP/SCP) und **Port 23** (erweiterter SSH-Dienst: SFTP plus eingeschränkte Shell mit u. a. `df`, `du`, `md5sum`, `sha256sum`, `install-ssh-key`; keine Pipes/Umleitungen). Polder nutzt Port 23. Für Sub-Accounts muss in der Hetzner Console die Option **„SSH-Support“** aktiv sein.
- Schlüssel: Port 23 erwartet das OpenSSH-Format, Port 22 RFC4716. `install-ssh-key` (Port 23) legt beide Formate an und behält vorhandene Schlüssel; ein Hochladen der ganzen `.ssh/authorized_keys` per scp würde sie ersetzen. Die Datei liegt im **Basisverzeichnis des Sub-Accounts** – also als `/mnt/storagebox/.ssh` bzw. `/mnt/storagebox-backup/.ssh` sichtbar. **Nicht löschen.**
- Gleichzeitige Verbindungen: Hetzner begrenzt sie (in Erfahrungsberichten etwa 10 je Account bzw. Sub-Account; eine offizielle Zahl nennt die Doku nicht). Darum begrenzt jede Instanz ihre SSH-Verbindungen (`RCLONE_SFTP_CONNECTIONS`): Daten 4 + Prüf-Mount 2 auf `sub1`, Backup 3 auf `sub2`, dazu kurz eine für `rclone about`. Uploads halten ihre Verbindung bis `close()`, Lesezugriffe teilen sich Verbindungen. Der Import gehört auf einen **eigenen** Sub-Account.
- „Externe Erreichbarkeit“ eines Sub-Accounts erlaubt Zugriffe von außerhalb des Anbieter-Netzes; ein Server im selben Netz gilt als intern – die Option bleibt dann **aus**.
- rclone: Debian 13 liefert 1.60.1 (2022), ohne `--sftp-connections` und `--direct-io` (beide ab 1.67). `install.sh` baut deshalb rclone **v1.72.1** per `go install` (Prüfsummen über sum.golang.org), die neueste Version, die mit Go 1.24 aus Debian 13 baut; aktuell ist 1.75.x (braucht Go 1.26: `RCLONE_VERSION=v1.75.2 RCLONE_GOTOOLCHAIN=auto install.sh rclone`). Eine vorhandene neuere Version unter `/usr/local/bin/rclone` bleibt.

**Dateisystem-Semantik, wie Polder sie braucht** (rclone-Quelltext geprüft und gegen einen lokalen SFTP-Server getestet):
- *Blobs* (`StorageBox::writeAtomically`: `<ziel>.<zufall>.part` mit `wb` schreiben, `fsync`, umbenennen): Nur-Schreiben-Dateien gehen bei `minimal` direkt zur Box; `fsync` ist bei rclone ein No-op, aber **`close()` wartet, bis der Upload fertig ist**, und meldet Fehler. Das Umbenennen ist ein SFTP-Rename (Ziel existiert bei Polder nie). Danach ist die Datei sofort über den Prüf-Mount sichtbar und wird dort von der Box gelesen (eigener rclone-Prozess, kein Cache, `--direct-io`). Wie bisher bleibt die Spool-Kopie bis zur bestandenen Prüfung.
- *Lesen nach Schreiben:* auf demselben Mount sofort; über den Prüf-Mount nach höchstens 1 s Verzeichnis-Cache (`waitVisibleForVerify` wartet bis 5 s).
- *Lesen und Schreiben derselben Datei* (rest-server legt Dateien mit `O_RDWR` an; Schlüsselrotation schreibt Köpfe mit `r+b`): läuft über den lokalen Cache `/var/cache/polder-rclone/<instanz>` und wird 5 s nach dem Schließen hochgeladen; bricht rclone ab, lädt der nächste Start ausstehende Dateien hoch. Eine Kopfänderung lädt die **ganze** Datei herunter und wieder hoch (siehe Abschnitt 10).
- *pgBackRest* (`repo1-type=cifs` = posix ohne Symlinks und ohne `fsync` auf Verzeichnisse): schreibt `<datei>.pgbackrest.tmp` und benennt um; beim Überschreiben vorhandener `backup.info`/`archive.info` löscht rclone kurz das Ziel (die `.copy`-Datei deckt das ab). Sperren liegen lokal (`lock-path=/run/lock/pgbackrest`), Byte-Range-Locks werden nicht gebraucht. Nach jedem Upload vergleicht rclone die MD5-Summe der Box.
- *rest-server/restic:* Temp-Datei, `fsync`, Umbenennen, `fsync` des Verzeichnisses – funktioniert (getestet). `fallocate` und `chmod` ignoriert der Mount ohne Fehler.

**Umstellung der laufenden Produktion (SMB → SFTP), Schritt für Schritt.** Kein Server-Neustart, Unterbrechung 1–3 min (Uploads landen weiter im Spool, die App bleibt erreichbar). Der Hetzner-Teil zuerst:

1. Hetzner Console → Storage Box `u123456` → **Sub-Accounts**: bei `u123456-sub1` und `u123456-sub2` (und ggf. weiteren Boxen) „Bearbeiten“ → **SSH-Support aktivieren**. Samba vorerst **an** lassen (Rückweg), „Externe Erreichbarkeit“ bleibt aus.
2. Host-Schlüssel-Fingerabdrücke der Box bereithalten (Hetzner Docs, Storage Box, Abschnitt zu den SSH-Host-Keys) – oder vom eigenen Rechner aus vergleichen: `ssh-keyscan -p 23 u123456.your-storagebox.de | ssh-keygen -lf -`.
3. Auf dem Server (als root) Code und Pakete aktualisieren, neue Units und Skripte übernehmen, dann umstellen:

```
polder-update
/opt/polder/deploy/install.sh packages
/opt/polder/deploy/install.sh services
/opt/polder/deploy/install.sh storage-migrate
```

`storage-migrate` bereitet zuerst alles ohne Unterbrechung vor: rclone bauen (einige Minuten, niedrige Priorität), Host-Schlüssel anzeigen und bestätigen lassen, Schlüsselpaare erzeugen und per `install-ssh-key` hochladen (Passwort aus `/etc/polder/storagebox.cred` bzw. `storagebox-backup.cred`, je mit Rückfrage), Konfiguration schreiben, die Markerdatei testweise über SFTP lesen. Erst nach einer weiteren Rückfrage: Worker, Scheduler, rest-server, Backup-Timer und Watchdog anhalten, die SMB-Mounts aushängen (auch hängende, lazy) und ihre Units nach `/etc/polder/smb-units.disabled/` legen, die rclone-Mounts starten und prüfen (Marker, Schreib-/Lesetest, Schreibschutz des Prüf-Mounts, Rechte des Backup-Mounts), weitere Boxen umstellen (`polder-storage-add` mit SFTP), alles wieder starten, PHP-FPM neu laden, `polder-healthcheck`. Läuft gerade eine Datenbanksicherung, bricht es vor der Unterbrechung ab.

4. Prüfen:

```
polder-storage-watchdog status
polder-healthcheck
sudo -u polder /opt/polder/server/bin/polder storage:list
sudo -u postgres pgbackrest --stanza=polder check
journalctl -u 'polder-storagebox@*' -n 30 --no-pager
```

5. Nach einigen Tagen ohne Auffälligkeiten: Samba bei den Sub-Accounts abschalten. Die alten `mount.cifs`-Leichen eines früheren Hängers verschwinden beim nächsten geplanten Neustart; sie stören die SFTP-Mounts nicht. Die Zugangsdateien `/etc/polder/storagebox*.cred` können für den Rückweg bleiben (sie enthalten die Passwörter; ohne sie braucht der Rückweg `STORAGEBOX_PASSWORD`/`STORAGEBOX_BACKUP_PASSWORD`).

**Rückweg auf SMB** (Samba beim Sub-Account wieder an): `/opt/polder/deploy/install.sh storage-migrate smb` – hält dieselben Dienste an, stoppt die rclone-Mounts, legt ihre Konfiguration nach `/etc/polder/rclone/disabled/`, erzeugt die SMB-Units aus den Vorlagen neu (Zugangsdateien bleiben) und startet alles wieder. Vorerst bei SMB bleiben: nichts tun – ohne `storage-migrate` bleibt eine bestehende Installation auf SMB (`install.sh storagebox` behält den eingerichteten Transport; `STORAGEBOX_TRANSPORT=smb|sftp` erzwingt ihn). Auch im SMB-Modus gilt der neue Watchdog: ein Versuch zur Zeit, Wartezeit bis 10 min, kein Nachstarten, solange `mount.cifs` hängt.

**Neue Installation:** `install.sh all` richtet SFTP ein; `STORAGEBOX_PASSWORD`/`STORAGEBOX_BACKUP_PASSWORD` werden nur für den Schlüssel-Upload gebraucht, bei den Sub-Accounts muss „SSH-Support“ an sein. Mit `STORAGEBOX_TRANSPORT=smb` wie früher per SMB.

## 8. Backups und Wiederherstellung

| Was | Wie | Wo |
|---|---|---|
| Originale, Vorschau-Pakete | liegen verschlüsselt auf der Box | Storage-Box-Snapshots |
| Datenbank | pgBackRest: So voll, Mo–Sa diff, laufend WAL, Repository AES-256 | `/mnt/storagebox-backup/pgbackrest` |
| Konfiguration | `age`-verschlüsseltes tar (läuft als root), täglich, die letzten 30 | `/mnt/storagebox-backup/config` |
| Hauptschlüssel, pgBackRest-Passphrase, age-Privatschlüssel | **nur offline** | Papier/USB, zwei Orte |

Das Konfigurations-Backup enthält `/etc/polder` (ohne `keys/`; darin bei SFTP auch die SSH-Schlüssel der Sub-Accounts, `storagebox.known_hosts` und `rclone/`), die nginx-Site, `/etc/pgbackrest` (mit Passphrase) und die SMB-Mount-Units. Entschlüsseln mit dem privaten age-Schlüssel:

```
ls -1 /mnt/storagebox-backup/config
age -d -i polder-backup.key /mnt/storagebox-backup/config/config-<host>-<zeit>.tar.age | tar -xf - -C /
```

Backup-Status:

```
sudo -u postgres pgbackrest --stanza=polder info
systemctl list-timers 'polder-*'
```

### 8.1 Datenbank wiederherstellen (Server läuft noch)

Dienste anhalten, letzten Stand zurückspielen, starten:

```
systemctl stop polder-scheduler.timer polder-worker@{storage,media,packs,maintenance,import} php<VERSION>-fpm
systemctl stop postgresql@17-main
sudo -u postgres pgbackrest --stanza=polder --delta restore
systemctl start postgresql@17-main
```

Auf einen Zeitpunkt (UTC) zurück:

```
sudo -u postgres pgbackrest --stanza=polder --delta --type=time "--target=2026-10-15 12:00:00+00" --target-action=promote restore
```

Danach prüfen, ob die Wiederherstellung abgeschlossen ist (Ergebnis `f`):

```
sudo -u postgres psql -Atc "SELECT pg_is_in_recovery();"
```

**Worker erst starten, wenn alles geprüft ist.** Dateien im Spool, die nach dem Wiederherstellungspunkt eingegangen sind, kennt die wiederhergestellte Datenbank nicht; die Aufräumroutine der Worker könnte sie nach 24 Stunden als verwaist löschen. Deshalb zuerst den Spool mit Hardlinks sichern (kostet keinen Platz, die Dateien bleiben bei einem Löschen erhalten):

```
cp -al /var/lib/polder/spool /var/lib/polder/spool-sicherung
```

Dann prüfen, dass `polder` und `polder-api` den Hauptschlüssel lesen können und die Storage Box erreichbar ist:

```
sudo -u polder test -r /etc/polder/keys/kek-1 && echo lesbar
sudo -u polder-api test -r /etc/polder/keys/kek-1 && echo lesbar
sudo -u polder /opt/polder/server/bin/polder storage:status
polder-healthcheck
```

Erst bei fehlerfreiem Ergebnis starten:

```
systemctl start php<VERSION>-fpm polder-worker@{storage,media,packs,maintenance,import} polder-scheduler.timer
```

Dateien, die nach dem Wiederherstellungszeitpunkt auf der Box gespeichert wurden, fehlen in der Datenbank; `polder recover:scan` kann sie aus der Box wieder aufnehmen. Was nur noch in `/var/lib/polder/spool-sicherung` liegt (nicht auf der Box), bleibt dort, bis geklärt ist, ob die App es erneut hochlädt; erst danach löschen:

```
rm -rf /var/lib/polder/spool-sicherung
```

### 8.2 Neuer Server nach Totalverlust

1. Neuen Server wie in Abschnitt 2 vorbereiten (gleicher Speicher bzw. gleiche Zugänge), Repository klonen, dann nur die Grundschritte (Speicher verbinden):

```
/opt/polder/deploy/install.sh packages
/opt/polder/deploy/install.sh users
/opt/polder/deploy/install.sh storagebox
/opt/polder/deploy/install.sh postgres
```

2. Konfigurations-Backup einspielen (privaten age-Schlüssel dafür vorübergehend auf den Server kopieren und danach löschen), Hauptschlüssel aus der Offline-Sicherung nach `/etc/polder/keys/` legen und Rechte setzen:

```
age -d -i polder-backup.key /mnt/storagebox-backup/config/config-<host>-<zeit>.tar.age | tar -xf - -C /
install -m 0640 -o root -g polder-keys kek-1 /etc/polder/keys/kek-1
/opt/polder/deploy/install.sh keys lock
shred -u polder-backup.key
```

3. Datenbank aus pgBackRest zurückspielen, dann Anwendung, nginx und Zertifikat einrichten. Die Worker starten erst mit dem Schritt `services`, deshalb vorher prüfen (Schlüssel lesbar, Box erreichbar):

```
systemctl stop postgresql@17-main
sudo -u postgres pgbackrest --stanza=polder --delta restore
systemctl start postgresql@17-main
/opt/polder/deploy/install.sh app
/opt/polder/deploy/install.sh nginx
/opt/polder/deploy/install.sh tls
sudo -u polder test -r /etc/polder/keys/kek-1 && echo lesbar
sudo -u polder-api test -r /etc/polder/keys/kek-1 && echo lesbar
sudo -u polder /opt/polder/server/bin/polder storage:status
```

4. Erst jetzt die Dienste und den Rest einrichten (startet Watchdog, Worker und Scheduler):

```
/opt/polder/deploy/install.sh services
/opt/polder/deploy/install.sh hardening
/opt/polder/deploy/install.sh backup
```

Der Spool des alten Servers ist verloren. Was dort noch nicht verifiziert auf der Box lag, ist noch auf den Handys; die App lädt es erneut hoch.

Beim Schritt `storagebox` beide Sub-Accounts angeben (`STORAGEBOX_HOST`, `STORAGEBOX_USER`, `STORAGEBOX_PASSWORD` und `STORAGEBOX_BACKUP_USER`, `STORAGEBOX_BACKUP_PASSWORD`, wie in 2.6). Die Zugangsdaten stehen auch im Konfigurations-Backup, aber das liegt auf dem Backup-Mount und ist erst nach dem Einbinden erreichbar.

DNS vorher auf die neue Server-Adresse umstellen (für das Zertifikat).

### 8.3 Datenbank komplett verloren (auch kein pgBackRest-Backup)

Die Bibliothek lässt sich allein aus Storage Box und Hauptschlüssel neu aufbauen, weil jede Datei ihre verschlüsselten Metadaten mitführt. Vorher Hauptschlüssel einspielen (8.2, Schritt 2) und `install.sh postgres` und `install.sh app` ausführen, dann:

```
sudo -u polder /opt/polder/server/bin/polder recover:scan
```

Konten und Sitzungen sind danach neu anzulegen bzw. freizuschalten (Ausgabe des Befehls beachten, Abschnitt 4).

### 8.4 Wiederherstellungstest (Checkliste, am Ende jeder Server-Phase und danach mindestens halbjährlich)

1. Backups vorhanden und aktuell, Archiv ohne Fehler:

```
sudo -u postgres pgbackrest --stanza=polder info
sudo -u postgres pgbackrest --stanza=polder check
```

2. Testwiederherstellung in ein Wegwerf-Verzeichnis (berührt die Produktionsdatenbank nicht):

```
sudo -u postgres install -d -m 0700 /var/lib/postgresql/restore-test
sudo -u postgres pgbackrest --stanza=polder --pg1-path=/var/lib/postgresql/restore-test --type=immediate --target-action=promote restore
printf "port = 5433\nlisten_addresses = ''\nunix_socket_directories = '/tmp'\narchive_mode = off\n" | sudo -u postgres tee /var/lib/postgresql/restore-test/postgresql.conf
echo "local all all trust" | sudo -u postgres tee /var/lib/postgresql/restore-test/pg_hba.conf
sudo -u postgres touch /var/lib/postgresql/restore-test/pg_ident.conf
sudo -u postgres /usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/restore-test -w start
sudo -u postgres psql -h /tmp -p 5433 -d polder -c "SELECT count(*) FROM users;"
sudo -u postgres /usr/lib/postgresql/17/bin/pg_ctl -D /var/lib/postgresql/restore-test stop
rm -rf /var/lib/postgresql/restore-test
```

3. Bibliothek allein aus Box + Hauptschlüssel lesen, gegen eine leere Test-Datenbank (Umgebungsdatei mit anderem `DB_DSN`):

```
sudo -u postgres createdb -O polder polder_test
sed 's/dbname=polder"/dbname=polder_test"/' /etc/polder/polder.env > /var/lib/polder/recover-test.env
chown polder:polder /var/lib/polder/recover-test.env
sudo -u polder env POLDER_ENV_FILE=/var/lib/polder/recover-test.env /opt/polder/server/bin/polder db:migrate
sudo -u polder env POLDER_ENV_FILE=/var/lib/polder/recover-test.env /opt/polder/server/bin/polder recover:scan
```

Aufräumen:

```
sudo -u postgres dropdb polder_test
rm -f /var/lib/polder/recover-test.env
```

4. Integrität der Box-Dateien stichprobenweise prüfen:

```
sudo -u polder /opt/polder/server/bin/polder storage:status
sudo -u polder /opt/polder/server/bin/polder storage:verify
```

5. Offline-Sicherungen prüfen: Hauptschlüssel vom Papier lesbar (Abschnitt 3), USB-Stick lesbar, pgBackRest-Passphrase und privater age-Schlüssel vorhanden.

### 8.5 Trennung von Daten und Backups, Snapshots

Daten und Backups liegen in **zwei Sub-Accounts** mit getrennten Zugangsdaten: Wer den Daten-Zugang (`/etc/polder/storagebox.cred`) hat, kann die Datenbank-Backups nicht erreichen und umgekehrt. Auf dem Server sind die Mounts zusätzlich nach Benutzer getrennt (`polder` bzw. `postgres`).

Die Hetzner-**Snapshots** der Storage Box sind die Sicherung gegen versehentliches oder böswilliges Löschen der Originale. Sie gelten für die **gesamte Box** (beide Sub-Accounts), nicht je Sub-Account. Unbedingt einen **automatischen Snapshot-Plan** einrichten (täglich, 14 Snapshots) und gelegentlich prüfen, dass Snapshots entstehen. Wiederherstellung einer Datei: Snapshot in der Hetzner Console (oder über das Snapshot-Verzeichnis der Box) einsehen, Datei zurückkopieren, dann `sudo -u polder /opt/polder/server/bin/polder storage:verify --blob=<ID>`. Ein zweites, räumlich getrenntes Backup gibt es bewusst nicht (Konzept F-14).

Mit der Alternative „ein Account“ (2.6) liegen `polder/` und `backup/` in einer Freigabe; dann gilt die Trennung nur auf dem Server.

## 9. Monitoring und Alarme

Alarmwege: **FCM-Push** an die Geräte aller Admin-Konten, **kritische Meldungen zusätzlich per Mail** an `ALERT_MAIL_TO` (`admin@example.org`). Push-Nachrichten enthalten keine Inhalte.

| Ereignis | Quelle | Stufe |
|---|---|---|
| Storage Box (Daten-Mount) nach 3 Fehlversuchen nicht erreichbar (einmalig, nach 1 h erneut), später Entwarnung | Watchdog | kritisch / info |
| Storage Box, Verifikations- oder Backup-Mount („Verifikations-Mount“ bzw. „Backup-Mount“ im Titel) nach 3 Fehlversuchen nicht erreichbar, später Entwarnung | Watchdog | kritisch / info |
| Weitere Storage Box (Daten- oder Verifikations-Mount, „Storage Box box2 …“ im Titel) nicht erreichbar, später Entwarnung | Watchdog, `monitor.check` | kritisch / info |
| „Storage Box hängt (…)“: Prozesse im Zustand D an SMB bzw. am rclone-Mount (SMB: keine weiteren Einbindeversuche) | Watchdog | kritisch |
| Speicher voll: keine Box nimmt mehr Neues an („Speicher voll – weitere Storage Box anbinden“, Uploads `507`) | Anwendung (Upload, `monitor.check`) | kritisch |
| Box mit dem meisten Platz zu 85 % belegt („Storage Box fast voll“) | `monitor.check` | Push |
| Unit fehlgeschlagen (Worker-Absturzschleife, Scheduler, Watchdog, pgBackRest, Config-Backup, Healthcheck) | `polder-alert@<unit>` (erst nach 15 min Störung oder 3 Fehlschlägen, je Unit höchstens alle 12 h) | kritisch |
| Diagnose-Fehler: Sicherung älter als 36 h, WAL-Archiv, Mount-Optionen, Spool-Grenze, Hauptschlüssel, Zertifikat, ausgefallene Timer | `polder-healthcheck.timer` (alle 6 h) | kritisch |
| Verifizierung oder Scrubbing fehlgeschlagen, Spool fast voll, Hauptschlüssel nicht lesbar | Anwendung | kritisch |
| Spool unter 25 % frei, neues wartendes Konto, Import fertig | Anwendung | Push |

Lücken, die kein Alarm abdeckt: Ist der ganze Server oder nginx weg, kommt keine Meldung. Dafür einen externen Check auf `https://polder.example.org/api/v1/health` einrichten (z. B. kostenloser Uptime-Dienst mit Mail an `admin@example.org`).

Nützliche Befehle:

```
polder-healthcheck
polder-storage-watchdog status
cat /run/polder/storage.state
sudo -u polder /opt/polder/server/bin/polder storage:list
journalctl -u polder-storage-watchdog -n 50 --no-pager
journalctl -u 'polder-worker@*' -n 100 --no-pager
systemctl --failed
```

## 10. Schlüsselrotation

Die Rotation legt eine neue Schlüsselversion an und verpackt dann die Datenschlüssel (DEKs) aller Dateien neu; die Daten selbst bleiben unverändert. `key:generate` erzeugt die Version, `key:rotate --to=N` stellt die Dateien um (fortsetzbar). Das Schlüsselverzeichnis ist normalerweise für `polder` nicht beschreibbar und muss dafür kurz geöffnet werden. Beispiel: von Version 1 auf 2.

```
/opt/polder/deploy/install.sh keys unlock
sudo -u polder /opt/polder/server/bin/polder key:generate --version=2
/opt/polder/deploy/install.sh keys lock
```

`key:generate` gibt den neuen Schlüssel einmal im Terminal aus. Ihn **sofort offline sichern** (Abschnitt 3; alte Versionen bleiben aufbewahrt), **bevor** es weitergeht. Dann umschlüsseln:

```
sudo -u polder /opt/polder/server/bin/polder key:rotate --to=2
```

Danach `KEK_CURRENT_VERSION=2` in `/etc/polder/polder.env` setzen (das macht der Befehl nicht), Worker und PHP-FPM neu starten und `key:rotate --to=2` ein zweites Mal ausführen, damit zwischenzeitlich gespeicherte Dateien erfasst werden:

```
nano /etc/polder/polder.env
systemctl restart polder-worker@storage polder-worker@media polder-worker@packs polder-worker@maintenance polder-worker@import
systemctl reload php<VERSION>-fpm
sudo -u polder /opt/polder/server/bin/polder key:rotate --to=2
sudo -u polder /opt/polder/server/bin/polder storage:status
```

`storage:status` darf danach keine Dateien mit älterer Version mehr zeigen.

**Bei SFTP (rclone):** Die Rotation ändert nur den Kopf jeder Datei (`r+b`), rclone lädt dafür aber jede Datei **ganz** in den lokalen Cache (`/var/cache/polder-rclone/data`) und wieder hoch. Das kostet die doppelte Datenmenge an Übertragung, und die größte Datei muss auf die SSD passen (Videos!). Vorher `df -h /` prüfen und die Rotation in einer ruhigen Zeit laufen lassen; alternativ für die Dauer der Rotation auf SMB umstellen (`install.sh storage-migrate smb`, danach wieder `storage-migrate`). Alte Schlüsseldateien **nicht** löschen: ältere Datenbank-Backups und Snapshots brauchen sie.

## 11. Fehlerbilder

**Web-Oberfläche: Google-Anmeldung klappt nicht.** Fehlt der Knopf oder meldet Google „origin_mismatch“ / „The given origin is not allowed for the given client ID“ (Browser-Konsole), ist `https://polder.example.org` beim OAuth-Client „Polder Web“ nicht als JavaScript-Quelle eingetragen (Abschnitt 2.11) oder Google hat die Änderung noch nicht übernommen. Lehnt der Server ab („Google-Anmeldung wurde vom Server abgelehnt“), stimmt `GOOGLE_WEB_CLIENT_ID` in `/etc/polder/polder.env` nicht mit `web/js/config.js` überein. Werbeblocker, die `accounts.google.com` sperren, verhindern die Anmeldung ebenfalls.

**Web-Oberfläche: leere Seite oder 403/404 für `/js/…`.** nginx (Benutzer `www-data`) muss `/opt/polder/web` lesen können (`install.sh nginx` warnt sonst): `ls -ld /opt/polder /opt/polder/web` (mindestens `r-x` für alle) und `tail -n 20 /var/log/nginx/error.log`. Meldet die Browser-Konsole CSP-Verstöße, ist meist eine alte `polder-web-headers.conf` aktiv → `install.sh nginx`.

**Web-Oberfläche: Videos starten erst nach dem vollständigen Laden.** Dann ist kein Service Worker aktiv (z. B. nach „Neu laden ohne Cache“ mit Umschalt, in privaten Firefox-Fenstern oder bei abgeschalteten Website-Daten). Normal neu laden; unter „Sicherung & Geräte → Dieser Browser“ steht, ob Video-Streaming aktiv ist. Videos in Formaten, die der Browser nicht abspielen kann (manche HEVC-Videos ohne Hardware-Unterstützung), lassen sich nur herunterladen.

**Storage Box hängt – im laufenden Betrieb lösen.** Anzeichen: Alarm „Storage Box hängt (…)“ oder „… nicht erreichbar“, `polder-healthcheck` meldet „Lesen der Markerdatei HÄNGT“ oder Prozesse im Zustand D, API-Lesezugriffe liefern `503`. Überblick (blockiert selbst nicht – Mount-Zustand aus `/proc/self/mountinfo`, Marker per Hintergrund-Leseprozess):

```
polder-storage-watchdog status
journalctl -u polder-storage-watchdog -n 50 --no-pager
journalctl -u 'polder-storagebox@*' -n 50 --no-pager
```

*SFTP (Standard):* Der Watchdog bricht bei einem hängenden Mount die FUSE-Verbindung ab, hängt lazy aus und startet den Dienst neu (Wartezeit zwischen Versuchen 10 s, 20 s, … bis 10 min). Sofort von Hand – `storage`, `verify`, `backup`, `box2`, `verify-box2` oder `all`:

```
polder-storage-watchdog recover storage
```

Dasselbe Schritt für Schritt (Beispiel Daten-Mount; die Zahl hinter `0:` aus der ersten Zeile ist die FUSE-Verbindung):

```
awk '$5 == "/mnt/storagebox" && / - fuse.rclone / {print $3}' /proc/self/mountinfo
echo 1 > /sys/fs/fuse/connections/<zahl>/abort
fusermount3 -uz /mnt/storagebox
systemctl reset-failed polder-storagebox@data
systemctl restart polder-storagebox@data
```

Danach stehen keine Prozesse mehr im Zustand D (der Abbruch beendet alle wartenden Zugriffe mit einem Fehler; Worker und rest-server wiederholen selbst). Kommt der Mount nicht wieder, liegt es an der Verbindung oder der Anmeldung – von Hand testen (Benutzer, Host, Schlüssel einsetzen):

```
sftp -P 23 -i /etc/polder/storagebox-u123456-sub1.key -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/polder/storagebox.known_hosts u123456-sub1@u123456.your-storagebox.de
```

„Permission denied (publickey)“: SSH-Support beim Sub-Account aus oder Schlüssel fehlt auf der Box → in der Hetzner Console prüfen, dann `install.sh storagebox` (lädt den Schlüssel erneut hoch). „Host key verification failed“/„key mismatch“: Host-Schlüssel der Box geändert → mit Hetzner abgleichen (Abschnitt 7, „Storage Box per SFTP“). Lehnt die Box Anmeldungen ab, starten die Dienste mit wachsender Wartezeit bis 10 min neu, statt sie zu bestürmen; sofort erneut: `systemctl reset-failed 'polder-storagebox@*' && systemctl restart 'polder-storagebox@*'`.

*SMB (falls noch nicht umgestellt):* Hängende `mount.cifs` und Zugriffe im Zustand D lassen sich nicht beenden (`ps -eo pid,stat,wchan:32,cmd | awk '$2 ~ /D/'`). Der Watchdog startet dann keine weiteren Einbindeversuche (es stapeln sich keine Prozesse) und meldet „Storage Box hängt“. Lösen **ohne** Neustart: auf SFTP umstellen (`install.sh storage-migrate`, Abschnitt 7) – die SFTP-Mounts brauchen die hängende Kernel-SMB-Sitzung nicht; die Leichen verschwinden beim nächsten geplanten Neustart. Sonst bleibt nur der Neustart des Servers.

**Storage Box nicht erreichbar.** (Befehle unten für den SMB-Modus; bei SFTP gilt der Absatz davor.) Der Watchdog überwacht die drei Mounts getrennt; die Alarmtexte nennen den betroffenen Mount. Bei „Backup-Mount“ sind nur die Datenbank- und Konfigurations-Backups betroffen (App läuft normal). Bei „Verifikations-Mount“ ist nur die Rückprüfung gespeicherter Dateien blockiert. Die Befehle unten gelten dann mit `/mnt/storagebox-backup` bzw. `/mnt/storagebox-verify`, `/run/polder/backup.state` bzw. `verify.state` und den Units `mnt-storagebox\x2dbackup.*` bzw. `mnt-storagebox\x2dverify.*`. Beim Daten-Mount prüft der Watchdog alle 10 s die Markerdatei, hängt den Mount lazy aus und bindet ihn neu ein (Wartezeit 10, 20, 40 … max. 600 s; nie, solange ein `mount.cifs` hängt). Nach 3 Fehlversuchen kommt ein kritischer Alarm. Währenddessen: Uploads funktionieren weiter und landen im Spool, Lesezugriffe der App bekommen `503` mit `Retry-After`, der Storage-Worker pausiert. Es geht nichts verloren. Prüfen:

```
cat /run/polder/storage.state /run/polder/verify.state /run/polder/backup.state
journalctl -u polder-storage-watchdog -n 50 --no-pager
journalctl -u mnt-storagebox.mount -n 50 --no-pager
```

Häufige Ursachen: Störung bei Hetzner, Passwort des Sub-Accounts geändert, Samba (bzw. bei SFTP: SSH-Support) beim Sub-Account abgeschaltet, Sub-Account gelöscht. Nach Passwortänderung `/etc/polder/storagebox.cred` anpassen. Manuell neu einbinden:

```
umount -l /mnt/storagebox
systemctl reset-failed mnt-storagebox.mount mnt-storagebox.automount
systemctl restart mnt-storagebox.mount
```

Backup-Mount manuell neu einbinden (für den Verifikations-Mount sinngemäß `/mnt/storagebox-verify` und `mnt-storagebox\x2dverify.*`):

```
umount -l /mnt/storagebox-backup
systemctl reset-failed 'mnt-storagebox\x2dbackup.mount' 'mnt-storagebox\x2dbackup.automount'
systemctl restart 'mnt-storagebox\x2dbackup.mount'
```

Ist der Mount da, aber die Markerdatei fehlt (versehentlich gelöscht), wird das als Ausfall gewertet. Marker neu anlegen, nur wenn die Box sicher eingebunden ist (`findmnt -t cifs /mnt/storagebox`):

```
printf 'Polder Mount-Marker\n' > /mnt/storagebox/.polder-mount-marker
printf 'Polder Backup-Marker\n' > /mnt/storagebox-backup/.polder-backup-marker
```

Je nach Mount nur die passende Zeile ausführen. Der Verifikations-Mount ist schreibgeschützt und zeigt denselben Marker wie der Daten-Mount.

**Spool voll (Uploads bekommen `507`).** Unter `SPOOL_MIN_FREE_PERCENT` (15 %) nimmt die API keine Uploads an, das Handy behält die Dateien und versucht es später; ab 25 % frei gibt es eine Warnung. Ursachen: Storage Box lange weg, Storage-Worker hängt, Import läuft schneller als der Worker. Ursache beheben und beobachten, der Spool leert sich von selbst:

```
du -sh /var/lib/polder/spool/*
systemctl status polder-worker@storage
journalctl -u polder-worker@storage -n 100 --no-pager
```

**Dateien im Spool niemals von Hand löschen:** Bis zur Verifizierung auf der Box sind sie neben dem Handy die einzige Kopie.

**Worker `media`/`import` startet nicht (Sandbox).** Meldung „bubblewrap-Selbsttest fehlgeschlagen“ im Journal (`journalctl -u polder-worker@media`): bwrap läuft unter der Unit-Härtung nicht. Ursachen: `ProtectKernelTunables=yes` in der Unit, `RestrictNamespaces`, Kernel ohne unprivilegierte User-Namespaces (`sysctl user.max_user_namespaces`). Test von Hand: `sudo -u polder /usr/local/sbin/polder-sandbox-check`.

**Worker in Absturzschleife.** Nach 20 Neustarts in 10 Minuten gibt systemd auf und schickt den Alarm; die Instanz bleibt dann gestoppt. Ursache im Journal suchen, beheben, dann:

```
systemctl reset-failed 'polder-worker@storage.service'
systemctl restart polder-worker@storage
```

**Datenbank nicht erreichbar / API liefert 5xx.**

```
systemctl status postgresql@17-main
journalctl -u postgresql@17-main -n 50 --no-pager
tail -n 50 /var/log/polder/php-error.log
```

**pgBackRest: WAL-Archivierung hängt** (z. B. Box weg). PostgreSQL arbeitet weiter, WAL sammelt sich in `pg_wal` (Obergrenze 4 GiB, danach verwirft pgBackRest WAL und es ist eine neue Vollsicherung nötig). Nach Behebung der Box:

```
sudo -u postgres pgbackrest --stanza=polder check
sudo -u postgres pgbackrest --stanza=polder --type=full backup
```

**Zertifikat läuft ab / Erneuerung schlägt fehl.**

```
certbot certificates
certbot renew
journalctl -u certbot -n 50 --no-pager
```

**Anfragen werden mit `429` abgelehnt.** Ratenbegrenzung: Login 5 pro Minute (Burst 10), sonst 20 pro Sekunde (Burst 100) je IP. Wer zu oft darüber liegt, wird von fail2ban für eine Stunde gesperrt. Entsperren:

```
fail2ban-client status nginx-limit-req
fail2ban-client set nginx-limit-req unbanip <ip>
fail2ban-client set sshd unbanip <ip>
```

**Login in der App: „Konto wartet auf Freischaltung“.** Konto freischalten (Abschnitt 4).

**Platte voll (System).** Größte Verbraucher suchen:

```
df -h /
du -xh --max-depth=2 /var | sort -h | tail -n 15
```

## 12. Ports und Firewall

Eingehend (nftables auf dem Server und zusätzlich die Hetzner-Cloud-Firewall):

| Port | Zweck |
|---|---|
| 22/tcp | SSH, nur Schlüssel-Anmeldung, fail2ban |
| 80/tcp | HTTP, nur Weiterleitung auf HTTPS und ACME-Prüfpfad |
| 443/tcp | HTTPS (API und Web-Oberfläche) |
| ICMP / ICMPv6 | Ping, Pfad-MTU, IPv6-Nachbarerkennung |

Alles andere wird verworfen. PostgreSQL lauscht nur auf dem Unix-Socket, nicht im Netz.

Ausgehend ist alles erlaubt; benötigt werden: 445/tcp (SMB zur Storage Box, aus dem Hetzner-Netz), 443/tcp (Google-Login-Schlüssel, FCM, Let's Encrypt, Paketquellen), 587 oder 465/tcp (SMTP), 53 (DNS), 123/udp (Zeit).

Die Regeln liegen in `/etc/nftables.d/polder.nft` (Quelle `deploy/nftables/polder.nft`). Anzeigen und neu laden:

```
nft list table inet polder
nft -f /etc/nftables.d/polder.nft
```

## 13. Geräte-Backups (restic)

PCs und Server sichern sich mit `polder-agent` (restic) auf die Storage Box; Konzept: `docs/KONZEPT-DATEIEN-BACKUP.md`, Abschnitt 5. Jedes Gerät hat ein eigenes restic-Repository unter `/mnt/storagebox/restic/<Repo-ID>/` (Box 1; weitere Boxen: `<Mount der Box>/restic/`). Die Daten sind von restic Ende-zu-Ende verschlüsselt; der Schlüssel ist das **Backup-Passwort** des Kontos (im Web festgelegt, auf dem Server mit dem Hauptschlüssel verschlüsselt in `user_backup_secrets`).

### 13.1 Dienste und Wege

| Teil | Aufgabe |
|---|---|
| nginx `location /restic/` | Endpunkt für restic der Agents. Jede Anfrage geht per `auth_request` an PHP (`/internal/restic-auth`, nicht öffentlich): Geräte-ID + Agent-Token gültig, Repository gehört dem Nutzer, schreiben nur ins eigene, `DELETE` nur auf Sperren. Erst dann leitet nginx an den rest-server der Box weiter. |
| `polder-rest-server@1` | rest-server für Box 1 auf `127.0.0.1:8101` (`--append-only --no-auth`, Benutzer `polder`), Konfiguration `/etc/polder/rest-server-1.env` (`RESTIC_DIR`, `PORT`). Gebaut von `install.sh services` aus dem Quelltext (Version `REST_SERVER_VERSION` im Skript, `/usr/local/bin/rest-server`). Weitere Box N: `/etc/polder/rest-server-N.env` mit `PORT=810N`, Drop-in mit `RequiresMountsFor=<Mount>`, `systemctl enable --now polder-rest-server@N`. Ist die Box beim Start nicht erreichbar, bleibt die Unit zunächst aus („dependency failed“); der Watchdog startet sie, sobald der Mount wieder da ist (und prüft das alle 5 min). |
| `polder-worker@backup` | Queue `backup`: `backup.refresh` (Snapshots/Größe, nach jedem Lauf und stündlich), `backup.prune` (Aufbewahrung, nachts 01–05 UTC je Repository gestaffelt), `backup.check` (wöchentlich, 2 % der Daten), `backup.delete_repo` (7 Tage nach „Gerät entfernen + Backups löschen“), `backup.password_change`. restic läuft hier mit dem lokalen Pfad (`/usr/bin/restic`, Cache `/var/cache/polder/restic/polder`, für die Web-Wiederherstellung aus PHP-FPM `/var/cache/polder/restic/polder-api`). Löschauftrag innerhalb der 7 Tage zurücknehmen: `UPDATE backup_repos SET state = 'active', delete_after = NULL WHERE id = '<Repo-ID>' AND state = 'deleting';` (das Gerät erscheint wieder und lässt sich per `replacesDeviceId` übernehmen). |
| `polder-scheduler` | plant die Jobs stündlich (`backup.schedule`) und meldet überfällige Geräte: länger als 2 × Intervall kein erfolgreiches Backup → Mail an den Nutzer (höchstens 1× am Tag je Gerät, `SMTP_DSN`/`MAIL_FROM`), bei Servern zusätzlich Push an die Admins. |

Fehler von prune/check und ein gestörter Passwortwechsel sind kritische Meldungen (Mail + Push). Der letzte Fehler eines Repositories steht in `backup_repos.last_error`.

### 13.2 Logs und Prüfen

```
systemctl status polder-rest-server@1 polder-worker@backup
journalctl -u polder-rest-server@1 -n 50 --no-pager
journalctl -u polder-worker@backup -n 100 --no-pager
grep -E '"(GET|HEAD|POST|DELETE) /[0-9a-f-]{36}/' /var/log/nginx/polder-access.log | tail   # restic-Anfragen (ohne Authorization)
sudo -u polder psql polder -c "SELECT r.id, d.name, r.state, r.snapshot_count, pg_size_pretty(r.size_bytes), r.last_snapshot_at, r.last_prune_at, r.last_check_at, r.last_error FROM backup_repos r LEFT JOIN devices d ON d.id = r.device_id ORDER BY d.name"
sudo -u polder /opt/polder/server/bin/polder jobs:list --state=failed
```

Häufige Fehlerbilder:
- **Agent bekommt 401 bei restic**: Agent-Sitzung widerrufen (Web: Geräte bzw. `/sessions`), Gerät entfernt oder Konto gesperrt → Gerät neu koppeln.
- **403 bei restic**: Repository gehört nicht zum Gerät/Nutzer, ist zum Löschen vorgemerkt oder die URL ist verändert. Das Gerät darf nur in sein eigenes Repository schreiben.
- **502 bei restic**: rest-server läuft nicht (Box nicht eingebunden? `systemctl status polder-rest-server@1`).
- **prune wird immer wieder verschoben** („Repository gesperrt“): ein Backup läuft oder ein Agent ist mitten im Backup abgestürzt. restic betrachtet Sperren ohne Erneuerung nach 30 min als verwaist. Sicher verwaist (Gerät aus, kein Lauf)? Dann mit dem Backup-Passwort des Nutzers: `restic -r /mnt/storagebox/restic/<Repo-ID> unlock` (als `polder`, siehe 13.3).
- **Backup startet nicht, Status „System ausgelastet – Sicherung verschoben“** bzw. Lauf-Fehler „zu wenig freier Speicherplatz“: Lastschutz des Agents (15.5). Last bzw. Platz am Gerät prüfen (`uptime`, `free -m`, `df -h /var/lib/polder-agent /tmp`); nach 4 h sichert der Agent trotz Last.
- **„Backup-Passwortwechsel gestört“**: ein Repository ließ sich weder mit altem noch neuem Passwort öffnen oder ist defekt. Der Job wiederholt sich; bis alle Repositories umgestellt sind, gilt weiter das alte Passwort (`GET /backup/password` → `changing: true`).

`key:rotate` (Abschnitt 10) verschlüsselt auch die Backup-Passwörter mit der neuen Hauptschlüssel-Version; danach zusätzlich `systemctl restart polder-worker@backup`.

### 13.3 restic auf dem Server von Hand

Das Backup-Passwort kennt nur der Nutzer (im Web wird es nicht angezeigt). Nie als Argument übergeben, sondern verdeckt einlesen:

```
sudo -u polder bash -c 'read -rsp "Backup-Passwort: " RESTIC_PASSWORD; echo; export RESTIC_PASSWORD RESTIC_CACHE_DIR=/var/cache/polder/restic/polder
  restic -r /mnt/storagebox/restic/<Repo-ID> snapshots
  restic -r /mnt/storagebox/restic/<Repo-ID> check'
```

Schreibende Befehle (`forget`, `prune`, `key …`) nur, wenn der Worker `backup` gerade nichts mit dem Repository macht (`journalctl -u polder-worker@backup -f`).

### 13.4 Notfall: Wiederherstellung ohne Polder-Server

Die Repositories sind normale restic-Repositories. Mit Zugang zur Storage Box (Daten-Sub-Account, Basisverzeichnis `polder`) und dem Backup-Passwort lassen sie sich mit jedem Rechner mit restic lesen – ohne Polder-Server, ohne Datenbank, ohne Hauptschlüssel:

1. Hetzner Console → Storage Box → Sub-Account des Datenbereichs: **SSH-Support** einschalten; liegt der Rechner außerhalb des Hetzner-Netzes, vorübergehend **externe Erreichbarkeit** einschalten (danach wieder aus).
2. Repo-ID herausfinden: im Web unter „Geräte“ (`backup.repoId`), aus der Datenbank (`backup_repos`) oder durch Ausprobieren der Verzeichnisse unter `restic/` (`sftp -P 23 u123456-sub1@u123456.your-storagebox.de`, dann `ls restic`).
3. Die Storage Box spricht SFTP auf **Port 23**. Am einfachsten in `~/.ssh/config`:
   ```
   Host polder-box
       HostName u123456.your-storagebox.de
       User u123456-sub1
       Port 23
   ```
4. Lesen und wiederherstellen (Pfad relativ zum Basisverzeichnis des Sub-Accounts):
   ```
   export RESTIC_REPOSITORY=sftp:polder-box:restic/<Repo-ID>
   read -rsp "Backup-Passwort: " RESTIC_PASSWORD; echo; export RESTIC_PASSWORD
   restic snapshots
   restic restore latest --target /root/restore --include /etc
   restic restore <Snapshot-ID> --target /root/restore
   ```
   Ohne SSH-Konfiguration: `-r sftp://u123456-sub1@u123456.your-storagebox.de:23/restic/<Repo-ID>`.
5. Nur lesen: Repositories nicht verändern (`forget`, `prune`), solange der Polder-Server sie noch verwaltet.

Ohne Backup-Passwort sind die Backups unlesbar. Der Server hält es nur mit dem Hauptschlüssel verschlüsselt; für den Notfall ohne Server sollte der Nutzer es zusätzlich offline notieren.

### 13.5 Speicherbedarf (prune)

`restic prune` lädt den Index des Repositories in den Arbeitsspeicher. Faustregel: einige hundert MB je TB gesicherter Daten, bei vielen kleinen Dateien mehr. Der Worker `backup` ist auf 3 GB begrenzt (`MemoryMax` im Drop-in `polder-worker@backup.service.d/backup.conf`); bei 4 GB RAM werden Repositories ab etwa 2 TB knapp. Anzeichen: prune bricht ab („Backup-Aufräumen fehlgeschlagen“, im Journal `oom` bzw. `Killed`). Abhilfe: Server per Rescale („nur CPU und RAM“) auf mehr RAM bringen und `MemoryMax` anheben; prune läuft danach beim nächsten nächtlichen Termin.

### 13.6 Schnelles Durchsuchen (Ordnerbaum-Zwischenspeicher)

Beim ersten `ls` eines Snapshots plant der Server den Job `backup.tree_cache` (Queue `backup`, `polder-worker@backup`): ein Lauf `restic ls --recursive --json --no-lock <Snapshot>` (mit `nice`, höchstens einer je Repository), gestreamt verarbeitet. Das Ergebnis (nur Namen, Typen, Größen, Zeiten – keine Inhalte) liegt **verschlüsselt** in `CACHE_DIR/backup-trees/` (Standard `/var/cache/polder/backup-trees/`, Dateien `0640`, Gruppe `polder`; Dateiname = Hash von Nutzer/Repository/Snapshot, Schlüssel aus dem Hauptschlüssel abgeleitet), Buchführung in der Tabelle `backup_tree_cache`. Weitere `ls` dieses Snapshots (auch `depth=2…3`) kommen ohne restic aus dem Zwischenspeicher (`"cached": true`). Ist er nicht in ~3 s fertig (oder ist der Worker gerade mit prune o. Ä. beschäftigt), antwortet die Anfrage wie bisher direkt mit restic.

- **Grenzen:** `BACKUP_TREE_CACHE_MB` (Standard `512`, `0` = aus) für alle Einträge zusammen, am längsten unbenutzte fliegen zuerst; ein Snapshot höchstens ein Viertel davon. Mehr als 2 000 000 Einträge oder Ordner mit mehr als 100 000 Einträgen: kein Zwischenspeicher (bzw. für diesen Ordner), weiter direktes `ls`.
- **Platzbedarf:** etwa 15–40 Byte je Datei/Ordner (komprimiert, je nach Namenslänge), also rund 10–20 MB für einen PC-Snapshot mit 500 000 Dateien – die Standardgrenze reicht für etwa 25–50 solche Snapshots. Beim Aufbau kurz zusätzlich etwa das Dreifache als verschlüsselte Arbeitsdateien im selben Ordner. Der Aufbau braucht wenig Arbeitsspeicher (Einträge werden in Eimer auf die SSD verteilt, höchstens 100 000 je Runde im Speicher) und etwa 10 s CPU je Million Einträge zusätzlich zur Laufzeit von restic.
- **Entfernt** beim Backup-Passwortwechsel, wenn der Snapshot vergessen/aufgeräumt wird (`backup.refresh`), beim Entfernen des Geräts mit Backups bzw. Löschen des Repositorys, nach 7 Tagen ohne Nutzung und nach `key:rotate` (wird dann neu aufgebaut). Aufräumen stündlich in `maintenance.cleanup` (Log-Feld `backup_tree_cache`). Den Ordner zu löschen ist unkritisch (`rm -rf /var/cache/polder/backup-trees && sudo -u polder psql polder -c 'DELETE FROM backup_tree_cache'`).
- **Prüfen:** `sudo -u polder psql polder -c "SELECT state, count(*), pg_size_pretty(sum(size_bytes)) FROM backup_tree_cache GROUP BY 1"`, Belegung `du -sh /var/cache/polder/backup-trees`. Im Log stehen nur Repo-ID, Anzahl und Größe, nie Pfade oder Namen.

**Update auf diesen Stand:** `polder-update` genügt (Migration `0023_backup_tree_cache`; Worker und PHP-FPM startet es neu, keine nginx-Änderung). Optional `BACKUP_TREE_CACHE_MB` in `/etc/polder/polder.env`.

## 14. Dateien

Bereich „Dateien“ (wie Google Drive, `docs/KONZEPT-DATEIEN-BACKUP.md` Abschnitt 3). Inhalte liegen wie Originale verschlüsselt (LMC1, `blobs.kind = 'file'`) auf der Storage Box und laufen durch dieselbe Kette Spool → Box → Zurücklesen → `verified`, Scrubbing und Schlüsselrotation. Gleicher Inhalt wird je Eigentümer nur einmal gespeichert (`file_contents`); Uploads von Mitbearbeitern belegen den Speicher des Eigentümers.

- **Papierkorb:** Gelöschte Dateien/Ordner (Ordner samt Inhalt) bleiben `TRASH_RETENTION_DAYS` (30) Tage im Papierkorb des Eigentümers, danach löscht der tägliche Job `files.cleanup` (Queue `maintenance`, 03:30 UTC) sie endgültig. „Papierkorb leeren“ mit mehr als 50 Einträgen läuft im Hintergrund (`files.trash_empty`).
- **Versionen:** Jede neue Fassung ist eine Version. `files.cleanup` entfernt Versionen, die älter als `FILE_VERSION_DAYS` (30) sind oder über `FILE_VERSION_MAX` (100) je Datei hinausgehen; die aktuelle Version bleibt immer.
- **Speicher freigeben:** Ein Blob wird erst gelöscht (`storage.delete`), wenn keine Version mehr auf ihn zeigt – geprüft unter einer Sperre je Eigentümer und Inhalt, damit ein gleichzeitiger Upload desselben Inhalts nichts verliert. Was beim sofortigen Aufräumen liegen bleibt (z. B. Sperre belegt), holt `files.cleanup` nach.
- **Belegung je Nutzer** (SQL): `SELECT owner_id, count(*), pg_size_pretty(sum(size)) FROM file_contents GROUP BY 1;` – Papierkorb und alte Versionen zählen mit, bis sie gelöscht sind.
- **Einladungen per Mail:** Freigaben eines Ordners verschickt der Server über denselben SMTP-Zugang wie die Alarme (`SMTP_DSN`, `MAIL_FROM`, 2.5). Der Link zeigt auf `PUBLIC_URL` (Standard `https://polder.example.org`) `/#/einladung/<token>`; das Token ist 30 Tage gültig und nur als Hash gespeichert. Ist kein SMTP eingerichtet oder schlägt der Versand fehl, bleibt die Einladung gültig: der Eingeladene sieht sie nach der Anmeldung unter „Einladungen“ (Zuordnung über die E-Mail-Adresse des Kontos). Höchstens 50 Einladungen je Nutzer und Stunde. Wer noch kein Konto hat, meldet sich mit Google an und wird wie gewohnt freigeschaltet (Abschnitt 4).
- **Downloads:** nginx streamt `…/files/nodes/<id>/content` und ZIP-Downloads ungepuffert (wie Originale). ZIP-Archive entstehen beim Senden, ohne Zwischendatei.
- **Wiederherstellung ohne Datenbank:** Der verschlüsselte Kopf jeder Datei enthält Eigentümer, Name, Ordnerpfad, MIME-Typ, SHA-256 und Herkunft. `polder recover:scan` stellt bisher nur Medien wieder her und überspringt Dateien.
- **Workspaces (öffentliche Links zu einem Ordner, `docs/API.md` „Workspaces“):** Links `PUBLIC_URL/#/w/lws_…` zum Hochladen und/oder Ansehen ohne Konto. In der DB stehen SHA-256 und das mit dem Hauptschlüssel verschlüsselte Token (`key:rotate` schlüsselt es mit um), Passwörter als Argon2id. Zugriffe über `/api/v1/public/workspace` mit den nginx-Zonen `polder_workspace` (120/min je IP) und `polder_workspace_upload` (Upload-Stücke, signierte Downloads); signierte Download-Pfade erscheinen im Access-Log nur als Platzhalter. Aktivität (ohne IP) wird 90 Tage aufbewahrt (`maintenance.cleanup`), Pushes an den Eigentümer sammelt der Job `workspace.notify` (Queue `maintenance`). Übersicht und Notfall-Widerruf (wirkt sofort, auch auf laufende Uploads):

  ```
  sudo -u polder /opt/polder/server/bin/polder workspace:list [--user=<id>]
  sudo -u polder /opt/polder/server/bin/polder workspace:link revoke <link-id>
  ```

  Update auf diesen Stand: `polder-update` (Migration `0018_workspaces`), danach `/opt/polder/deploy/install.sh nginx` (neue Zonen und Orte).

### 14.1 Sehr große Dateien (Direktmodus)

Dateien, die größer sind als die SSD (z. B. 200-GB-Videos, Takeout-Videos mit 24/31 GB), gehen ohne vollständige Spool-Kopie auf die Storage Box (`docs/KONZEPT.md` Abschnitt 15, Format `docs/FORMATE.md` „LMC1 Version 2“). Gilt für App-, Web-, Desktop- und Agent-Uploads, Workspace-Links und den Takeout-/Drive-Import.

**Einstellungen** (`/etc/polder/polder.env`, alle optional; danach `systemctl reload php<VERSION>-fpm` und `systemctl restart 'polder-worker@*'`):

| Variable | Standard | Wirkung |
|---|---|---|
| `SPOOL_DIRECT_THRESHOLD_GB` | `4` | Ab dieser Größe (Dezimal-GB, Kommazahl erlaubt) Direktmodus. Zusätzlich jede Datei ab einem Segment, die gerade nicht in den Spool passt (größer als der Platz über `SPOOL_MIN_FREE_PERCENT`). |
| `SPOOL_DIRECT_SEGMENT_MB` | `64` | Segmentgröße (Zweierpotenz 1…1024). So viel belegt ein laufender Direkt-Upload **höchstens** im Spool (`spool/uploads/<id>.part`); 200 GB = 3200 Segmentdateien auf der Box. Gilt für neue Uploads; vorhandene Dateien tragen ihre Segmentgröße im Kopf. |
| `SPOOL_DIRECT_MAX_WRITERS` | `2` | Höchstens so viele PHP-FPM-Prozesse schreiben gleichzeitig Segmente bzw. wählen eine Box (nicht blockierende Advisory-Locks). Alle belegt → sofort `503` mit `Retry-After: 15`, nie warten. Ein hängender Mount bindet so höchstens diese Zahl der 8 FPM-Prozesse; Fotos, Login und kleine Uploads laufen weiter. |
| `SPOOL_DIRECT_REQUIRE_WATCHDOG` | `1` | Direkt geschrieben wird nur auf eine Box, deren Watchdog-Zustand (`/run/polder/storage.state` bzw. `storage-<N>.state`) „ok“ und höchstens `STORAGE_STATE_MAX_AGE` (60) Sekunden alt ist – geprüft wird nur die lokale Datei, nie der Mount. Sonst `503` mit `Retry-After: 60`. Nur für Entwicklung ohne Watchdog auf `0`. |
| `STORAGE_VERIFY_MBPS` | `50` | Zurücklese-Prüfung großer Dateien höchstens so schnell (0 = unbegrenzt); 200 GB ≈ 70 min. |
| `STORAGE_VERIFY_SLICE_SECONDS` | `60` | Länge eines Prüfdurchgangs; danach Zwischenstand in `blobs.verify_next_chunk`, andere Speicher-Jobs kommen dran. |
| `MEDIA_FULL_DECRYPT_MAX_GB` | `2` | Größere Originale werden für exiftool/ffmpeg nur teilweise entschlüsselt … |
| `MEDIA_PARTIAL_HEAD_MB` / `MEDIA_PARTIAL_TAIL_MB` | `256` / `64` | … nämlich Anfang und Ende (lückenhafte Arbeitsdatei in `spool/tmp`, belegt nur diese Teile). |
| `MEDIA_PARTIAL_MAX_MB` | `512` | MP4/MOV (auch `.insv`): gezielt Boxköpfe, ganzes `moov`, Insta360-Anhang (nur Metadaten), Bilder der ersten 3 s jeder Spur, dann Anfang/Ende – zusammen höchstens so viel. |

**Platzbedarf.** SSD: je laufendem Direkt-Upload höchstens ein Segment (64 MiB) plus ein Stück (16 MiB); ein neuer Direkt-Upload wird nur angenommen, wenn dafür über der Mindestreserve Platz ist (sonst `507`). Medienwerkzeuge: Anfang + Ende (320 MiB) bzw. bei MP4/MOV höchstens `MEDIA_PARTIAL_MAX_MB` (512 MiB) je laufendem Job. Storage Box: die verschlüsselte Datei (+ 16 Byte je MiB); beim Anlegen wählt der Speicherpool die Box mit dem meisten Platz abzüglich der noch ausstehenden Bytes laufender Direkt-Uploads (Reservierung, ruhende älter als ein Tag zählen nicht).

**Verhalten im Betrieb.**
- **Schutz vor hängenden Mounts:** Watchdog-Zustand + Schreib-Plätze (oben). Einen Zeitlimit-Abbruch des Schreibens gibt es bewusst nicht: Ein Prozess im Zustand D (Kernel-SMB) lässt sich weder per Signal noch per `request_terminate_timeout` beenden, ein Kindprozess würde den Hänger nur verschieben (und ohne Platz-Zählung beliebig viele hängende Prozesse erlauben). Beim Standard-Transport rclone/SFTP kehrt ein hängender Zugriff spätestens nach `--timeout=60s` mit Fehler zurück, und der Watchdog kann den Mount lösen; dann gibt es `503`, der Client setzt fort.
- PHP-FPM (`polder-api`) schreibt die Segmente selbst auf den Daten-Mount (Gruppe `polder`, `0660/0770` – wie beim SMB-/rclone-Mount eingerichtet). Prüfen nach dem Update: `sudo -u polder-api sh -c 'f=/mnt/storagebox/data/.direct-test; echo x > $f && rm $f' && echo ok` (bei weiteren Boxen deren Daten-Mount). Schränkt die PHP-FPM-Unit das Dateisystem ein (`systemctl show php<VERSION>-fpm -p ProtectSystem` = `strict`), scheitern Direkt-Uploads mit `503` – dann `/mnt` in `ReadWritePaths` aufnehmen.
- Storage Box weg: neue Direkt-Uploads und fällige Segmente → `503 storage_unavailable` mit `Retry-After: 60` und dem bestätigten Stand; Clients setzen fort. Kleine Dateien laufen wie bisher weiter in den Spool. Der Import hält bei einem großen Eintrag an (`Takeout-Import angehalten: Storage Box nicht erreichbar`) und setzt später an derselben Stelle fort.
- Nach `complete` ist die Datei `stored` (ohne Spool-Kopie); `storage.store` schreibt die Kopfdatei und prüft in Durchgängen (Log: `Job verschoben … Prüfung läuft (37.5 %)`). Erst danach `verified`. Fortschritt: `SELECT id, size_plain, verify_next_chunk FROM blobs WHERE segment_exp IS NOT NULL AND state = 'stored';` (`verify_next_chunk` in MiB). Original-Downloads funktionieren schon vorher; nur in den ersten Sekunden (Kopfdatei fehlt noch) kommt `503`.
- Prüfung fehlgeschlagen → `failed` + kritischer Alarm „Speicherprüfung fehlgeschlagen … Direktmodus“. Die Dateien auf der Box bleiben liegen; Geräte laden die Datei erneut hoch (`/media/check` meldet sie nicht), gleicher Inhalt ersetzt den Blob. Vorher Mounts und Hauptschlüssel prüfen und `bin/polder storage:verify --blob=<id>` erneut laufen lassen.
- Abgebrochene/abgelaufene Direkt-Uploads, Duplikate und falsche Hashes: Segmente löscht der Job `storage.direct_discard` (Queue `storage`); liegengebliebene findet `maintenance.cleanup` stündlich (`SELECT * FROM direct_uploads;` zeigt laufende).
- Vorschauen sehr großer Videos: Bei MP4/MOV (auch Insta360 `.insv`) läuft der Server die Top-Level-Boxen ab (je Box nur der Kopf) und entschlüsselt gezielt das ganze `moov` (Dauer, Maße, Codec, Spuren, 360°), den Insta360-Anhang nur so weit wie für Kamera/Kalibrierung nötig und die Bilder der ersten 3 Sekunden jeder Spur ab dem Schlüsselbild (Standbild bei 1 s, beide Linsenspuren), dann so weit das Budget reicht Anfang/Ende (Log `Teil-Entschlüsselung (MP4)` mit `bytes`, `moov`, `frames`). Andere Container (MKV …) und unlesbarer MP4-Aufbau: nur Anfang/Ende wie bisher (Log `MP4-Aufbau nicht nutzbar`). Hintergrund: Bei langen Insta360-Aufnahmen steht hinter dem `moov` ein Anhang mit Bewegungsdaten > 64 MiB – mit nur Anfang/Ende fehlte das `moov`, ffprobe fand keine Spuren, die 360°-Erkennung entfiel und die Vorschau scheiterte mit `Kein Standbild aus dem Video`.
- **Nachholen nach dem Update** (früher gescheiterte große Videos): Dateien `polder files:previews --retry-failed` (gedrosselt); Medien `polder media:projection-scan` – plant für Insta360-Formate und Medien ohne bekannte Größe eine Neuerkennung ein, die jetzt auch fehlende Maße/Dauer ergänzt und eine fehlende Vorschau (`preview.ensure`) einplant.
- **Gegen echtes rclone/SFTP getestet** (rclone 1.72.1, Optionen wie `deploy/rclone/data.env`/`verify.env` und die Unit; Testumgebung `server/tests/Support/rclone-sftp-env.sh`, Test `tests/Http/RcloneDirectTest.php`): 150-MiB-Upload mit 64-MiB-Segmenten, Fortsetzen über Absturzreste, Zurücklesen über den Prüf-Mount, Range über Segmentgrenzen, Beschädigung am Mount vorbei erkannt, Löschen entfernt alles. Der rclone-Cache des Daten-Mounts blieb leer (Segmente gehen direkt zur Box). Wird rclone mitten im Schreiben beendet, liefert `fwrite` sofort einen Fehler (`ENOTCONN`, → `503`), die halbe `.part`-Datei bleibt auf der Box liegen und wird nach einem Tag aufgeräumt. PHP meldet Fehler beim `close()` nicht (fclose ist immer erfolgreich) – deshalb prüft der Server nach dem Umbenennen die Länge jedes Segments, und erst die vollständige Zurücklese-Prüfung führt zu `verified`.
- Auf der Box: Kopfdatei `data/xx/<id>` + Segmente `data/xx/<id>.s0 …`. Nichts davon einzeln löschen oder umbenennen. Storage-Box-Snapshots enthalten sie wie jede andere Datei; `recover:scan` übernimmt nur vollständige Dateien.

**Update auf diesen Stand:** `polder-update` (Migration `0019_direct_uploads`), danach `systemctl reload php<VERSION>-fpm`, `systemctl restart 'polder-worker@*'` und den Schreibtest oben. Clients brauchen kein Update (Chunkgröße und Ablauf unverändert; neu ist nur `503` bei `POST /uploads`/`PATCH`, `docs/API.md`).

### 14.2 Vorschauen für Dateien

Der Server erzeugt Vorschauen (`thumb` ≈ 320 px, `large` ≈ 2048 px, WebP) für Bilder, RAW, Videos (Standbild) und 360°-Aufnahmen in „Dateien“ – mit denselben Werkzeugen und derselben Sandbox wie bei Medien (`docs/API.md` „Vorschauen für Dateien“). Je Inhalt eine Zeile in `file_previews` (gleiche Inhalte teilen sich die Vorschau); die Bilder sind eigene kleine Blobs (`blobs.kind = 'file_preview'`, LMC1, Spool → Box → Zurücklesen → `verified`, Scrubbing, Schlüsselrotation wie alle Blobs). Endgültiges Löschen und das Aufräumen alter Versionen entfernen sie mit dem Inhalt; der Papierkorb behält sie.

- **Last (2 vCPU/4 GB):** Job `files.preview` in der Queue `media` mit Priorität 300 (Bestand/Importe 310) – Medien-Jobs (90…150) laufen immer vorher, Vorschau-Blobs werden nach Uploads gespeichert (`storage.store` 150). Strikt nacheinander (ein media-Worker, schwere Werkzeuge zusätzlich systemweit per Sperre), Werkzeuge mit `nice 19`, je Datei höchstens `FILE_PREVIEW_TIMEOUT_SECONDS` (300) plus Zeitlimits je Werkzeug. Sehr große Dateien (Direktmodus) nur teilweise entschlüsselt (MP4/MOV gezielt, sonst Anfang/Ende; `MEDIA_FULL_DECRYPT_MAX_GB`, `MEDIA_PARTIAL_MAX_MB`, 14.1).
- **Wann:** Uploads, Sync, Workspace-Links und Direktmodus sofort (30 s nach dem Upload). Importe (Google Drive/Takeout) und der Bestand gedrosselt: Der Scheduler (`files.preview_backfill`, stündlich, direkt im Takt) erfasst den Bestand über einen Lesezeiger (je Lauf höchstens 20 000 Versionen, neueste zuerst; ~450 000 Drive-Dateien sind nach etwa einem Tag erfasst) und plant je Stunde höchstens `FILE_PREVIEW_BACKFILL_PER_HOUR` (Standard `600`, `0` = aus) Jobs ein, gleichmäßig über die Stunde verteilt. Noch wartende zählen mit. Bei 600/h dauern 100 000 Bilder etwa eine Woche.
- **Fehler:** Nicht darstellbare Dateien werden einmal versucht und als `failed` markiert (Log `Datei-Vorschau nicht erzeugbar`, Spalte `file_previews.last_error`); unerwartete Fehler höchstens dreimal. Kein Alarm je Datei. Sandbox startet nicht → Alarm wie bei Medien, nichts wird aufgegeben.
- **CLI:**

  ```
  sudo -u polder /opt/polder/server/bin/polder files:previews --status          # Stand je Zustand, wartende Jobs, Bestand erfasst?
  sudo -u polder /opt/polder/server/bin/polder files:previews --backfill-now=200 # sofort 200 nachziehen (ohne Verteilung)
  sudo -u polder /opt/polder/server/bin/polder files:previews --retry-failed     # fehlgeschlagene erneut (gedrosselt)
  ```
- **Platz:** SSD nur kurz (Arbeitsdateien in `spool/tmp`, fertige Vorschau bis `verified` in `spool/objects`); Box etwa 10–30 KB (`thumb`) + 150–400 KB (`large`) je Bild.
- **Zwischenspeicher (schnelle Ordneransichten):** Ausgeliefert wird aus `CACHE_DIR/file-previews/` (Standard `/var/cache/polder/file-previews/`), nicht für jedes Bild einzeln von der Box. Frisch erzeugte Vorschauen kommen sofort hinein, sonst nach dem ersten Abruf. Einträge sind verschlüsselt (Schlüssel aus dem Hauptschlüssel abgeleitet, nach `key:rotate` werden sie neu gefüllt), Schlüssel ist die unveränderliche ID des Vorschau-Blobs; Zugriff und Löschstand prüft immer zuerst die Datenbank. Grenzen: `FILE_PREVIEW_CACHE_MB` (`thumb`, Standard `512` ≈ 20 000–40 000 Bilder) und `FILE_PREVIEW_CACHE_LARGE_MB` (`large`, Standard `1024` ≈ 3 000–6 000 Bilder; `0` = aus). Am längsten unbenutzte Einträge fliegen zuerst (beim Schreiben höchstens alle 10 min, sonst stündlich in `maintenance.cleanup`, Log-Feld `file_preview_cache`). Platzbedarf auf der SSD also höchstens etwa 1,5 GiB; ein Verlust des Ordners ist unkritisch (wird von der Box nachgefüllt). Belegung: `du -sh /var/cache/polder/file-previews`.

**Update auf diesen Stand:** `polder-update` (Migration `0021_file_previews`; legt u. a. den Index `file_versions_created_id_idx` an – bei ~450 000 Versionen wenige Sekunden), danach `systemctl restart 'polder-worker@*'` und `/opt/polder/deploy/install.sh nginx` (eigene Zone für Workspace-Vorschaubilder). Optional `FILE_PREVIEW_BACKFILL_PER_HOUR` in `/etc/polder/polder.env`.

**Update „schnelle Vorschaubilder“:** `polder-update` genügt (keine Migration, keine nginx-Änderung; PHP-FPM und Worker startet es neu, offene Workspace-Seiten holen die neue Drosselung beim Neuladen). Optional `FILE_PREVIEW_CACHE_MB`/`FILE_PREVIEW_CACHE_LARGE_MB` in `/etc/polder/polder.env`. `CACHE_DIR` muss für PHP-FPM und Worker beschreibbar sein (`install.sh` legt `/var/cache/polder` mit `2770 polder:polder` an).

## 15. Agent auf Linux-Servern installieren (polder-agent)

Server (z. B. ein Webserver oder der Polder-Server selbst) sichern sich mit `polder-agent` in ihr eigenes restic-Repository (Abschnitt 13, Konzept 5): alles außer Systemdateien, Datenbanken vorher als Dump, Paketliste dazu. Entwicklung und Verhalten: `client/README.md`.

### 15.1 Bereitstellung auf dem Polder-Server

`install.sh agent` (in `install.sh all` enthalten) installiert `golang-go`, verlinkt `polder-build-agent` nach `/usr/local/sbin` und baut die Linux-Programme nach `/opt/polder/agent-dist/` (amd64/arm64 + `.sha256`, dazu `install.sh` mit der Server-URL). `polder-update` baut danach bei jedem neuen Stand neu (unveränderter Stand wird übersprungen). nginx liefert nur diese Dateien unter `https://polder.example.org/agent/` aus (ohne Anmeldung, Cache 5 min). Der Build lädt beim ersten Mal die Go-Module über `proxy.golang.org` (ausgehend 443/tcp); Module und Build-Cache liegen in `/var/cache/polder-agent-build`.

```
polder-build-agent --force                       # neu bauen
curl -fsSL https://polder.example.org/agent/polder-agent-linux-amd64.sha256
```

### 15.2 Installieren und koppeln (auf dem zu sichernden Server)

Voraussetzung: Debian/Ubuntu, amd64 oder arm64, als root.

```
curl -fsSL https://polder.example.org/agent/install.sh | sudo bash
# mit Gerätenamen:  … | sudo bash -s -- --name "web-01"
```

Das Skript installiert `restic` und `ca-certificates`, falls sie fehlen (apt; vorhandene Pakete werden nicht aktualisiert, Dienste nicht neu gestartet; ist restic älter als 0.17, z. B. Ubuntu 24.04, lädt es restic 0.18 von GitHub nach `/usr/local/bin` und prüft die Prüfsumme), lädt `polder-agent` vom Polder-Server, prüft die SHA-256-Prüfsumme, installiert nach `/usr/local/bin/polder-agent` und startet die Kopplung: Im Terminal erscheint ein **Code** (15 min gültig). Im Web (angemeldet) unter „Geräte → Gerät hinzufügen“ (oder in der App) den Code bestätigen. Danach richtet das Skript den Dienst `polder-agent.service` ein und zeigt den Status. Erneut ausführen = Update (Kopplung bleibt erhalten).

Vor dem ersten Backup muss im Web ein **Backup-Passwort** festgelegt sein (Einstellungen); bis dahin meldet der Agent „Backup-Passwort fehlt“. Zeitplan (Standard 24 h), Zeitfenster, Upload-Limit, Ausschlüsse und Datenbank-Dumps stellt man im Web am Gerät ein. Für Server mit Kundenverkehr empfiehlt sich ein Zeitfenster in der Nacht; wie der Agent den laufenden Betrieb schont: 15.5.

**Erste Sicherung erst nach Bestätigung.** Ein neu gekoppelter Server sichert **nicht** sofort mit Standardeinstellungen (früher: z. B. 450 GB samt Kartenkacheln, Datenbank-Rohdateien und Plesk-Dumps mitten im Kundenverkehr). Bis die Einstellungen bestätigt sind, zeigt das Web am Gerät „Einrichtung offen“ mit einer Kurz-Checkliste – **Zeitfenster** (nachts), **Was wird gesichert** (Ordnerauswahl), **Ausschlüsse** (Kartenkacheln, Caches, Dumps anderer Werkzeuge), **Datenbanken** (Auswahl je Datenbank/Tabelle) – und `polder-agent status` meldet „Erste Sicherung wartet auf Bestätigung der Einstellungen im Web“. Ablauf:

1. Im Web unter „Geräte → <Server>“ die Punkte prüfen und speichern (Speichern im Web aktiviert noch nichts).
2. „Einstellungen passen – Sicherung aktivieren“ (die erste Sicherung startet dann im Zeitfenster bzw. gleich) oder „Erste Sicherung jetzt starten“. Auch „Jetzt sichern“ oben am Gerät und das Speichern der Einstellungen in der App gelten als Bestätigung.
3. Vorher geht nur von Hand am Server: `polder-agent backup` (Hinweis: mit den aktuellen Einstellungen; der Zeitplan bleibt bis zur Bestätigung aus).

PCs (Desktop-App) sichern wie bisher gleich nach dem Koppeln. Ältere polder-agent-Versionen sichern vor der Bestätigung ebenfalls nicht: Der Server meldet ihnen „pausiert“, lehnt Läufe mit `409 backup_not_confirmed` ab und lässt restic keine Daten hochladen (auch `polder-agent backup` geht dort erst nach der Bestätigung – Agent aktualisieren: Installationsbefehl erneut ausführen). Schon vor diesem Stand gekoppelte Geräte gelten als bestätigt (Migration `0025_backup_confirmation.sql`); bei ihnen ändert sich nichts. Ein Server, der ein altes Gerät ersetzt (`replacesDeviceId`), muss ebenfalls bestätigt werden (Ordnerauswahl und Pfade werden nicht übernommen). Überfällig-Meldungen gibt es für unbestätigte Server nicht; nach der Bestätigung zählt die Frist ab der Bestätigung.

### 15.3 Prüfen

```
polder-agent status                 # gekoppelt, online, letzte/nächste Sicherung, Fehler
polder-agent backup --wait          # jetzt sichern und auf das Ende warten
polder-agent snapshots              # Sicherungsstände dieses Geräts
polder-agent logs -n 100            # Protokoll (/var/log/polder-agent/agent.log), alternativ:
journalctl -u polder-agent -n 100 --no-pager
ls -l /var/backups/polder-agent/    # Paketlisten (dpkg-selections.txt, apt-manual.txt); Datenbanken sind eigene Snapshots (/luma-db/…)
```

Konfiguration: `/etc/polder-agent/` (`config.json`, `token` nur root), Zustand: `/var/lib/polder-agent/`. Häufige Meldungen: „Gerät wurde in Polder entfernt“ → `polder-agent pair --force`; „restic … zu alt“ → Installer erneut ausführen; Lauf `warning` → einzelne Dateien nicht lesbar oder ein Dump fehlgeschlagen (Details: `polder-agent status`, Web → Läufe).

Betriebsdaten fürs Dashboard (nur Server, nur lesend, docs/API.md „Dashboard: Betriebsdaten der Server“): Dienste (systemd), Anfragen/s und 5xx-Anteil, PHP-FPM, Datenbank-Verbindungen/Abfragen, TLS-Ablauf, ausstehende Updates, „Neustart nötig“. Am Server wird dafür nichts eingerichtet. Optional: Anfragen/s kommen genauer aus einer schon vorhandenen nginx-Statusseite auf 127.0.0.1 (`location = /nginx_status { stub_status; allow 127.0.0.1; deny all; access_log off; }`) bzw. Apache `server-status` – fehlt sie, zählt der Agent die Zugriffsprotokolle. Die Zahl der Updates stammt aus den vorhandenen Paketlisten (`apt list --upgradable`, alle 6 h); aktuell halten sie `unattended-upgrades` bzw. `apt update` (macht der Agent nicht).

Betriebsdetails (nur für den Eigentümer in der Geräteansicht, nie auf Displays/Push/Mail; docs/API.md „Dashboard: Betriebsdetails eines Servers“) – ebenfalls nur lesend, am Server wird nichts geändert:
- **Zertifikate**: nur aus der aktiven Konfiguration (nginx: `nginx.conf` und dessen `include`s; Apache: `apache2.conf`, `ports.conf`, `*-enabled/` und deren `Include`s; Plesk `plesk.conf.d`) und certbot (`/etc/letsencrypt/live/<Name>` mit `renewal/<Name>.conf`). Gemeldet: Namen, Gültigkeit, Aussteller, selbstsigniert, Dateien, certbot-Name, Fingerprint (SHA-256), genutzt von nginx/Apache und je Block Konfigurationsdatei und Servernamen – auch deaktivierte Seiten (`sites-available` ohne Link) als „inaktiv“, damit vor dem Löschen sichtbar ist, wer die Datei noch einträgt. Ein Zertifikat, das nur in deaktivierten Seiten steht, zählt nicht. Private Schlüssel werden nie gemeldet: Schlüsseldateien werden nicht geöffnet, aus Dateien mit Zertifikat und Schlüssel (Plesk) wird nur der Zertifikatsteil ausgewertet.
- **Updates**: je Paket installierte/neue Version und Suite aus `apt list --upgradable` (Sicherheitsupdates zuerst).
- **Fehlgeschlagene Units**: `systemctl show` (Beschreibung, Ergebnis, seit, Exit-Code, Unit-Datei) und das Paket per `dpkg -S <Unit-Datei>`.
- **HTTP-5xx** der letzten 24 h aus den Zugriffsprotokollen (nur neu Geschriebenes): Host, Methode, Pfad ohne Query-String, Status, Upstream-Zeit – keine Client-IP, kein Benutzer, kein Referer/User-Agent.
- **Fehlerprotokolle** von nginx, Apache und PHP-FPM (Pfade aus `error_log`/`ErrorLog`, `php-fpm.conf`, Standardpfade; nur neu Geschriebenes, nur `error` und schwerer, die neuesten 100 der letzten 24 h). Meldungen bereinigt: ohne Client-Adressen, Referer/Host, Query-Strings, Zugangsdaten in URLs, Passwort-/Token-/Authorization-/Cookie-Werte; öffentliche IPs maskiert; höchstens 300 Zeichen.
- **Datenbank-Last** (Reiter „Datenbank-Last“, Klick auf „DB … Verb.“ einer Server-Kachel): je Instanz, welche Abfragen die Datenbank beschäftigen. Immer: alle 30 s eine Stichprobe der Abfragen, die gerade seit mindestens 1 s laufen (MySQL/MariaDB `information_schema.PROCESSLIST`, PostgreSQL `pg_stat_activity`), über 24 h zusammengefasst je Abfrageform, Datenbank und Benutzer (Ausführungen, beobachtete Gesamt-/Höchstdauer, Zustand wie „Sending data“ bzw. Warten auf eine Sperre, „läuft gerade“). Kürzere Abfragen und solche zwischen zwei Stichproben fehlen – die Liste zeigt die langen, nicht jede langsame Abfrage aus dem Slow-Log. Zusätzlich alle 5 min, **nur wenn auf der Instanz schon aktiv**: die teuersten Abfrageformen seit dem Start der Datenbank aus `performance_schema` (MySQL ab 5.7 standardmäßig an) bzw. `pg_stat_statements`. Abfragetexte werden im Agent bereinigt, bevor sie den Server verlassen: Zeichenketten, Zahlen, Listen und Platzhalter werden zu `?`, Kommentare entfallen, höchstens 300 Zeichen – nie Werte, Client-Adressen oder Zugangsdaten. Der Agent schaltet dafür nichts ein (kein `SET GLOBAL`, kein Slow-Log, keine Konfiguration, kein `CREATE EXTENSION`).
- **Prozesse / Verursacher** (Reiter „Prozesse“, Klick auf CPU/RAM/Load oder „FPM …“ einer Kachel): jede Minute aus `/proc` die Prozesse mit der meisten CPU bzw. dem meisten Arbeitsspeicher (RSS) und dieselben Werte je Gruppe – PHP-FPM-Pool (bei Plesk die Domain, also welche Seite die Last erzeugt), Container (Docker-Name aus `config.v2.json`, sonst kurze ID; auch Podman/containerd/LXC), systemd-Unit, Benutzersitzung, Kernel-Threads. Dazu je Gruppe die Höchstwerte der letzten 24 h (mit Zeitpunkt) und je Stunde die Hauptverursacher – so lässt sich auch eine vergangene Spitze im CPU-Verlauf zuordnen. CPU wie `top`: 100 % = ein Kern (Mittel über die Minute). Gemeldet werden nur Programmname (`comm`), Benutzer und Gruppe – **nie Befehlszeilen** (sie können Passwörter enthalten); die Befehlszeile wird nur bei PHP-FPM für den Pool-Namen gelesen. Die 24-h-Werte liegen nur im Speicher des Agents: nach einem Neustart beginnen sie neu.
Nach einem Neustart des Agents beginnen 5xx-Liste und Fehlerprotokolle leer (es wird nur ab dann Geschriebenes gelesen). Gesendet bei Änderung (frühestens alle 5 min – mit Prozessen und Datenbank-Last also meist alle 5 min), sonst alle 30 min, höchstens 256 KB.

Software, Dienste, HTTP-Statistik und Verfügbarkeit (docs/API.md „Dashboard: Software, Dienste und HTTP-Statistik“, „Dashboard: Verfügbarkeit der Server“) – ebenfalls nur lesend, nur für den Eigentümer:
- **Software** (Reiter „Software“; beim Start des Agents und alle 6 h, gesendet bei Änderung bzw. alle 24 h, höchstens 384 KB – eigener Teil neben den Details, die 256-KB-Grenze bleibt): Pakete aus `/var/lib/dpkg/status`, Apache-Module aus `mods-enabled`, nginx-Version und -Module aus der Programmdatei und `modules-enabled` (nginx wird nicht gestartet), PHP-Versionen (Debian `/etc/php`, Plesk `/opt/plesk/php`, TuxCare `/opt/alt/phpNN`) mit den Erweiterungen laut `php.ini`/`conf.d` je SAPI (kein `php -m` – das würde den Interpreter mit allen Erweiterungen starten; fest einkompilierte fehlen daher), Datenbank-Plugins (`information_schema.PLUGINS`) und PostgreSQL-Erweiterungen je Datenbank (`pg_extension`, höchstens 50 Datenbanken) nur per `SELECT`, Docker/containerd/Podman, node/python3/java/go aus dpkg, Kernel, OS, Plesk-Version, Neustart nötig samt `/run/reboot-required.pkgs`. Keine Konfigurationsinhalte.
- **Dienste** (Reiter „Dienste“, alle 5 min; gesendet bei Änderung frühestens alle 5 min, sonst alle 30 min, höchstens 192 KB): laufende Dienste und Timer per `systemctl show`, lauschende Ports aus `/proc/net/{tcp,udp}{,6}` mit Prozess/Dienst über `/proc/<pid>/fd` (nur Bind-Adressen, keine Verbindungen), Container von Docker (`config.v2.json`: Name, Abbild, Zustand, Zeiten, Neustarts, Compose-Projekt/-Dienst, veröffentlichte Ports ohne Host-IP – keine Umgebungsvariablen, Befehle, Mounts, übrigen Labels), Podman (rootful, `containers.json`) und LXC (`/var/lib/lxc`), Zustand von Podman/LXC aus den cgroups; im Reiter nach Engine und Compose-Projekt gruppiert.
- **Weitere Software** (Reiter „Software“, nach Kategorien): Mail, Cache/Queue, Proxy, Sicherheit, TLS, DNS, Dateidienste, Backup, Panel, Suche, Überwachung, Laufzeiten – Version aus dpkg; Erweiterungen nur aus Dateien (globale Node-Module, pip-Pakete unter `/usr/local`, aktive fail2ban-Jails, Redis-Module ohne Argumente, Plesk-Erweiterungen).
- **HTTP-Statistik** (Reiter „HTTP-Fehler“): Antworten je Statusgruppe (2xx, 3xx, 404, 401/403, 429, 499, übrige 4xx, 500, 502, 503, 504, übrige 5xx), je Site und Stunde, häufigste und letzte 4xx – aus denselben Zugriffsprotokollen, ohne Client-IP, Query-String, User-Agent.
- **Verfügbarkeit** (Reiter „Verfügbarkeit“, Kachel „online seit …“): Die Cloud wertet die Heartbeats aus – mehr als 90 s ohne Kontakt eines Servers = Ausfall, Ursache aus den gemeldeten Startzeiten (Neustart / Agent neu gestartet / Verbindung unterbrochen), Tabelle `device_outages`, 365 Tage aufbewahrt. Der Agent zählt zusätzlich seine fehlgeschlagenen Verbindungsversuche (24 h, nur im Speicher). Kurze Lücken durch ein Update des Agents bleiben meist unter 90 s; ein Neustart der Cloud selbst (z. B. Update) erscheint bei allen Servern als „Verbindung unterbrochen“. Für Ausfälle gibt es keine neuen Push-/Mail-Hinweise (die Online-Anzeige bleibt bei 180 s).
- **System** (Reiter „System“, alle 5 min): RAID aus `/proc/mdstat`; SMART per `smartctl` (alle 6 h, `-n standby` – schlafende Platten werden nicht geweckt; für SMART `smartmontools` installieren, sonst fehlt der Teil); Kernel-Fehler der letzten 24 h aus `journalctl -k` (OOM-Kills, Abstürze, E/A-, Dateisystem- und ATA-Fehler – nur Art, Prozessname bzw. Gerät); Zeitsynchronisation (`timedatectl`, `chronyc`); Mail-Warteschlange (`postqueue -j` bzw. `exim -bpc`, nur Anzahlen); fehlgeschlagene SSH-Anmeldungen (Journal, nur gezählt) und fail2ban-Zähler je Jail (keine Adressen); Cron-Zeitpläne mit Benutzer und Datei – **nie die Befehle**.
- **Alarm bei RAID/SMART:** degradiertes RAID → kritische Benachrichtigung „RAID md1 degradiert“ (höchstens alle 6 h je Array), SMART-Fehler → Warnung „Datenträger sda: SMART-Fehler“ (höchstens täglich), über denselben Weg wie „Server-Backup überfällig“; die Kachel zeigt beides rot. Abhilfe: `cat /proc/mdstat`, `mdadm --detail /dev/md1`, defekte Platte tauschen; `smartctl -a /dev/sda`.
- **Ende der Unterstützung (EOL):** die Cloud vergleicht OS, PHP, PostgreSQL, MariaDB/MySQL, Node.js und Python mit der Tabelle `server/src/Metrics/EolTable.php` (Hinweis ab 90 Tagen vor dem Ende, rot wenn abgelaufen). Pakete aus Debian selbst (z. B. nodejs 20 in Debian 13) zählen bis zum Ende des Debian-Releases, Fremdquellen (NodeSource, PGDG, Sury, MariaDB-Repo, Plesk, TuxCare) nach dem Hersteller. **Pflege:** neue Versionen bzw. geänderte Daten dort eintragen (Quellen: endoflife.date, Hersteller) und deployen.
- **Änderungen** (Reiter „Änderungen“): Pakete neu/entfernt/aktualisiert, Container neu/entfernt/Abbild geändert, aktivierte Dienste gestartet/beendet – aus dem Vergleich der Meldungen, 90 Tage bzw. höchstens 2000 Einträge je Server.
- **Domain-Ablauf:** Job `domains.check` (täglich 05:10 UTC, Queue `maintenance`) fragt per RDAP (HTTPS zu den Registrierungsstellen, z. B. `rdap.denic.de`, `rdap.verisign.com`; Bootstrap `data.iana.org`) das Ablaufdatum der Domains ab, die die Server in Zertifikaten und Zugriffsprotokollen nennen – höchstens 200 Abfragen je Lauf, je Domain höchstens täglich. Ohne ausgehendes HTTPS bleibt der Ablauf „unbekannt“. Warnung ab 30 Tagen vor Ablauf.
- **Update auf diesen Stand:** `polder-update` (Migration `0027_server_inventory_availability.sql`: neue Tabellen `device_ops_parts`, `device_outages`, `device_ops_changes`, `domain_expiry`, vier nullbare Spalten an `devices` – sofort, ohne Umschreiben der Tabelle), `systemctl restart 'polder-worker@*'` (neuer Job `domains.check`), danach den Agent auf den Servern aktualisieren (Installationsbefehl erneut ausführen; für SMART ggf. `apt install smartmontools`). Ältere Agents laufen weiter; für sie gibt es Verfügbarkeit (Ursache „Neustart“ aus der gemeldeten Laufzeit), aber keine Software-/Dienste-/HTTP-/System-Angaben. Keine neuen Einstellungen in `polder.env`.

**Optional: genauere Datenbank-Last** (vom Betreiber von Hand, nie vom Agent; nur wenn gewünscht – beides kostet etwas Speicher/CPU in der Datenbank). Zeigt die Detailansicht „performance_schema ist aus“ bzw. „pg_stat_statements nicht geladen/angelegt“, kommt die Liste nur aus den Stichproben. Wer jede Abfrageform mit Laufzeiten sehen möchte:
- **MariaDB/MySQL:** in einer eigenen Datei, z. B. `/etc/mysql/mariadb.conf.d/60-performance-schema.cnf` (Plesk/MySQL: `/etc/mysql/conf.d/…`), `[mysqld]` / `performance_schema = ON` eintragen und die Datenbank **neu starten** (`systemctl restart mariadb` – kurzer Ausfall, in einem ruhigen Moment). Der Consumer `statements_digest` ist danach standardmäßig an (Meldung „Consumer statements_digest aus“ → `performance-schema-consumer-statements-digest = ON` in derselben Datei). Mehrbedarf: rund 100–400 MB Arbeitsspeicher je nach Version und Einstellungen. Rückgängig: Datei löschen, neu starten.
- **PostgreSQL:** eine eigene Datei, z. B. `/etc/postgresql/<Version>/main/conf.d/96-pg-stat-statements.conf`, mit `shared_preload_libraries = 'pg_stat_statements'` anlegen, PostgreSQL **neu starten** (`systemctl restart postgresql@<Version>-main`), dann einmal `runuser -u postgres -- psql -d postgres -c 'CREATE EXTENSION pg_stat_statements'` (der Agent liest die Sicht in der Datenbank `postgres`). Steht `shared_preload_libraries` schon woanders (`grep -r shared_preload_libraries /etc/postgresql/<Version>/main/`), gilt der zuletzt gelesene Eintrag (`conf.d` alphabetisch nach `postgresql.conf`): die eigene Datei so benennen, dass sie danach kommt, und die dort schon eingetragenen Bibliotheken mit aufführen (kommagetrennt). Auf dem Polder-Server gehört `conf.d/95-navicat.conf` dem Betreiber – diese Datei nie ändern. Mehrbedarf: wenige MB; Rückgängig: eigene Datei löschen, neu starten (`DROP EXTENSION` nicht nötig).
Ohne diese Schritte bleibt alles wie bisher: Zähler, langsame Abfragen/Min. und die Stichproben funktionieren immer.

### 15.4 Wiederherstellen

```
polder-agent snapshots --device "web-01"
polder-agent ls --device "web-01" --time "2026-10-01 12:00" --path /etc
polder-agent restore --device "web-01" --time "2026-10-01 12:00" --path /etc/nginx --target /root/restore
polder-agent restore --snapshot 1a2b3c4d --path /srv/www --target / --overwrite always   # an den Originalort
```

`--time` nimmt den letzten Snapshot bis zu diesem Zeitpunkt (lokale Zeit), `--snapshot` eine ID (Präfix genügt). Ohne `--device` gilt dieses Gerät; mit `--device` lässt sich auch von einem anderen eigenen Gerät wiederherstellen (z. B. auf einem neu aufgesetzten Server, nachdem er gekoppelt wurde – im Web beim Bestätigen „ersetzt Gerät …“ wählen, dann geht das Backup im selben Repository weiter). Mit Zielordner bleibt die Ordnerstruktur erhalten (`/root/restore/etc/nginx/…`); `--target /` stellt an den Originalort mit Besitzer und Rechten wieder her (nur `--path` nötig; vorhandene übergeordnete Ordner behalten Rechte und Zeiten; liegt dort, wo der Snapshot einen Ordner hat, eine Datei, bricht der Agent ab). `--overwrite`: `never`, `always` oder `if-newer` (Standard). Achtung: restic überschreibt vorhandene Dateien an Ort und Stelle – bricht eine Wiederherstellung am Originalort ab, können einzelne Dateien halb geschrieben sein; im Zweifel erst in einen Zielordner wiederherstellen und vergleichen. Datenbank-Dumps sind eigene Snapshots (Tag `luma-db`, je Datenbank die Datei `/luma-db/<Instanz>/<Datenbank>.sql`, Rollen/Benutzer in `_globals.sql`): wiederherstellen mit `--snapshot <ID> --path /luma-db --target /root/restore`, dann von Hand einspielen, z. B. `runuser -u postgres -- psql -d <Datenbank> -f /root/restore/luma-db/postgresql-5432/<Datenbank>.sql` (Datenbank vorher anlegen; MySQL/MariaDB: `mysql <Datenbank> < …`). Der Agent selbst spielt nie etwas zurück – er schreibt nicht in Datenbanken. Pfade mit `*`, `?` oder `[` gelten wörtlich (keine Muster).

Entfernen: `polder-agent uninstall-service` (Konfiguration bleibt), Gerät im Web entfernen.

### 15.5 Last: Schonung des laufenden Betriebs

Grundsatz: Der Server beantwortet während des Backups weiter alle Kundenanfragen zügig. Der Agent nimmt nur, was übrig ist, liest Datenbanken nur, und bricht lieber ab, als die Platte zu füllen (eine volle Platte legt Datenbank und Dienste lahm).

| Bereich | Standard |
|---|---|
| CPU | Unit: `Nice=15`, `CPUSchedulingPolicy=batch`, `CPUWeight=20` (andere Dienste 100), `CPUQuota` = 50 % je Kern (2 vCPU: 100 % = ein Kern); restic mit `GOMAXPROCS` = Hälfte der Kerne. Gilt für alle Kindprozesse (restic, `polder-agent db-dump`, pg_dump/mysqldump). Nice wirkt unter cgroup v2 nur innerhalb der Unit – zwischen den Diensten zählt `CPUWeight`. |
| Arbeitsspeicher | `MemoryHigh=25%`, `MemoryMax=40%` des RAM (4 GB RAM: 1 / 1,6 GB), `OOMScoreAdjust=500`: darüber verliert zuerst der Agent seinen Seitencache bzw. wird restic beendet (Lauf = Fehler), nie ein Kundendienst. restic braucht für den Index einige hundert MB je TB; scheitern Läufe mit `oom`/`Killed` im Journal, `MemoryMax` per Drop-in anheben. |
| I/O | `IOSchedulingClass=idle`, `IOWeight=20` – wirkt nur mit dem Scheduler BFQ (`cat /sys/block/sda/queue/scheduler`). Bei `mq-deadline`/`none` (Cloud-Server) begrenzen CPUQuota und Upload-Grenze die Lesemenge; harte Grenze bei Bedarf per Drop-in, z. B. `IOReadBandwidthMax=/dev/sda 50M`. Datenbank-Dumps gehen als Strom direkt an restic (keine Dump-Datei). |
| Netz | Upload-Limit aus dem Web; steht dort „unbegrenzt“, gilt auf Servern 20 MiB/s. restic: höchstens 5 Verbindungen, Wiederholungen mit Wartezeit; fehlgeschlagene Läufe erst nach 15 min, 1 h, 4 h erneut. |
| Datenbanken | Eine Datenbank nach der anderen, je ein Dump-Prozess (`pg_dump` ohne `-j`), konsistent ohne Tabellensperren (MySQL/MariaDB `--single-transaction --quick --skip-lock-tables`), PostgreSQL wartet höchstens 30 s auf eine Sperre (`lock_timeout`) und bricht dann ab (Warnung, nächster Lauf). |
| Last | Ein geplantes Backup wartet, solange die Load (1- und 5-Minuten-Mittel) über der Kernzahl liegt oder weniger als 10 % Arbeitsspeicher verfügbar sind – höchstens 4 h am Stück, dann läuft es trotzdem (Status „System ausgelastet – Sicherung verschoben“). Im Lauf wartet es vor jeder Datenbank und vor den Dateien, zusammen höchstens 30 min. Von Hand gestartete Backups warten nicht. |
| Speicherplatz | Start nur, wenn unter `/var/lib/polder-agent` (restic-Cache) und `/tmp` mindestens 5 % frei sind (1–5 GiB, bei kleinen Dateisystemen wie einem tmpfs höchstens 10 % ihrer Größe); sinkt der freie Platz im Lauf unter die Hälfte davon, bricht der Agent ab („zu wenig freier Speicherplatz“). |
| Zeitplan | Fester Versatz je Gerät bis 15 min beim Beginn des Zeitfensters und bei Wiederholungen (nicht alle Geräte gleichzeitig). Nie zwei Läufe gleichzeitig (Agent und restic-Sperre). `prune`/`check` macht nur der Polder-Server (13.1), nie während eines Backups. |
| Betriebsdaten | Messwerte alle 5 s nur aus `/proc`, Dienste und Datenbanken (`SHOW`/`pg_stat_*`) minütlich, Prozesse (`/proc/*/stat`, `status`, `cgroup`; einige ms) minütlich, laufende Datenbank-Abfragen alle 30 s (eine kurze `SELECT`-Abfrage je Instanz, Zeitlimit 8 s), `performance_schema`/`pg_stat_statements` alle 5 min (nur falls aktiv), TLS stündlich, `apt list --upgradable` alle 6 h, Zugriffsprotokolle nur das neu Geschriebene; kein `du`/`find` über Verzeichnisbäume. |

Anpassen:
- Unit per Drop-in (bleibt bei Updates erhalten): `systemctl edit polder-agent`, z. B. `[Service]` / `CPUQuota=50%` / `MemoryMax=1G`.
- Agent in `/etc/polder-agent/config.json` (wirkt ab dem nächsten Lauf; fehlt/0 = Standard, `-1` = aus bzw. unbegrenzt): `"limits": {"resticCpus": 1, "serverUploadKBps": 10240, "maxLoadPerCpu": 1.0, "minFreeMemPercent": 10, "minFreeDiskMB": 2048, "maxDeferHours": 4}`.

**Auf dem Polder-Server selbst** (kleiner Server mit PHP-FPM, PostgreSQL, Workern und Spool auf derselben SSD) zusätzlich im Web am Gerät:
- Zeitfenster außerhalb von prune (01–05 UTC), Konfigurations-Backup (02:30) und pgBackRest (03:15), z. B. 23:00–01:00 (Serverzeit UTC).
- Upload-Limit z. B. 10 MB/s: der Upload läuft über nginx/PHP (Anmeldung je Anfrage) und den rest-server auf die Storage Box – dieselbe Leitung wie Spool → Box.
- Ausschlüsse `/var/lib/polder/spool` (geht ohnehin auf die Box) und `/var/spool/pgbackrest`. Die Datenbank `polder` sichert pgBackRest (Abschnitt 8); einen zusätzlichen Dump nur bei kleiner Datenbank, sonst „nur Struktur“.
- `polder-update` (Migrationen) nicht während eines Datenbank-Dumps: pg_dump hält bis zum Ende Lesesperren, ein `ALTER TABLE` wartet darauf, und Anfragen auf dieselbe Tabelle warten dahinter.

## 16. Desktop-App installieren (Windows/macOS)

Die Desktop-App „Polder“ (Wails, `client/desktop`, Beschreibung und Entwicklung: `client/desktop/README.md`) ist die Oberfläche zu `polder-agent`: Übersicht, Wiederherstellen, Synchronisierung, Einstellungen. Der **Dienst** `polder-agent` (Windows-Dienst „Polder Agent“ bzw. launchd-Daemon) erledigt Backups, Sync und Wiederherstellung auch ohne geöffnete App; die App zeigt an und stößt an (lokale Schnittstelle `127.0.0.1:47613`). Die Installer enthalten App, Dienst und restic (0.18.1, im Build gegen `SHA256SUMS` geprüft).

### 16.1 Herunterladen

Die Installer baut GitHub Actions (Workflow „Client (polder-agent)“): Repository → **Actions** → letzten erfolgreichen Lauf wählen → unten **Artifacts**: `Polder-Setup.exe` (Windows), `Polder.pkg` (macOS, Universal: Apple Silicon und Intel). GitHub liefert sie als ZIP (auspacken); die `.sha256`-Datei daneben dient zur Kontrolle (`certutil -hashfile Polder-Setup.exe SHA256` bzw. `shasum -a 256 Polder.pkg`). Artefakte werden 30 Tage aufbewahrt; für dauerhafte Links ein GitHub-Release anlegen, die Dateien anhängen und die Adresse in `web/js/config.js` (`AGENT_DOWNLOADS`) eintragen – dann erscheinen die Links im Web unter „Geräte → Gerät hinzufügen“. Ein Linux-Archiv der App (`Polder-linux-amd64`) entsteht zusätzlich, ist aber nicht Teil der Installer.

Die Installer sind **nicht signiert** (keine Entwickler-ID, keine Notarisierung):

- **Windows:** SmartScreen meldet „Der Computer wurde durch Windows geschützt“ → **Weitere Informationen → Trotzdem ausführen**. Danach die Rechteabfrage (UAC) bestätigen.
- **macOS:** Paket per **Rechtsklick → Öffnen** starten und „Öffnen“ bestätigen. Alternativ doppelklicken, dann **Systemeinstellungen → Datenschutz & Sicherheit** → ganz unten „Polder.pkg wurde blockiert“ → **Dennoch öffnen**. Das Paket entfernt für die installierten Programme das Quarantäne-Kennzeichen, die App öffnet danach ohne weitere Warnung (sonst: Rechtsklick auf die App in „Programme“ → Öffnen). Mindestens macOS 12.

### 16.2 Windows

1. `Polder-Setup.exe` ausführen (Administratorrechte nötig). Installiert nach `C:\Program Files\Polder\` (`Polder.exe`, `polder-agent.exe`, `restic.exe`), richtet den Dienst „Polder Agent“ ein (`polder-agent install-service --gui-user <angemeldeter Benutzer>`; automatischer Start, Neustart bei Fehlern), legt eine Startmenü-Verknüpfung an und lässt die App beim Anmelden minimiert im Infobereich starten. Fehlt die Microsoft-Komponente **WebView2**, lädt der Installer sie nach.
2. **Update:** Installer erneut ausführen. Er beendet App und Dienst (eine laufende Sicherung wird unterbrochen und später fortgesetzt), ersetzt die Dateien und startet den Dienst neu; Konfiguration, Kopplung und Sync-Zustand in `%ProgramData%\Polder Agent\` bleiben.
3. **Still installieren** (Software-Verteilung): `Polder-Setup.exe /S`. Der Benutzer der Oberfläche wird als an der Konsole angemeldeter Benutzer ermittelt; ohne angemeldeten Benutzer (reine Dienst-Sitzung) bekommt niemand Zugriff auf die App – dann nachträglich als Administrator `"C:\Program Files\Polder\polder-agent.exe" install-service --gui-user "PC\Benutzer"`.
4. **Deinstallieren:** „Einstellungen → Apps“ → Polder, oder `"C:\Program Files\Polder\Uninstall.exe"`. Der Dienst wird entfernt; auf Wunsch (Abfrage; still mit `/PURGE`) auch `%ProgramData%\Polder Agent` (Konfiguration, Kopplung, Protokolle) – dann muss der PC neu gekoppelt werden.
5. **Prüfen:** `sc query PolderAgent` (läuft?), Protokoll `%ProgramData%\Polder Agent\Logs\agent.log` (auch in der App unter Einstellungen → „Protokoll anzeigen“), Protokoll der Oberfläche `%LocalAppData%\Polder\oberflaeche.log`.

### 16.3 macOS

1. `Polder.pkg` öffnen (siehe 16.1) und den Anweisungen folgen (Administratorkennwort). Installiert `/Applications/Polder.app` und unter `/Library/Application Support/Polder Agent/` den Dienst `polder-agent`, `restic` und `uninstall.sh`; richtet den launchd-Daemon `com.lumamedien.polder.agent` ein, schaltet den Autostart der App für den angemeldeten Benutzer ein (LaunchAgent `~/Library/LaunchAgents/com.lumamedien.polder.plist`, minimiert) und öffnet die App.
2. **Festplattenvollzugriff (einmalig, wichtig):** Ohne ihn kann macOS dem Dienst Ordner wie Dokumente, Schreibtisch, Downloads oder Mail verweigern – die Sicherung meldet dann Warnungen. **Systemeinstellungen → Datenschutz & Sicherheit → Festplattenvollzugriff → „+“** → `/Library/Application Support/Polder Agent/polder-agent` hinzufügen (im Dialog ⌘⇧G, Pfad einfügen) und einschalten; danach den Computer neu starten oder `sudo launchctl kickstart -k system/com.lumamedien.polder.agent`. Die App zeigt bis zur ersten erfolgreichen Sicherung einen Hinweis mit Knopf, der die Einstellung öffnet (`x-apple.systempreferences:com.apple.preference.security?Privacy_AllFiles`).
3. **Update:** Paket erneut ausführen (Dienst wird kurz angehalten, Kopplung bleibt).
4. **Deinstallieren:** `sudo "/Library/Application Support/Polder Agent/uninstall.sh"` (Konfiguration und Kopplung bleiben) bzw. mit `--purge` (alles löschen).
5. **Prüfen:** `sudo launchctl print system/com.lumamedien.polder.agent | head`, Protokoll `/Library/Logs/Polder Agent/agent.log`, Installationsprotokoll `/var/log/polder-install.log`.

### 16.4 Erste Schritte nach der Installation

1. App öffnen → **Gerät koppeln** (optional Gerätename) → die App zeigt den **Code** groß an und öffnet den Link im Browser. Im Web (angemeldet) den Code bestätigen; die App erkennt das automatisch.
2. Im Web unter **Einstellungen** das **Backup-Passwort** festlegen (bis dahin zeigt die App „Kein Backup-Passwort festgelegt“ und sichert nicht). Zeitplan, Zeitfenster, Limits, Ausschlüsse und Aufbewahrung stellt man im Web am Gerät ein; die App zeigt sie unter „Einstellungen“ an (nur lesen, Knopf „Im Web bearbeiten“).
3. **Wiederherstellen** in der App: Backup-Passwort eingeben (15 Minuten freigeschaltet, „Sperren“ beendet es früher) → Gerät (auch der alte Computer) → Zeitpunkt (Kalender/Liste) → Dateien/Ordner → Zielordner oder ursprünglicher Ort → Überschreib-Regel → Start.
4. **Synchronisierung:** Lokalen Ordner und Ordner in „Dateien“ wählen; Änderungen gehen in beide Richtungen, bei Konflikten bleibt die Cloud-Fassung am Originalnamen und die lokale als „Name (Konflikt …)“ erhalten.

### 16.5 Fehlerbilder

| Meldung in der App | Ursache und Abhilfe |
|---|---|
| „Der Polder-Dienst läuft nicht“ | Dienst starten (Windows: `sc start PolderAgent` als Administrator oder „Dienste“ → Polder Agent; macOS: `sudo launchctl kickstart -k system/com.lumamedien.polder.agent`). Die App verbindet sich danach selbst. Startet er nicht: Protokoll des Dienstes lesen, Installer erneut ausführen. |
| „Der Polder-Dienst ist nicht eingerichtet“ | Die Zugangsdatei `localapi.token` fehlt – Installation unvollständig. Installer erneut ausführen. |
| „Kein Zugriff auf den Polder-Dienst“ | Die Zugangsdatei ist für das aktuelle Benutzerkonto nicht lesbar: Der Dienst wurde für einen anderen Benutzer freigegeben (es gibt genau einen). Als Administrator `polder-agent install-service --gui-user <Benutzer>` ausführen (Windows: `PC\Benutzer`). |
| „Der Polder-Dienst lehnt den Zugriff ab“ | Token nach Neuinstallation nicht mehr aktuell – Dienst neu starten. |
| „Gerät wurde entfernt“ | Das Gerät wurde im Web entfernt: in der App neu koppeln (Backups bleiben im Web bestehen). |
| „Backups sind gesperrt“ | Backup-Passwort erneut eingeben (Freischaltung läuft nach 15 Minuten ohne Nutzung ab oder endet mit einem Neustart des Dienstes). 5 falsche Eingaben in 5 Minuten sperren die Eingabe kurz. |

### 16.6 360°-Videos vorbereiten (Abspielversionen vom PC)

Große 360°-Videos (Insta360 `.insv` mit zwei Videospuren, HEVC, 25–30 GB) rechnet **ein PC** in eine Abspielversion um (H.264, `side_by_side` 2880 px bzw. equirektangular ≤ 3840 × 1920, ~12 Mbit/s, AAC 128 kbit/s) und lädt sie hoch; der Server rechnet nie selbst um (API: „Vom PC erzeugte Abspielversionen“). Nur Geräte der Art `desktop`.

- **Einschalten:** im Web in den Geräte-Einstellungen (`proxyJobs`, Standard aus) **und** in der App unter Einstellungen → „360°-Videos“ (dort Standard an; lokal ausgeschaltet gewinnt immer). Zeitfenster und „nur am Netzteil“ kommen aus dem Web und lassen sich in der App für diesen PC überschreiben („Wie im Web“ setzt zurück). Änderungen in der App wirken sofort; ein laufender Auftrag wird beim Ausschalten, am Ende des Zeitfensters oder bei Akkubetrieb abgebrochen und beim Server freigegeben – der angefangene Download bleibt und wird später fortgesetzt.
- **Ablauf:** höchstens ein Auftrag; nur wenn das System nicht ausgelastet ist und keine Sicherung/Wiederherstellung läuft (Lastschutz wie bei Backups, 15.5). Vorher wird der Platz geprüft (Rest des Originals + 10 % bzw. geschätzte Abspielversion + Mindestreserve), sonst Freigabe und neuer Versuch nach einer Stunde. Original nach `<Daten>/proxy-cache/` (Windows `%ProgramData%\Polder Agent\Daten\proxy-cache`, macOS `…/Polder Agent/Daten/proxy-cache`), fortsetzbar per Range und gegen die SHA-256 (ETag) geprüft; ffmpeg läuft mit niedrigster Priorität (Windows `IDLE_PRIORITY_CLASS`, sonst nice 19, Linux zusätzlich I/O „idle“). Hardware-Encoder (NVENC, Quick Sync, AMF, VideoToolbox) nur nach erfolgreichem Probelauf, sonst `libx264 -preset veryfast`; scheitert er im Auftrag, folgt ein zweiter Lauf mit libx264. Fehler (ffmpeg, Prüfsumme) meldet der Agent mit Text an den Server – nach 3 Fehlschlägen bietet der Server das Video nicht mehr an. Reste eines Absturzes räumt der Dienst beim Start auf (angefangene Downloads bleiben 6 h).
- **ffmpeg:** Zuerst `proxyJobs.ffmpegPath` in `config.json` (nur von Administratoren änderbar, nicht über die App; `ffprobe` daneben), dann `PATH` und übliche Orte (macOS `/opt/homebrew/bin`, `/usr/local/bin`). **Windows** ohne ffmpeg: Der Dienst lädt einmalig ffmpeg 8.1.2 „essentials“ von gyan.dev über den versionierten GitHub-Spiegel (`https://github.com/GyanD/codexffmpeg/releases/download/8.1.2/ffmpeg-8.1.2-essentials_build.zip`, 109 728 040 Bytes, SHA-256 `db580001caa24ac104c8cb856cd113a87b0a443f7bdf47d8c12b1d740584a2ec`), packt nur `ffmpeg.exe`/`ffprobe.exe` (eigene, fest hinterlegte Prüfsummen, vor jeder Verwendung geprüft) sowie `LICENSE`/`README.txt` nach `%ProgramData%\Polder Agent\Daten\tools\ffmpeg-8.1.2\` aus. Lizenz: ffmpeg ist GPLv3 (mit libx264), wird unverändert und getrennt vom Agent ausgeführt; Lizenztext und `HINWEIS-LIZENZ.txt` liegen daneben. macOS/Linux: ffmpeg selbst installieren (`brew install ffmpeg` bzw. Paket `ffmpeg`), sonst zeigt die App „ffmpeg fehlt – bitte installieren“. Neue ffmpeg-Version: in `client/internal/proxyjobs/fetch.go` URL, Größe und alle drei Prüfsummen zusammen ändern.
- **Lokale Schalter** (`config.json`, Abschnitt `proxyJobs`): `enabled`, `window` (`{ "from": "", "to": "" }` = jederzeit), `onlyOnAC`, `hardwareEncoder` (`false` = nur libx264), `ffmpegPath`.
- **Prüfen:** App → Einstellungen → „360°-Videos“ (Zustand, laufender Auftrag mit Prozent, letzter Fehler, ffmpeg-Version/Encoder); Protokoll-Einträge beginnen mit „360°-Abspielversionen:“.

## 17. 360°-Aufnahmen (Insta360)

Konzept: `docs/KONZEPT-360.md`. Der Server erkennt 360°-Fotos/-Videos (Insta360 `.insv`/`.insp`/`.lrv` sowie equirektangulare Dateien mit Spherical-/GPano-Metadaten), verknüpft Proxy-Video (LRV) und Exporte mit dem Original und rechnet für die Vorschau **ein Einzelbild** um. Videos werden **nicht** umgewandelt (keine zusätzliche CPU-Last außer dem Vorschaubild); dafür gibt es weder Job noch Worker.

- **Nach dem Update** (Migration `0016_media_360.sql`) einmal vorhandene Medien neu prüfen (Insta360-Endungen, Medien mit 2:1/1:1-Seitenverhältnis oder unbekannter Größe; mit `--all` alle):
  ```bash
  sudo -u polder /opt/polder/server/bin/polder media:projection-scan --dry-run
  sudo -u polder /opt/polder/server/bin/polder media:projection-scan
  ```
  Die Jobs laufen im Worker `media` (niedrige Priorität); manuell gesetzte Projektionen bleiben unverändert. Die Clients erhalten die Änderungen über den Sync-Feed – jedes geprüfte Medium erscheint dort, auch ohne Änderung (bei `--all` entsprechend viele Einträge). Ändert sich die Projektion eines Dual-Fisheye-Mediums, erzeugt der Worker dessen Vorschau neu. Migration `0017_media_360_followups.sql` gleicht Proxy-Videos (LRV), die vom Papierkorb-/Archiv-Zustand ihres Originals abweichen, einmalig an.
- **Optionale Vorgaben** in `polder.env` (nur bei Bedarf, danach `systemctl restart polder-worker@media` und `media:projection-scan`): `INSTA360_PHOTO_FOV_DEG` (Standard 204), `INSTA360_VIDEO_FOV_DEG` (190) – Sichtfeld je Linse, falls die Naht doppelt oder lückenhaft wirkt; `INSTA360_ROLL_DEG` (0) – z. B. `180`, falls alle Insta360-Aufnahmen auf dem Kopf stehen. Einzelne Medien korrigiert man in der Web-Oberfläche („Mehr“ → „360°: Bild steht Kopf – drehen“) bzw. per `PATCH /media/{id}`.
- **Handy-Sicherung:** `.insv/.insp` sichert die App nur mit „Zugriff auf alle Dateien“ (Einstellungen der App), `.lrv` nur zusammen mit dem Original. Dateien im privaten Ordner der Insta360-App sind für andere Apps nicht lesbar – vorher nach `DCIM/…` kopieren oder über die Web-Oberfläche hochladen.
- **Meldung „… kann das 8K-Original nicht abspielen“:** erwartet bei 8K-Videos mit getrennten Linsenspuren bzw. HEVC ohne passenden Dekoder, wenn kein LRV gesichert ist. Abhilfe: LRV mitsichern oder in Insta360 Studio exportieren (der Export wird automatisch bevorzugt angezeigt).

### 17.1 Abspielversionen (LRV in „Dateien“, vom PC erzeugt)

Der Server rechnet weiterhin **nichts** um (`docs/API.md` „360°-Abspielversionen“). Abgespielt wird die LRV der Kamera, sonst eine Abspielversion, die ein PC mit polder-agent bzw. Desktop-App erzeugt und hochlädt.

- **LRV-Zuordnung in „Dateien“:** `LRV_<Datum>_<Zeit>_<NN>_<Nr>.lrv` ↔ `VID_…​.insv` im selben Ordner, per Trigger bei jeder Änderung (Spalte `file_nodes.lrv_node_id`). Dateien von vor dem Update ordnet der Scheduler einmalig zu (`files.lrv_backfill`, stündlich direkt im Takt, je Lauf höchstens 20 000 Knoten mit Kamera-Namen über den Teilindex `file_nodes_lrv_walk_idx`; Stand in `system_state` `files.lrv_backfill`, Log `LRV-Zuordnung nachgezogen`). Nur DB, keine Werkzeuge.
- **Proxy-Jobs:** nur Geräte mit `kind: desktop` und Einstellung `proxyJobs.enabled` (Standard aus; im Web unter Geräte-Einstellungen, lokal in der Desktop-App – lokal aus gewinnt). Vergeben werden eigene 360°-Videos ohne LRV/Proxy und ohne Abspielversion, die Browser nicht abspielen (zwei Spuren, HEVC u. Ä., breiter als 4096 px). Ein Job je Gerät, Sperre 6 h; nach 3 Fehlschlägen wird ein Inhalt nicht mehr angeboten. Tabelle `proxy_jobs` (`failures`, `last_error`, `device_id`, `lease_until`). Erneut anbieten: `DELETE FROM proxy_jobs WHERE failures >= 3;` (bzw. mit `AND id = '…'`).
- **Speicher:** Abspielversionen sind Blobs `kind = 'playback'` (LMC1, Spool → Box → `verified`, Direktmodus ab `SPOOL_DIRECT_THRESHOLD_GB` wie andere Uploads), Zeilen in `playback_versions`, Speicher zählt beim Eigentümer. Eine neue Version des Originals bzw. endgültiges Löschen von Datei, Version oder Medium löscht sie samt Blob (Trigger → `storage.delete`). Belegung: `SELECT count(*), pg_size_pretty(sum(size)) FROM playback_versions;`
- **Sicherheit:** Ein Agent-Token darf zusätzlich nur die Proxy-Job-Endpunkte und – solange es einen gültigen Job auf ein Medium hält – genau dessen Original laden (`GET /media/{id}/original`); alle anderen Foto-Endpunkte bleiben gesperrt.
- **nginx:** `GET …/playback/{id}` (Dateien und Medien) wird wie Originale ungepuffert gestreamt (`location` in `deploy/nginx/polder.conf`).

**Update auf diesen Stand:** `polder-update` (Migration `0022_playback_versions`: Teilindizes über `file_nodes`/`file_previews`/`media` – bei ~450 000 Knoten wenige Sekunden), danach `systemctl restart 'polder-worker@*'` und `/opt/polder/deploy/install.sh nginx`. Keine neuen Einstellungen in `polder.env`.
