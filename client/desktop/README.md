# Polder – Desktop-Oberfläche (Wails)

Die Oberfläche zu `polder-agent` für Windows und macOS (Linux zum Ausprobieren): Übersicht, Wiederherstellen,
Synchronisierung, Einstellungen, Kopplung. Konzept: `docs/KONZEPT-DATEIEN-BACKUP.md` (Abschnitte 5.7, 5.9, 6),
Schnittstelle zum Dienst: `docs/AGENT-LOCAL-API.md`, Betrieb/Installation: `docs/BETRIEB.md` (Abschnitt 16).

Die Oberfläche **zeigt nur an und stößt an**. Backups, Sync und Wiederherstellung laufen im Dienst
(`polder-agent`, LocalSystem/root) – auch wenn die Oberfläche geschlossen ist. Sie spricht ausschließlich mit der
lokalen Schnittstelle des Dienstes (`http://127.0.0.1:47613/v1/…`, Token aus `localapi.token`), nie direkt mit dem
Polder-Server und nie mit restic.

## Aufbau

```
main.go, app.go        Wails-Anwendung; app.go enthält die an die Webansicht gebundenen Methoden
tray*.go               Symbol im Infobereich (nur Windows, fyne.io/systray)
guilog.go              Protokoll der Oberfläche (%LocalAppData%\Polder\oberflaeche.log bzw. ~/.cache/…)
internal/agentapi      HTTP-Client der lokalen Schnittstelle (Token-Datei, Fehlerarten, Pfadprüfung)
internal/monitor       Zustandsabfrage (2 s bei Aktivität, sonst 10 s) und Ableitung von Symbol/Tooltip
internal/autostart     Autostart (Windows: Run + StartupApproved, macOS: LaunchAgent, Linux: XDG-Autostart)
frontend/              Webansicht: HTML/CSS/JS-Module ohne Build-Werkzeug (Stil der Web-Oberfläche)
  js/format.js, restore-model.js, overview-model.js   reine Logik, getestet
  js/views/*.js        Übersicht, Wiederherstellen, Synchronisierung, Einstellungen, Fehlerseite
tests/*.test.mjs       Tests der reinen JS-Module (node --test)
devtools/fakeagent     Nachbau der lokalen Schnittstelle mit Beispieldaten (zum Entwickeln)
build/                 Symbole (appicon.png, windows/icon.ico), Info.plist, Manifest; make-icons.py erzeugt sie aus web/favicon.svg
assets/                Fenstersymbol und Symbole für den Infobereich (je Zustand)
installer/windows      NSIS-Skript (Polder-Setup.exe)
installer/macos        pkgbuild/productbuild-Skripte (Polder.pkg), Deinstallationsskript
installer/linux        .desktop-Datei (nur für das Archiv des CI-Jobs desktop-linux)
scripts/               fetch-restic.ps1 / .sh: restic laden und gegen SHA256SUMS prüfen
```

Die Webansicht hat **keinen** Netzwerkzugriff (Content-Security-Policy `default-src 'self'`). Sie ruft über
`window.go.main.App.Call(Methode, Pfad, Body)` die lokale Schnittstelle auf; Go prüft, dass nur
`GET/POST/DELETE` auf `/v1/…` möglich ist. Alle Texte aus Daten (Dateinamen, Pfade, Meldungen) werden als
Textknoten gesetzt, nie als HTML.

## Entwickeln

Voraussetzungen: Go 1.25 (das Modul braucht es wegen Wails 2.16; `GOTOOLCHAIN=auto` lädt es nach),
Node 22 (nur für die Tests). Für den GUI-Build unter Linux zusätzlich `libgtk-3-dev` und
`libwebkit2gtk-4.1-dev`, unter macOS Xcode-Kommandozeilenwerkzeuge, unter Windows nichts (WebView2 ist Teil von
Windows 11 bzw. wird vom Installer geladen).

```
cd client/desktop
go install github.com/wailsapp/wails/v2/cmd/wails@v2.16.0

# Prüfen ohne GUI (läuft überall)
gofmt -l . ; go vet -tags webkit2_41 ./... ; GOOS=windows go vet ./...
go test -race ./internal/...
node --test "tests/*.test.mjs"

# Ohne laufenden Dienst ausprobieren: Demo-Dienst mit Beispieldaten
export POLDER_AGENT_HOME=/tmp/polder-demo
go run ./devtools/fakeagent -scenario paired        # paired | backup | unpaired | nopassword | offline | error
# in einem zweiten Terminal (gleiche Umgebungsvariable):
wails build -skipbindings -tags webkit2_41 && "./build/bin/Polder"   # Linux (Ubuntu 24.04: webkit2_41); macOS/Windows ohne -tags
# Backup-Passwort der Demo: demo1234; „Gerät koppeln“ gilt nach 10 s als bestätigt
```

Mit `POLDER_AGENT_HOME` liest die Oberfläche Token und `config.json` aus `$POLDER_AGENT_HOME/config/` – genau wie der
echte Dienst. Ohne die Variable gelten die Systempfade (`%ProgramData%\Polder Agent`, `/Library/Application Support/Polder Agent`,
`/etc/polder-agent`). Mit dem echten Dienst reicht `POLDER_AGENT_HOME` zu setzen, wenn auch der Dienst so gestartet wurde
(`polder-agent run`, siehe `client/README.md`).

Bauen (ohne Installer):

```
wails build -skipbindings -trimpath -ldflags "-s -w -X github.com/LuMa-Medien/polder/client/internal/version.Version=v1.0.0"
# Linux: zusätzlich  -tags webkit2_41      macOS universal: -platform darwin/universal
# → build/bin/Polder(.exe|.app)
```

`-skipbindings` ist wichtig: Die Webansicht benutzt `window.go.main.App` direkt, es werden keine
`wailsjs`-Dateien erzeugt.

Symbole neu erzeugen (nur nötig, wenn sich das Logo ändert; benötigt `rsvg-convert` oder `cairosvg`):
`python3 client/desktop/build/make-icons.py`.

## Installer

Die Installer baut jede Installation selbst auf ihrem Server (`deploy/bin/polder-build-clients`, siehe
`docs/BETRIEB.md` 2.8) und bietet sie unter „Gerät hinzufügen“ mit SHA-256 an; CI prüft nur (Tests, NSIS-Probelauf).

| Datei | Wo gebaut | Inhalt |
|---|---|---|
| `Polder-Setup.exe` (+ `.sha256`) | Server (Linux): Wails-Cross-Build für Windows + NSIS | NSIS-Installer, unsigniert |
| `Polder.pkg` | nur auf einem Mac: Befehl aus Verwaltung → Einstellungen → Apps und Agent (`server/resources/build-macos.sh`, lädt den Quellstand des Servers, baut mit `installer/macos/build-local.sh` und lädt das Paket hoch) oder direkt `installer/macos/build-local.sh` | Paket, Universal (arm64 + x86_64), unsigniert, ad-hoc signierte Binaries |

restic wird von den offiziellen GitHub-Releases geladen (feste Version, Standard 0.18.1) und gegen die `SHA256SUMS` des
Releases geprüft; eine abweichende Prüfsumme bricht den Bau ab. Die App hat keine fest eingebaute Server-Adresse: Beim
Koppeln wird die Adresse des eigenen Servers eingegeben.

### Windows (`installer/windows/polder.nsi`)

Installiert nach `%ProgramFiles%\Polder\`: `Polder.exe`, `polder-agent.exe`, `restic.exe`. Ablauf: Oberfläche und
vorhandenen Dienst beenden → Dateien kopieren → WebView2-Laufzeit prüfen (bei Bedarf von Microsoft laden) →
`polder-agent install-service --gui-user <angemeldeter Benutzer>` (der Benutzer wird als Konsolenbenutzer ermittelt,
nicht als das Konto, das die Admin-Rechte bestätigt) → Startmenü-Verknüpfung → Autostart (`HKLM\…\Run`, minimiert).
Update = Installer erneut ausführen. Kommandozeile: `Polder-Setup.exe /S` (still), `/D=Pfad` (Zielordner).
Deinstallation über „Apps & Features“ oder `Uninstall.exe` (`/S` still, `/PURGE` löscht auch `%ProgramData%\Polder Agent`;
sonst bleiben Konfiguration und Kopplung erhalten bzw. es wird gefragt).

Lokal prüfen (Linux/macOS/Windows mit NSIS): mit Platzhalterdateien übersetzen,
`makensis -DVERSION=0.0.0 -DVIVERSION=0.0.0.0 -DGUI_EXE=… -DAGENT_EXE=… -DRESTIC_EXE=… polder.nsi`.
Das Verhalten beim Ausführen (Dienst, Registry, Verknüpfungen) lässt sich nur unter Windows prüfen.

### macOS (`installer/macos/build-pkg.sh`)

`pkgbuild` + `productbuild` (nur unter macOS). Das Paket legt `/Applications/Polder.app` und
`/Library/Application Support/Polder Agent/{polder-agent,restic,uninstall.sh}` an. `preinstall` entlädt den alten Dienst;
`postinstall` ermittelt den Konsolenbenutzer (`stat -f%Su /dev/console`), führt
`polder-agent install-service --gui-user <Benutzer>` aus (launchd-Daemon `com.lumamedien.polder.agent`), schaltet den Autostart
der App für diesen Benutzer ein (`"Polder" --enable-autostart` im Namen des Benutzers → LaunchAgent
`~/Library/LaunchAgents/com.lumamedien.polder.plist`) und öffnet die App. Die App ist **nicht** relokatibel
(sonst würde der Installer eine beliebige andere Kopie auf der Platte aktualisieren). Mindestens macOS 12 (Go 1.25).
Binaries werden vor dem Paketieren per `codesign --sign -` ad-hoc signiert (für Apple Silicon nötig, ersetzt keine
Entwickler-ID). Deinstallation: `sudo "/Library/Application Support/Polder Agent/uninstall.sh" [--purge]`.

## Unsignierte Programme öffnen

Weder Installer noch Programme sind signiert/notarisiert (keine Entwickler-ID).

- **Windows:** SmartScreen zeigt „Der Computer wurde durch Windows geschützt“ → „Weitere Informationen“ → „Trotzdem ausführen“.
- **macOS:** Das Paket nicht doppelklicken, sondern **Rechtsklick → Öffnen** (dann „Öffnen“ bestätigen). Alternativ
  Doppelklick, dann Systemeinstellungen → **Datenschutz & Sicherheit** → ganz unten „Polder.pkg wurde blockiert“ → **Dennoch öffnen**.
  Die installierten Programme entfernt das Paket aus der Quarantäne; die App öffnet danach ohne weitere Warnung. Wird sie
  trotzdem blockiert: Rechtsklick auf „Polder“ in „Programme“ → Öffnen.
  Meldet macOS „… ist beschädigt und kann nicht geöffnet werden“ (Gatekeeper bei unsignierten, aus dem Browser geladenen
  Paketen – die Datei ist in Ordnung, vergleiche `shasum -a 256` mit der `.sha256`), im Terminal installieren – das
  umgeht die Prüfung des Finders: `sudo installer -pkg ~/Downloads/Polder.pkg -target /`. Das Paket ist Universal
  (Intel und Apple Silicon), ab macOS 12.
- **Festplattenvollzugriff (macOS, einmalig):** Systemeinstellungen → Datenschutz & Sicherheit → Festplattenvollzugriff →
  „+“ → `/Library/Application Support/Polder Agent/polder-agent` hinzufügen und einschalten. Die App zeigt den Hinweis an und
  öffnet die Einstellung per Knopf (`x-apple.systempreferences:com.apple.preference.security?Privacy_AllFiles`).

## Entscheidungen und Grenzen

- **Infobereich/Menüleiste:** Unter **Windows** gibt es ein Symbol im Infobereich (Status als Farbpunkt, Tooltip mit
  Fortschritt, Menü „Öffnen“, „Jetzt sichern“, „Beenden“); das Schließen des Fensters versteckt es dorthin, der Autostart
  startet ohne Fenster. `fyne.io/systray` läuft dazu mit eigenem Fenster und eigener Nachrichtenschleife auf einem eigenen
  Thread, unabhängig von der Schleife von Wails. Gelingt der Start des Symbols nicht (5 s), bleibt das Fenster normal sichtbar.
  Unter **macOS** wäre die Statusleiste von `fyne.io/systray` eine zweite Cocoa-Anwendungsschleife neben der von Wails; ohne
  Mac zum Testen wurde das nicht riskiert: Dort gibt es ein normales Fenster, der Autostart startet es minimiert (im Dock),
  und „Fenster schließen“ beendet nur die Oberfläche (der Dienst arbeitet weiter). Unter Linux hängt ein Symbol von der
  Desktopumgebung ab – ebenfalls normales Fenster.
- **Ein Benutzer:** `polder-agent install-service --gui-user` speichert genau einen Benutzer, der das Token der lokalen
  Schnittstelle lesen darf. Auf Computern mit mehreren Konten kann nur dieser Benutzer die Oberfläche nutzen (die anderen
  sehen die Fehlerseite „Kein Zugriff“). Einen anderen Benutzer freischalten: als Administrator
  `polder-agent install-service --gui-user <Benutzer>` (ersetzt den bisherigen).
- **Eine Instanz je Benutzer** (`SingleInstanceLock`): Ein zweiter Start holt das vorhandene Fenster nach vorn
  (ein zweiter Autostart mit `--minimized` tut nichts).
- **Backup-Passwort:** Die Oberfläche fragt es ab (`/v1/backup/unlock`), speichert es nie und hält es nur im Eingabefeld.
  Die Freischaltung gilt 15 Minuten im Dienst (nicht in der Oberfläche) und endet mit „Sperren“ oder einem Neustart des Dienstes.
- **Wiederherstellung „umbenennen“:** bietet restic nicht (siehe `docs/AGENT-LOCAL-API.md`); die Oberfläche weist darauf hin
  und bietet `if-changed`, `if-newer`, `always`, `never`.

## Sprachen (Englisch, Deutsch)

Standard ist Englisch. Die Desktop-App folgt der Systemsprache; unter „Einstellungen → Sprache“ lässt sich
System/English/Deutsch wählen (gespeichert in `gui.json` im Benutzer-Konfigurationsordner). Texte:
`frontend/js/i18n/en.js` und `de.js` (Schlüssel `t()`/`tn()`; ein Test prüft gleiche Schlüssel und Platzhalter),
Go-Seite (Tray, Meldungen): `client/internal/i18n`. Die Kommandozeile von `polder-agent` nimmt `--lang=en|de`,
das Konfigurationsfeld `language` oder `LC_ALL`/`LC_MESSAGES`/`LANG` (Windows: Anzeigesprache, macOS: AppleLanguages).
Die lokale Schnittstelle liefert Meldungen englisch plus Codes (`messageCode`, `backup.nextDueCode`), die App übersetzt.
