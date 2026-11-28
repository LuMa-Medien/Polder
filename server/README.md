# Polder – Server

PHP-Server der privaten Foto-/Video-Cloud: HTTP-API (Slim 4), Worker (Jobqueue in PostgreSQL)
und Verwaltungs-CLI. Konzept: `../docs/KONZEPT.md`, API-Vertrag: `../docs/API.md`,
Dateiformate: `../docs/FORMATE.md`.

## Lokale Entwicklung

Voraussetzungen: PHP ≥ 8.3 (Produktion 8.4) mit pdo_pgsql, sodium, zip, pcntl; PostgreSQL;
`vipsthumbnail`, `exiftool`, `ffmpeg`/`ffprobe`, `dcraw_emu` (libraw) für Metadaten und Vorschauen.

```bash
composer install
cp .env.example .env                 # Werte anpassen (DB, Google-Client-IDs …)
bin/polder db:migrate
bin/polder key:generate                # Hauptschlüssel → var/keys/kek-1 (offline sichern!)
bin/polder storage:init                # Spool-Verzeichnisse + Storage-Box-Marker
php -S 127.0.0.1:8089 -t public      # API unter http://127.0.0.1:8089/api/v1
bin/polder worker:run storage          # je Queue ein Worker: storage, media, packs, maintenance, import
bin/polder schedule:tick               # periodische Jobs (Produktion: systemd-Timer alle 5 Min.)
```

Konten werden nur in der Datenbank freigeschaltet:
`UPDATE users SET status = 'active' WHERE id = …;` (Id vorher per `SELECT id, email FROM users;` ermitteln, die E-Mail ist nicht eindeutig; Admin-Push: `is_admin = true`).

## Tests und Analyse

```bash
vendor/bin/phpunit                                   # nutzt die Datenbank polder_test
POLDER_TEST_DB_DSN='pgsql:host=127.0.0.1;dbname=polder_test_api' vendor/bin/phpunit   # andere Test-DB
php /opt/phpstan/phpstan.phar analyse                # phpstan.neon: Level 6, src/ und tests/
```

HTTP-Tests laufen direkt gegen die Slim-App (Anfragen im Speicher, `tests/Http/HttpTestCase.php`);
Google-Anmeldung und Benachrichtigungen werden dort durch Fakes ersetzt. Externe Werkzeuge
(vips, exiftool, ffmpeg) müssen installiert sein.

## Struktur

| Pfad | Inhalt |
|---|---|
| `public/index.php` | Front-Controller (Basis `/api/v1`), streamt Antworten stückweise |
| `src/Http/` | App-Factory mit allen Routen, Fehler-Middleware (Fehlercodes aus API.md), Eingabeprüfung, Range, Streams |
| `src/Auth/` | Google-ID-Token-Prüfung (JWKS), Sitzungs-Tokens `lmc_…` (nur SHA-256 in der DB), Auth-Middleware |
| `src/Api/` | Controller je Bereich (Auth, Sessions, Media, Uploads, Previews, Packs, Trash, Sync, Albums/People, Health) |
| `src/Media/` | Repository (immer mit `user_id`-Filter), Presenter (Media-JSON), Ingest, Löschen, Metadaten, Vorschau-Erzeugung, RAW+JPEG-Paare |
| `src/Upload/` | fortsetzbare Uploads (anlegen, Stücke anhängen, abschließen) |
| `src/Packs/` | Vorschau-Pakete bauen/zusammenfassen, LMB1-Download, Spool-Aufräumen |
| `src/Storage/` | Spool, Storage Box, Speichern/Löschen/Prüfen von Blobs, Schlüsselrotation, Wiederherstellung ohne DB |
| `src/Maintenance/` | Scheduler, Papierkorb, Wartung, Überwachung |
| `src/Notify/` | Admin-Benachrichtigungen: Log, FCM HTTP v1, Mail (kritisch), Entprellung |
| `src/Crypto/` | LMC1 (Originale) und LMP1 (Pakete), Schlüsselring |
| `src/Import/` | Google-Takeout-Import |
| `src/Cli/` | `bin/polder` und Befehle (`bin/polder help`) |
| `config/` | `services.php` (DI), `jobs.php` (Jobtyp → Handler), `commands.php` |
| `migrations/` | SQL-Migrationen (`bin/polder db:migrate`) |

## Jobs

| Typ | Queue | Auslöser |
|---|---|---|
| `storage.store` / `storage.delete` | storage | Upload, Paketbau / endgültiges Löschen |
| `media.extract`, `preview.ensure` | media | jedes neue Medium (Vorschau nach 30 Min., falls das Handy keine liefert) |
| `packs.build` | packs | ~10 Min. nach neuen Vorschauen; Folgejob/stündlicher Nachlauf für liegengebliebene |
| `packs.compact` | packs | täglich 02:00 UTC |
| `monitor.check` | – (direkt in `schedule:tick`) | alle 5 Minuten |
| `maintenance.cleanup`, `previews.cleanup` | maintenance | stündlich |
| `trash.purge` | maintenance | täglich |
| `trash.empty` | media | `POST /trash/empty` mit mehr als 50 Einträgen |
| `storage.scrub` | maintenance | sonntags 04:00 UTC |

## Wichtige CLI-Befehle

`session:list|revoke`, `storage:status|verify|init [--box=…]`, `storage:list`, `storage:register`, `storage:set` (Speicherpool, `docs/BETRIEB.md` „Weitere Storage Box anbinden“), `key:generate [--version=N]`, `key:rotate --to=N [--audit]` (Ablauf: `docs/BETRIEB.md`, Kapitel 10), `recover:scan [--dry-run]`,
`jobs:list|retry`, `notify:send [--dedupe-clear=KEY]|test`, `schedule:tick`, `import:takeout [--max-pending-gb=N] [--foreground] [--resume=ID]|status|report`.
