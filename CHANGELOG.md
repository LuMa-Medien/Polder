# Changelog

## v0.1.1 – security and reliability fixes

- **Security (installer and client builds)**: root scripts (`install.sh`, `polder-build-clients`, local storage setup) no
  longer follow symlinks in paths the `polder` service user can write (`/var/lib/polder`, `/var/log/polder`,
  `/var/cache/polder`, local data directory). Directories and files there are created as `polder`; ownership and modes
  are only set on the verified directory itself (`deploy/lib/polder-fs.sh`). Previously a compromised service user could
  have made root change ownership or permissions of arbitrary files. Update with `polder-update`.
- **Pinned restic checksums**: the restic binaries bundled with the Windows and macOS apps (and used in CI) are verified
  against checksums stored in the repository instead of the `SHA256SUMS` file from the same download source.
- **macOS app upload**: a part repeated by `curl --retry` is accepted instead of aborting the upload with 409; leftovers of
  an aborted part are discarded.
- **Strict ID checks**: device IDs and paging cursors are validated as real UUIDs.
- **Update notification**: a new version only counts as notified once the push or mail was actually delivered; failed
  notifications are retried on the next check.

## v0.1.0 – first public release

Status: early. Installation and upgrade paths are new; the operations documentation under `docs/` is German-only so far.

- **Languages (English and German)**: English is the default and fallback, German is a full translation (web UI, API messages, CLI, installer, alerts, e-mails, Takeout import report). The
  instance default is set with `DEFAULT_LOCALE` (Admin → Settings, `install.sh --locale=…`; takeovers of an existing
  German installation are pre-filled with `de`); every account can choose its own language (`users.locale`,
  `PATCH /me`, My account). Before sign-in the web UI uses the browser language and falls back to the instance default;
  it can be switched on the sign-in and setup pages. API error messages (`error.message`), rights and limits catalogs,
  setting labels, e-mails (alerts, invitations, overdue backups) and push texts are translated; error `code`s are
  unchanged. `install.sh`, `polder-update` and `bin/polder` choose the language with `--lang=de|en`, `POLDER_LANG` or
  `LANG`. Web routes are language-neutral (invitation links are now `#/invitation/…`, `#/einladung/…` still works).
  The Android app sends its language as `Accept-Language`. Intentionally left German: server operating logs, the
  German documentation (`docs/`), and the display names of some stored data (e.g. upload folder "Web-Upload").
- **Modules**: `backup`, `dashboard`, `photos`, `drive` – choose any combination at install, in the web setup or under
  Admin → Modules; disabling a module hides it and locks its API, data stays untouched.
- **Installation**: `install.sh` with storage choice (local directory, SMB/CIFS or SFTP, separately for data and backups),
  generated master key and a one-time setup key; first administrator is created in the browser (web setup).
  `PHP_VERSION` and `PG_VERSION` are configurable; pool, socket and units follow the configured PHP version.
- **Updates**: `polder-update` (workers stop, pull, composer, migrations, PHP-FPM reload, workers start, clients rebuild
  – switchable under Admin → Settings → Apps and agent), `polder-healthcheck` for diagnosis. A daily update check
  (GitHub releases of LuMa-Medien/polder, own address or off under Admin → Settings → Updates) shows administrators a
  hint with version, release notes and update command and notifies them once per new version; nothing is updated
  automatically.
- **Photos**: Android app with gallery, automatic upload, free-up space, albums, 360° media.
- **Drive**: files in the browser, desktop sync client (Windows, macOS), sharing, workspaces and upload links.
- **Backups**: Polder Agent with restic for servers and PCs (files and databases, versioned, encrypted with a backup
  password); browse, download and restore in the web UI.
- **Dashboard**: load, services, databases, TLS, storage usage and operating details; read-only display links.
  Disk capacity as its own gauge on the server tile (fullest local file system); operating details → System show disk
  and RAID sizes and a table of mounted file systems (network shares only as type "network", without host or share).
- **Organizations, roles, rights and limits**: hierarchical rights, role templates, per-account overrides, organizations
  with owner/admin/member/viewer, limits for devices, storage, display links, shares, retention and upload bandwidth;
  enforced on the server, hidden in web, agent and apps; audit log.
- **LDAP sign-in** (optional): OpenLDAP, Active Directory, FreeIPA; group mapping to roles, organizations and
  administrator; step-by-step connection test.
- **Clients**: each installation builds its own agent, Windows desktop app and (optionally) Android app; the macOS app
  is built on a Mac with a one-line Terminal command from Admin → Settings → Apps and agent (one-time token: downloads
  the server's source, builds `Polder.pkg`, uploads it to the server and cleans up). Downloads are offered under
  Devices → Add device with size, version and SHA-256.
- **Push (Firebase)**: the Firebase fields can be filled in by importing `google-services.json` in Admin → Settings
  (read in the browser, nothing is uploaded).
- **Security**: encryption at rest with a master key that stays on the server, hardened units, sandboxed media tools,
  rate-limited login, `scripts/check-public.sh` before publishing.
- **License**: Apache 2.0 with Commons Clause (source-available). Third-party components and their licenses are listed
  in `THIRD_PARTY_NOTICES.txt` (generated with `scripts/third-party-notices/generate.py`); every client package carries
  the notices for its own components.
- Reserved, without function yet: the right `photos.share` (marked in the rights catalog).
