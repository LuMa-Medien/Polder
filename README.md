<h1><img src="web/favicon.svg" alt="" width="40" height="40" align="top"> Polder</h1>

Polder is a self-hosted home for your photos, files and backups – running on your own server, under your own domain.

**Status: v0.1 – early.** It runs in production for its authors, but installation and upgrade paths are new and
interfaces may still change. The user interface is available in English and German; the operations documentation under
`docs/` is German-only so far. Feedback and issues are welcome.

- **Photo backup** with an Android app (gallery look, automatic upload, free-up space, albums, 360° media)
- **Drive / files** in the browser, with a desktop sync client for Windows and macOS, sharing and upload links
- **Server and PC backups** with the Polder Agent and [restic](https://restic.net/) (files and databases, versioned,
  end-to-end encrypted with a backup password), browse and restore in the web UI
- **Server monitoring and dashboard** for your Linux servers with the Polder Agent: load, services, web and database
  activity, certificates, updates, availability, RAID/SMART and alerts; read-only display links for a wall monitor
  (see [Server monitoring](#server-monitoring))
- **Google Takeout import**: Google Photos, Google Drive and the other Takeout products move into Polder
  (`bin/polder import:takeout`, see [docs/BETRIEB.md](docs/BETRIEB.md), section 6)
- **The server protects itself**: PostgreSQL backups with pgBackRest, a configuration backup, a storage watchdog and
  a periodic health check with alerts to the administrators

Data is encrypted at rest with a master key that never leaves the server. Storage can be a local directory or a
network share (SMB/CIFS or SFTP, e.g. a Hetzner Storage Box) – separately for data and backups.

## Languages

Polder speaks English (default) and German. The instance default is the setting `DEFAULT_LOCALE` (`install.sh --locale=de|en`);
each account can choose its own language under *My account*; before sign-in the browser language is used. E-mails and
push messages go out in the recipient's language, API error messages follow the account or the `Accept-Language`
header. `install.sh`, `polder-update` and `bin/polder` take `--lang=de|en` (otherwise `LANG`). The documentation under
`docs/` keeps its own language.

## Modules

An installation does not have to offer everything. Choose any combination (at least one) during `install.sh`, in the
web setup, or later under **Administration → Modules**:

| Module | What it covers |
|---|---|
| `backup` | Device and server backups with the agent (restic), browse and restore |
| `dashboard` | Server and device load, operating details, display links |
| `photos` | Photo backup (Android) and gallery |
| `drive` | Files, desktop sync, sharing, workspaces |

"Devices" (pairing, device list) is the shared base and is active as soon as `backup` or `dashboard` is. Disabling a
module hides it and locks its API routes (`404 module_disabled`); its scheduled tasks and background jobs pause, the
agent and apps stop using it. **All data stays untouched** and is back when the module is re-enabled. There is
deliberately no "remove module and delete its data" function. Administrators also set the default start page; users may
pick their own if allowed.

## Server monitoring

The Polder Agent on a Linux server reports to the dashboard (module `dashboard`) – strictly read-only, it changes
nothing on the server. The **dashboard** shows a tile per server and device:

- CPU, RAM, load and the fullest local file system, systemd services, requests/s and share of 5xx answers, PHP-FPM,
  database connections and queries, TLS certificate expiry, pending updates and "reboot required"
- **Availability** from the agent's heartbeats: outages (more than 90 s without contact) with their cause (reboot, agent
  restart or network) and the availability per period
- **End of life** of the operating system and runtimes (PHP, PostgreSQL, MariaDB/MySQL, Node.js, Python) and the
  **expiry of the servers' domains** (RDAP)

The **operating details** of a server (visible to its owner only, never on displays, push or mail): certificates from
the active nginx/Apache/Plesk configuration and certbot, updates per package (security updates first), failed units,
HTTP 5xx and error logs of nginx, Apache and PHP-FPM from the last 24 hours (without client addresses), database load
(slow queries), processes with the most CPU or memory (also per PHP-FPM pool), installed software, services and listening
ports, HTTP statistics per site, RAID, SMART and kernel errors.

**Alerts** go to the administrators as push notifications (Firebase) and, if critical, by e-mail: degraded RAID, SMART
errors, overdue server backups, and Polder's own problems (storage unreachable or full, failed jobs, failed checks).
**Display links** show selected tiles read-only on a wall monitor, without signing in. Details: [docs/BETRIEB.md](docs/BETRIEB.md),
sections 9 and 15.

## Organizations, roles, rights and limits

Accounts have a **role** (templates: *Standard*, *Viewer*, *Administrator*, plus your own) with a tree of **hierarchical rights**
(`devices.view` › `devices.pair`, `dashboard.view` › `dashboard.ops` › `dashboard.ops.processes`, `admin.users` …) and **limits** (backup
servers and PCs, storage for backups, photos and files, display links, shares, retention, agent upload bandwidth). Rights and limits can be
overridden per account (allow / deny / inherit). **Organizations** group accounts; the role inside an organization (owner, admin, member,
viewer) decides what someone may do with the organization's devices. Everything is enforced on the server (one central policy, `403
permission_denied` / `409 limit_reached`); web, agent and apps merely hide what is not allowed. Changes are written to the audit log.
Existing installations keep working unchanged: the migration puts everyone in a default organization and gives normal accounts the
*Standard* role, which equals what normal accounts could always do. See `docs/API.md` ("Rechte, Rollen und Limits").

## Sign-in: password, Google, LDAP

Local accounts sign in with e-mail and password (Argon2id); Google sign-in is optional. **LDAP** (OpenLDAP, Active Directory, FreeIPA,
…) is optional too: username and password are checked against your directory, accounts are created on first sign-in or prepared by
an administrator, and LDAP groups can be mapped to roles, organizations or instance administrator. The server certificate is always
verified; local accounts keep working if the directory is down (emergency admin access). Configure it under **Administration → Settings**,
test the connection step by step before enabling it. Details: `docs/BETRIEB.md` (section "Anmeldung mit LDAP").

## Architecture

| Directory | Contents |
|---|---|
| `server/` | PHP API, background workers and CLI (`bin/polder`), PostgreSQL migrations |
| `web/` | Web UI (plain ES modules, no build step, served by nginx) |
| `android/` | Android app (Kotlin, Jetpack Compose) |
| `client/` | Polder Agent (Go): backups, file sync, restore, local API; `client/desktop/` desktop app (Wails) |
| `deploy/` | Installer (`install.sh`), systemd units, nginx, PHP-FPM, PostgreSQL, pgBackRest, watchdog, helper scripts |
| `docs/` | Concept, API, file formats, operations guide (German): [KONZEPT](docs/KONZEPT.md), [API](docs/API.md), [FORMATE](docs/FORMATE.md), [BETRIEB](docs/BETRIEB.md), [360° media](docs/KONZEPT-360.md), [agent's local API](docs/AGENT-LOCAL-API.md) |
| `scripts/` | Checks before publishing (`check-public.sh`) and the generator for the third-party notices |

nginx terminates TLS and serves the web UI, the API (`/api/v1/`), the agent installer (`/agent/`), client downloads
(`/downloads/`) and the restic REST endpoint (`/restic/`, proxied to rest-server). Workers process uploads, previews,
verification, scrubbing and device backups via a PostgreSQL job queue. Details: [docs/KONZEPT.md](docs/KONZEPT.md),
[docs/KONZEPT-DATEIEN-BACKUP.md](docs/KONZEPT-DATEIEN-BACKUP.md), [docs/API.md](docs/API.md), [docs/FORMATE.md](docs/FORMATE.md).

## Requirements

- Debian 13 (trixie); Debian 12 only with PHP ≥ 8.3 from a third-party repository (`PHP_VERSION=…`)
- PHP ≥ 8.3 with php-fpm and the `ldap` extension (Debian 13 ships 8.4; the installer uses `PHP_VERSION`, default 8.4, for pool, socket and unit), PostgreSQL (Debian 13: 17; `PG_VERSION=…` for others), nginx, Let's Encrypt (certbot)
- 2 vCPU and 4 GB RAM are enough for a family or a small team; a domain pointing to the server; ports 80/443 open
- Storage: a local directory (ideally a separate disk for backups) or an SMB/CIFS or SFTP share

## Installation

```sh
apt-get update && apt-get install -y git
git clone https://github.com/LuMa-Medien/polder.git /opt/polder
/opt/polder/deploy/install.sh all
```

The installer asks for the domain, an operator e-mail, database name/role, where data and backups go (local, SMB or
SFTP) and optionally SMTP, Google sign-in and Firebase push. It generates the master key, the backup passphrase and
a **setup key**. Open `https://<your-domain>/`, enter the setup key and create the first administrator.
Everything else is configured in the web UI under **Administration → Settings** – for Firebase push, the
`google-services.json` from the Firebase console can be imported there (read in the browser, nothing is uploaded).
Non-interactive use, every step and option: `install.sh help` and [docs/BETRIEB.md](docs/BETRIEB.md).

Back up the master key (`/etc/polder/keys/kek-1`) offline – without it the data cannot be decrypted.

## Update

```sh
polder-update
```

Stops workers, pulls the Git checkout, runs `composer install` and database migrations, reloads PHP-FPM, restarts the
workers and rebuilds the clients if their sources changed (can be switched off under **Administration → Settings →
Apps and agent**; then run `polder-build-clients` yourself). Check afterwards with `polder-healthcheck`.

`polder-update` does not rewrite system configuration (nginx, PHP-FPM pool, systemd units). When the release notes
mention such a change, apply it once with `/opt/polder/deploy/install.sh app` (PHP) or `… services` (systemd units).

The server checks GitHub once a day for a newer release (setting **Updates**, can be switched off or pointed to another
address). Administrators then see a hint with the version, the release notes and the update command, and get one
notification per new version. Nothing is updated automatically.

## Clients

Each installation builds its own clients and offers them under **Devices → Add device** with SHA-256 checksums.
What is built is chosen under **Administration → Settings → Apps and agent**; building runs after `polder-update` or by
hand with `polder-build-clients` (as root, low priority, only when sources changed):

| Client | Built on | Setup |
|---|---|---|
| **Polder Agent** for Linux, Windows and macOS (CLI) | the server | Go (`install.sh clients`). Linux servers: `curl -fsSL https://<your-domain>/agent/install.sh \| sudo bash` |
| **Desktop app for Windows** (`Polder-Setup.exe`, Wails + NSIS) | the server | `install.sh clients` |
| **Android app** (APK, signed with the installation's own key) | the server | `install.sh clients android` (JDK, Android SDK, 2–4 GB). Back up `/etc/polder/android/` offline – without the key, later versions cannot be installed as an update |
| **Desktop app for macOS** (`Polder.pkg`, universal) | a Mac | **Administration → Settings → Apps and agent** shows a one-line command for the Terminal: it downloads this server's source, builds the package, uploads it here and cleans up again (one-time token, valid for 2 hours; needs the Xcode command line tools) |

The packages are unsigned: Windows SmartScreen warns, and on macOS the downloaded package is opened with right-click →
*Open*. Every package contains the notices for its third-party components (the Windows and macOS packages also Polder's
license); **Add device** links them as well.

No client contains a built-in server, Google client ID or Firebase project: apps ask for the server address and fetch
everything else from `GET /api/v1/auth/config`.

## Security

- Originals, previews and metadata are encrypted (XChaCha20-Poly1305) with per-file keys wrapped by a master key that
  stays on the server; network storage only ever sees ciphertext under random names.
- Device backups are encrypted by restic with a backup password; the server stores it wrapped by the master key.
- Accounts with password (Argon2id) or Google; rate-limited login; self-registration with admin approval by default.
  One-time setup key (stored hashed) for the first setup; admin settings with secrets encrypted at rest and audited.
- Hardened systemd units, separate system users for PHP-FPM and workers, media tools sandboxed with bubblewrap,
  nftables, SSH key-only, fail2ban, unattended upgrades. On servers the agent only reads (database dumps are taken
  read-only; restores go to a separate target directory unless explicitly requested).
- `scripts/check-public.sh` checks the repository for secrets and instance-specific data before publishing.

Please report vulnerabilities privately (see [SECURITY.md](SECURITY.md)) instead of opening a public issue.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## License

Apache 2.0 with Commons Clause (source-available, not OSI open source): free to use and modify, also commercially in-house; selling it or offering it as a paid service is not permitted.

Polder includes third-party components under their own licenses (MIT, BSD, Apache 2.0, ISC, MPL 2.0 and others, plus Google's Android SDK License for Google Play services in the Android app); see [THIRD_PARTY_NOTICES.txt](THIRD_PARTY_NOTICES.txt). The Commons Clause applies only to Polder's own code, not to these components.
