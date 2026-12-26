#!/usr/bin/env bash
# Polder – Installation auf einem eigenen Server (Debian 13 „trixie“; Debian 12 mit PHP ≥ 8.3 aus Fremdquelle)
#
# Aufruf als root, am besten aus dem Git-Checkout:
#   git clone https://github.com/LuMa-Medien/polder.git /opt/polder
#   /opt/polder/deploy/install.sh all
#
# „all“ fragt zuerst alles Nötige ab (Domain, Betreiber-Mail, Datenbank, Speicher für Daten und Backups,
# optional SMTP, Google-Anmeldung, Firebase) und erzeugt Hauptschlüssel, Backup-Passphrase und den
# Einrichtungs-Key für die Weboberfläche. Die Antworten stehen in /etc/polder/install.conf (0600 root) und sind
# bei einem erneuten Lauf vorbelegt. Auf einem Server mit vorhandener Installation (Übernahme) erkennt das
# Skript Datenbank, Speicher und Schlüssel, verwendet sie weiter und löscht bzw. überschreibt nichts.
#
# Schritte (einzeln wiederholbar, alle idempotent):
#   configure  Antworten abfragen bzw. aktualisieren (install.conf)
#   packages   Pakete installieren
#   users      Systembenutzer, Verzeichnisse, Konfiguration (polder.env)
#   storage    Speicher: lokale Verzeichnisse und/oder Netzwerkspeicher (SMB/CIFS bzw. SFTP über rclone) mit
#              Daten-, Verifikations- und Backup-Mount, Marker
#   postgres   PostgreSQL: Rolle/Datenbank, Peer-Authentifizierung für polder und polder-api (ohne Passwort)
#   app        Code, composer, PHP-FPM/CLI-Konfiguration, Hauptschlüssel, Migrationen
#   nginx      nginx-Konfiguration (zunächst nur HTTP für ACME) inkl. Web-Oberfläche
#   tls        Let's-Encrypt-Zertifikat holen, volle nginx-Konfiguration aktivieren
#   services   systemd-Units (Watchdog, Worker, Scheduler, Alarm), Hilfsskripte, rest-server (Geräte-Backups)
#   hardening  nftables, SSH, fail2ban, unattended-upgrades, logrotate, Zeitzone
#   backup     pgBackRest, Konfigurations-Backup, Timer
#   keys       Hauptschlüssel prüfen/erzeugen; "keys unlock|lock" für die Schlüsselrotation
#   agent      Agent und Apps auf diesem Server bauen (polder-build-clients)
#   clients [android]  Werkzeuge für die Client-Builds (NSIS; mit android: JDK, Android-SDK, Signaturschlüssel)
#   modules [liste]  aktive Module setzen (z. B. modules backup,photos) bzw. die gespeicherte Auswahl anwenden
#   setup-key  Einrichtungs-Key für die Web-Einrichtung neu erzeugen und anzeigen
#   checklist  Liste der manuellen Restaufgaben anzeigen
#   storage-migrate [sftp|smb]  Netzwerkspeicher im laufenden Betrieb von SMB auf SFTP (rclone) umstellen bzw. zurück
#   import-mount  optionaler rclone-Mount für einen Import-Zugang unter /mnt/import (Google Takeout)
#   rclone     nur rclone installieren bzw. aktualisieren (RCLONE_VERSION)
#
# Optionen (statt Abfrage, für nicht interaktive Installationen):
#   --domain=polder.example.org --email=admin@example.org --db-name=polder --db-user=polder
#   --data=local:/srv/polder/data | --data=smb | --data=sftp
#   --backup=local:/srv/polder/backup | --backup=smb | --backup=sftp
#   --modules=backup,dashboard,photos,drive (aktive Module, mindestens eines; Standard alle, bei Übernahme die mit Daten)
#   --android (Android-App auf dem Server bauen)   --yes (Rückfragen mit „ja“, Standardwerte übernehmen)
#   --lang=de|en (Sprache der Fragen und Ausgaben; sonst POLDER_LANG bzw. LANG/LC_ALL, Standard en)
#   --locale=de|en (Standardsprache der Instanz, Variable DEFAULT_LOCALE; Standard en, bei Übernahme de)
#
# Variablen (Umgebung, gleiche Bedeutung wie die Fragen):
#   DOMAIN, ADMIN_EMAIL, DB_NAME, DB_USER, STORAGE_MODE (local|smb|sftp), DATA_DIR, BACKUP_MODE, BACKUP_DIR,
#   MODULES (kommagetrennt aus backup, dashboard, photos, drive; später Verwaltung → Module), SMTP_DSN, MAIL_FROM, GOOGLE_WEB_CLIENT_ID, GOOGLE_ANDROID_CLIENT_IDS, FCM_PROJECT_ID, FCM_SENDER_ID,
#   FCM_ANDROID_APP_ID, FCM_ANDROID_API_KEY, FCM_SERVICE_ACCOUNT (Pfad zur JSON-Datei), BUILD_ANDROID=1
#   Netzwerkspeicher: STORAGEBOX_HOST, STORAGEBOX_USER, STORAGEBOX_PASSWORD (nur Buchstaben/Ziffern empfohlen),
#     STORAGEBOX_SHARE (SMB-Freigabe, Standard wie der Benutzer), STORAGEBOX_BACKUP_USER/_PASSWORD/_HOST (eigener
#     Zugang für Backups; ohne ihn liegen Daten in polder/ und Backups in backup/ desselben Zugangs),
#     STORAGEBOX_DATA_SUBDIR, STORAGEBOX_BACKUP_SUBDIR, STORAGEBOX_HOSTKEY_SHA256 (erwartete SSH-Host-Keys)
#   POLDER_ASSUME_YES=1  Rückfragen ohne Terminal mit „ja“ beantworten
#   RCLONE_VERSION, RCLONE_GOTOOLCHAIN=auto   rclone-Version (go install)
#   IMPORT_HOST / IMPORT_USER / IMPORT_PASSWORD / IMPORT_PATH / IMPORT_MOUNT_POINT   für import-mount
#   POLDER_SWAP_MB       Größe der Swap-Datei in MB (Standard 2048, 0 = keine)
#   POLDER_ALLOW_NEW_KEY=1 erlaubt, einen neuen Hauptschlüssel zu erzeugen, obwohl schon Daten existieren
#   POLDER_REPO_URL, POLDER_BRANCH   Git-Quelle, falls /opt/polder noch nicht existiert
#   BACKUP_AGE_RECIPIENT age-Public-Key (age1…) für das Konfigurations-Backup
#   PG_VERSION, PHP_VERSION, CERTBOT_STAGING=1 (Testzertifikat)
set -euo pipefail

SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
DEPLOY_DIR=$SCRIPT_DIR
# Gemeinsame Storage-Box-Funktionen (lsb_*): Mount-Zustand, SSH-Schlüssel, rclone-Konfiguration
# shellcheck source=lib/polder-storage.sh
. "$DEPLOY_DIR/lib/polder-storage.sh"
# shellcheck source=lib/polder-php.sh
. "$DEPLOY_DIR/lib/polder-php.sh"
# Zweisprachige Ausgaben (msg KEY …): --lang=de|en, POLDER_LANG, sonst LANG; Standard en
# shellcheck source=lib/polder-i18n.sh
. "$DEPLOY_DIR/lib/polder-i18n.sh"
. "$DEPLOY_DIR/lib/polder-fs.sh"
polder_lang_from_args "$@"
# Abfrage der Installationsantworten (install.conf), lokaler Speicher
# shellcheck source=lib/polder-configure.sh
. "$DEPLOY_DIR/lib/polder-configure.sh"
APP_DIR=/opt/polder
SERVER_DIR=$APP_DIR/server
# Domain und Betreiber-Adresse: Abfrage im Schritt configure (install.conf), Umgebung bzw. Optionen haben Vorrang
DOMAIN=${DOMAIN:-}
ACME_EMAIL=${ACME_EMAIL:-}
# Vorhandenes Cluster weiterverwenden (höchste Version unter /etc/postgresql/*/main), sonst 17 (Debian 13)
PG_VERSION=${PG_VERSION:-$(find /etc/postgresql -mindepth 2 -maxdepth 2 -name main -type d 2>/dev/null \
    | sed -nE 's#^/etc/postgresql/([0-9]+)/main$#\1#p' | sort -n | tail -n 1)}
PG_VERSION=${PG_VERSION:-17}
PHP_VERSION=$(polder_php_version)   # Umgebung > vorhandener Pool > 8.4
ENV_FILE=/etc/polder/polder.env
KEY_DIR=/etc/polder/keys
CRED_FILE=/etc/polder/storagebox.cred
MOUNT_POINT=/mnt/storagebox
# Zweiter Mount nur für Backups (Besitzer postgres); Unit-Namen sind systemd-escaped
BACKUP_MOUNT_POINT=/mnt/storagebox-backup
BACKUP_MOUNT_UNIT='mnt-storagebox\x2dbackup.mount'
BACKUP_AUTOMOUNT_UNIT='mnt-storagebox\x2dbackup.automount'
# Im Repository liegen die Units unter Windows-tauglichen Namen (ohne Backslash); installiert werden
# sie unter dem echten, von systemd erwarteten Namen (systemd-escape -p --suffix=mount <Pfad>).
BACKUP_MOUNT_SRC=mnt-storagebox-backup.mount
BACKUP_AUTOMOUNT_SRC=mnt-storagebox-backup.automount
VERIFY_MOUNT_SRC=mnt-storagebox-verify.mount
VERIFY_AUTOMOUNT_SRC=mnt-storagebox-verify.automount
BACKUP_MARKER=$BACKUP_MOUNT_POINT/.polder-backup-marker
BACKUP_CRED_FILE=/etc/polder/storagebox-backup.cred
# Dritter Mount: dieselben Daten wie /mnt/storagebox, aber nur lesbar und ohne Cache
VERIFY_MOUNT_POINT=/mnt/storagebox-verify
VERIFY_MOUNT_UNIT='mnt-storagebox\x2dverify.mount'
VERIFY_AUTOMOUNT_UNIT='mnt-storagebox\x2dverify.automount'
WORKERS=(storage media packs maintenance import backup)
# rest-server für die Geräte-Backups (restic): wird aus dem Quelltext gebaut (go install prüft die
# Prüfsummen über sum.golang.org). Neueste stabile Version: https://proxy.golang.org/github.com/restic/rest-server/@v/list
REST_SERVER_VERSION=v0.14.0
REST_SERVER_BIN=/usr/local/bin/rest-server
# rclone für die SFTP-Mounts: aus dem Quelltext gebaut (go install, Prüfsummen über sum.golang.org), weil Debian 13
# nur 1.60 hat (ohne --sftp-connections/--direct-io). v1.72.1 ist die neueste Version, die mit Go 1.24 aus Debian 13
# baut (ab 1.73 Go ≥ 1.25: RCLONE_GOTOOLCHAIN=auto). Liste: https://proxy.golang.org/github.com/rclone/rclone/@v/list
RCLONE_VERSION=${RCLONE_VERSION:-v1.72.1}
SPOOL_DIRS=(uploads objects previews packs tmp)

PACKAGES=(
    nginx
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-pgsql" "php${PHP_VERSION}-curl"
    "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml" "php${PHP_VERSION}-zip" "php${PHP_VERSION}-intl"
    "php${PHP_VERSION}-opcache" "php${PHP_VERSION}-ldap"
    composer postgresql pgbackrest cifs-utils
    # Storage Box per SFTP: FUSE (fusermount3) für rclone mount, ssh/sftp/ssh-keyscan für die Einrichtung
    fuse3 openssh-client
    libvips-tools ffmpeg libimage-exiftool-perl libraw-bin
    certbot
    nftables fail2ban python3-systemd unattended-upgrades age git
    # Hilfsprogramme für Betrieb und Skripte
    sudo acl jq openssl curl ca-certificates unzip qrencode logrotate iproute2 openssh-server
    # Isolation für Medienwerkzeuge (MEDIA_TOOL_SANDBOX=bwrap)
    bubblewrap
    # Takeout-Import: übrige Google-Produkte als .tar.xz packen
    xz-utils
    # Geräte-Backups: restic (Server-Jobs, Web-Wiederherstellung), Go zum Bauen des rest-servers
    restic golang-go
)

# ---------------------------------------------------------------------------
# Hilfsfunktionen
# ---------------------------------------------------------------------------
if [[ -t 1 ]]; then
    C_RED=$'\e[31m'; C_GRN=$'\e[32m'; C_YEL=$'\e[33m'; C_BLU=$'\e[1;36m'; C_OFF=$'\e[0m'
else
    C_RED=''; C_GRN=''; C_YEL=''; C_BLU=''; C_OFF=''
fi
info() { printf '%s[ ok ]%s %s\n' "$C_GRN" "$C_OFF" "$*"; }
step() { printf '\n%s==> %s%s\n' "$C_BLU" "$*" "$C_OFF"; }
warn() { printf '%s[%s]%s %s\n' "$C_YEL" "$(msg warn_label)" "$C_OFF" "$*" >&2; }
die()  { printf '%s[%s]%s %s\n' "$C_RED" "$(msg err_label)" "$C_OFF" "$*" >&2; exit 1; }

# Große, auffällige Hinweisbox (Zeilen als Argumente)
banner() {
    local line
    printf '\n%s############################################################################%s\n' "$C_RED" "$C_OFF"
    for line in "$@"; do
        printf '%s#%s %s\n' "$C_RED" "$C_OFF" "$line"
    done
    printf '%s############################################################################%s\n\n' "$C_RED" "$C_OFF"
}

CHANGED=0   # wird von install_file/render_file gesetzt: 1 = Zieldatei neu oder geändert

# install_file QUELLE ZIEL MODUS [BESITZER:GRUPPE]  – kopiert nur bei Unterschied
install_file() {
    local src=$1 dst=$2 mode=$3 owner=${4:-root:root} tmp
    mkdir -p "$(dirname "$dst")"
    CHANGED=0
    if [[ ! -f $dst ]] || ! cmp -s "$src" "$dst"; then
        tmp="$dst.new.$$"
        install -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$src" "$tmp"
        mv -f "$tmp" "$dst"
        CHANGED=1
    else
        chmod "$mode" "$dst"
        chown "$owner" "$dst"
    fi
}

# render_file QUELLE ZIEL MODUS BESITZER SED-AUSDRUCK  – wie install_file, aber mit sed-Ersetzung
render_file() {
    local src=$1 dst=$2 mode=$3 owner=$4 expr=$5 tmp
    tmp=$(mktemp)
    sed -e "$expr" "$src" > "$tmp"
    install_file "$tmp" "$dst" "$mode" "$owner"
    rm -f "$tmp"
}

# ensure_dir PFAD MODUS BESITZER:GRUPPE
# Verzeichnisse von polder über polder_dir (polder-fs.sh): in Bereichen, die polder beschreiben kann, folgt root dort
# keinem Pfad. Andere Besitzer in solchen Bereichen: Abbruch statt einem womöglich getauschten Pfad folgen.
ensure_dir() {
    if [[ $3 == polder:polder ]]; then
        polder_dir "$1" "$2" || die "$(msg inst_unsafe_path "$1")"
        return
    fi
    polder_controls "$1" && die "$(msg inst_unsafe_path "$1")"
    mkdir -p "$1"
    chown "$3" "$1"
    chmod "$2" "$1"
}

# Wert aus der Dotenv-Datei (ohne sie zu sourcen)
env_get() {
    local key=$1 default=${2:-} line val
    line=$(grep -E "^${key}=" "$ENV_FILE" 2>/dev/null | tail -n 1 || true)
    if [[ -z $line ]]; then
        printf '%s' "$default"
        return
    fi
    val=${line#*=}; val=${val%\"}; val=${val#\"}; val=${val%\'}; val=${val#\'}
    printf '%s' "${val:-$default}"
}

pkg_installed() {
    [[ $(dpkg-query -W -f='${db:Status-Status}' "$1" 2>/dev/null || true) == installed ]]
}

as_pg()   { (cd / && runuser -u postgres -- "$@"); }
as_polder() { (cd "$SERVER_DIR" && runuser -u polder -- "$@"); }

# ask VARIABLE "Frage" [secret]  – nimmt vorhandene Variable, sonst fragt (nur mit Terminal)
ask() {
    local var=$1 prompt=$2 secret=${3:-} val
    if [[ -n ${!var:-} ]]; then
        return
    fi
    [[ -t 0 ]] || die "$(msg var_missing_no_tty "$var")"
    if [[ $secret == secret ]]; then
        read -r -s -p "$prompt: " val; printf '\n'
    else
        read -r -p "$prompt: " val
    fi
    [[ -n $val ]] || die "$(msg input_missing "$var")"
    printf -v "$var" '%s' "$val"
}

# Befehl mit niedriger Priorität und eigener Speichergrenze (Go-Builds neben dem laufenden Betrieb)
lowprio() {
    if [[ -d /run/systemd/system ]] && command -v systemd-run >/dev/null 2>&1; then
        systemd-run --scope --quiet --collect -p MemoryHigh=1200M -p MemoryMax=2500M -p CPUWeight=20 -p IOWeight=20 \
            -- nice -n 10 "$@"
    else
        nice -n 10 "$@"
    fi
}

wait_for() { # wait_for SEKUNDEN BEFEHL…
    local n=$1; shift
    local i
    for ((i = 0; i < n; i++)); do
        if "$@" >/dev/null 2>&1; then return 0; fi
        sleep 1
    done
    return 1
}

# ---------------------------------------------------------------------------
# Schritt: packages
# ---------------------------------------------------------------------------
step_packages() {
    step "Pakete installieren"
    export DEBIAN_FRONTEND=noninteractive
    apt-get update
    # --no-upgrade: schon installierte Pakete (PostgreSQL, PHP, nginx …) bleiben auf ihrem Stand – auf einem
    # laufenden Server würde ein Upgrade sie mitten im Betrieb neu starten. Sicherheitsupdates kommen
    # über unattended-upgrades, größere Upgrades bewusst mit apt upgrade.
    apt-get install -y --no-upgrade "${PACKAGES[@]}"
    info "Pakete installiert"
}

# ---------------------------------------------------------------------------
# Schritt: users
# ---------------------------------------------------------------------------
step_users() {
    step "$(msg inst_users_1)"
    getent group polder >/dev/null || groupadd --system polder
    if ! id polder >/dev/null 2>&1; then
        useradd --system --gid polder --home-dir /var/lib/polder --no-create-home \
            --shell /usr/sbin/nologin --comment "Polder Worker/CLI" polder
    fi
    if ! id polder-api >/dev/null 2>&1; then
        useradd --system --user-group --home-dir /nonexistent --no-create-home \
            --shell /usr/sbin/nologin --comment "Polder PHP-FPM" polder-api
    fi
    usermod -aG polder polder-api

    # Eigene Gruppe für den Hauptschlüssel: nur polder und polder-api sind Mitglied
    getent group polder-keys >/dev/null || groupadd --system polder-keys
    usermod -aG polder-keys polder
    usermod -aG polder-keys polder-api

    # Der Benutzer postgres gehört NICHT zur Gruppe polder (sonst Zugriff auf /etc/polder).
    # pgBackRest schreibt über einen eigenen Mount, der postgres gehört (Schritt storagebox).
    # Migration älterer Installationen: Mitgliedschaft entfernen.
    if id -nG postgres 2>/dev/null | tr ' ' '\n' | grep -qx polder; then
        gpasswd -d postgres polder
        warn "postgres aus der Gruppe polder entfernt – PostgreSQL neu starten, damit das wirkt"
        systemctl try-restart "postgresql@$PG_VERSION-main" 2>/dev/null || true
    fi
    warn "$(msg inst_users_2)"

    ensure_dir /etc/polder 0750 root:polder
    # Weitere Storage Boxen des Speicherpools (polder-storage-add): je Box eine box<N>.conf
    ensure_dir /etc/polder/storageboxes.d 0750 root:polder
    ensure_dir "$KEY_DIR" 0750 root:polder-keys
    keys_fix_perms
    ensure_dir /var/lib/polder 2770 polder:polder
    ensure_dir /var/lib/polder/spool 2770 polder:polder
    local d
    for d in "${SPOOL_DIRS[@]}"; do
        ensure_dir "/var/lib/polder/spool/$d" 2770 polder:polder
    done
    ensure_dir /var/log/polder 2770 polder:polder
    ensure_dir /var/cache/polder 2770 polder:polder
    # restic-Cache der Geräte-Backups (Worker backup und PHP-FPM teilen ihn über die Gruppe polder)
    ensure_dir /var/cache/polder/restic 2770 polder:polder
    # PHP legt error_log mit 0644 an; mit 0664 kann logrotate (läuft als polder) die Datei von polder-api kürzen
    # /var/log/polder gehört polder: Datei als polder-api anlegen (Gruppe polder über setgid), nicht als root
    if [[ ! -e /var/log/polder/php-error.log && ! -L /var/log/polder/php-error.log ]]; then
        runuser -u polder-api -- install -m 0664 /dev/null /var/log/polder/php-error.log
    fi

    # Standard-ACL: neue Dateien in diesen Verzeichnissen sind immer für die Gruppe polder
    # les- und schreibbar (egal welche umask der Ersteller hat: polder oder polder-api).
    for d in /var/lib/polder /var/log/polder /var/cache/polder; do
        setfacl -R -P -d -m u::rwx,g::rwx,o::- "$d"   # -P: keinen Symlinks folgen
    done

    if [[ ! -f $ENV_FILE ]]; then
        install -m 0640 -o root -g polder "$DEPLOY_DIR/config/polder.env.example" "$ENV_FILE"
        info "$(msg inst_users_3 "$ENV_FILE")"
    else
        chown root:polder "$ENV_FILE"
        chmod 0640 "$ENV_FILE"
        info "$(msg inst_users_4 "$ENV_FILE")"
    fi
    apply_configuration
    # FCM-Dienstkonto: per scp nach /root hochgeladene Datei übernehmen
    if [[ -f /root/fcm-service-account.json && ! -f /etc/polder/fcm-service-account.json ]]; then
        install -m 0640 -o root -g polder /root/fcm-service-account.json /etc/polder/fcm-service-account.json
        shred -u /root/fcm-service-account.json
        info "$(msg inst_users_5)"
        env_set FCM_SERVICE_ACCOUNT_FILE /etc/polder/fcm-service-account.json keep
    fi
    info "$(msg inst_users_6)"
}

# ---------------------------------------------------------------------------
# Schritt: storagebox
# ---------------------------------------------------------------------------
# Einen Mount auslösen und warten, bis er da ist; prüft SMB-Version und seal.
# trigger_mount NAME MOUNTPUNKT MOUNT-UNIT
trigger_mount() {
    local name=$1 mp=$2 unit=$3 opts
    timeout 60 ls "$mp" >/dev/null 2>&1 || true
    if ! wait_for 40 findmnt -n -t cifs "$mp"; then
        journalctl -u "$unit" -n 20 --no-pager || true
        die "$(msg inst_trigger_mount_1 "$name")"
    fi
    opts=$(findmnt -n -t cifs -o OPTIONS "$mp" | head -n 1)
    [[ $opts == *seal* ]] || warn "$(msg inst_trigger_mount_2 "$name")"
    [[ $opts == *vers=3.1.1* ]] || warn "$(msg inst_trigger_mount_3 "$name")"
    info "$name eingebunden: $(findmnt -n -t cifs -o SOURCE "$mp" | head -n 1)"
}

# Mountpunkt unbeschreibbar machen, solange nichts eingebunden ist. Fällt die Box aus,
# kann so nichts versehentlich auf die lokale Platte geschrieben werden.
prepare_mountpoint() {
    mkdir -p "$1"
    if ! findmnt -n "$1" >/dev/null 2>&1; then
        chattr +i "$1" 2>/dev/null || warn "$(msg inst_prepare_mountpoint_1 "$1")"
    fi
}

# Wurzel einer Freigabe vorübergehend einbinden, Unterordner anlegen, wieder aushängen.
# mount_share_root QUELLE CRED [ORDNER…]
mount_share_root() {
    local src=$1 cred=$2 d tmpd
    shift 2
    (($# > 0)) || return 0
    tmpd=$(mktemp -d /run/polder-share.XXXXXX)
    if ! mount -t cifs "$src" "$tmpd" -o "vers=3.1.1,seal,credentials=$cred,iocharset=utf8,nobrl,nosuid,nodev,noexec"; then
        rmdir "$tmpd"
        die "$(msg inst_mount_share_root_1 "$src")"
    fi
    for d in "$@"; do
        mkdir -p "$tmpd/$d"
    done
    umount "$tmpd"
    rmdir "$tmpd"
}

# Zugangsdatei schreiben: write_cred DATEI BENUTZER PASSWORT
write_cred() {
    local tmp
    tmp=$(mktemp)
    printf 'username=%s\npassword=%s\n' "$2" "$3" > "$tmp"
    install_file "$tmp" "$1" 0600 root:root
    rm -f "$tmp"
    info "Zugangsdaten gespeichert: $1 (0600 root)"
}

# Passwort-Prüfung: Hetzner-Sub-Account-Passwörter nur alphanumerisch (Sonderzeichen machen Ärger in
# der Zugangsdatei und in Mount-Optionen).
check_box_password() {
    local who=$1 pw=$2
    [[ -z $pw ]] && return 0
    if [[ ! $pw =~ ^[A-Za-z0-9]+$ ]]; then
        warn "$(msg inst_check_box_password_1 "$who")"
    fi
}

# Aufbau (Standard, "getrennte Sub-Accounts"):
#   Daten-Sub-Account   STORAGEBOX_HOST/USER/PASSWORD, Basisverzeichnis polder  → /mnt/storagebox (+ -verify)
#   Backup-Sub-Account  STORAGEBOX_BACKUP_USER/PASSWORD (Host: gleich), Basisverzeichnis backup → /mnt/storagebox-backup
#   Die Freigabe heißt wie der Sub-Account; ihre Wurzel ist das jeweilige Basisverzeichnis.
# Alternative ("ein Account"): Ohne STORAGEBOX_BACKUP_USER liegen Daten in polder/ und Backups in backup/
#   derselben Freigabe (Unterordner werden einmalig über einen kurzzeitigen Mount der Wurzel angelegt).
#   Unterordner lassen sich mit STORAGEBOX_DATA_SUBDIR / STORAGEBOX_BACKUP_SUBDIR auch selbst vorgeben.
# Schritt storage: lokale Verzeichnisse und/oder Netzwerkspeicher je nach Antworten (configure)
step_storage() {
    storage_local
    if ((!WANT_DATA_MOUNT && !WANT_BACKUP_MOUNT)); then
        info "$(msg inst_storage_1)"
        return 0
    fi
    STORAGEBOX_TRANSPORT=${STORAGEBOX_TRANSPORT:-$NETWORK_MODE}
    step_storagebox
}

step_storagebox() {
    if [[ $(storage_transport) == smb ]]; then
        lsb_is_sftp data && die "$(msg inst_storagebox_1 "$0")"
        storagebox_smb
    else
        sftp_prepare
        sftp_assert_no_smb
        sftp_activate
    fi
}

storagebox_smb() {
    step "$(msg inst_storagebox_smb_1)"
    local unit=/etc/systemd/system/mnt-storagebox.mount
    local bunit=/etc/systemd/system/$BACKUP_MOUNT_UNIT
    id polder >/dev/null 2>&1 || die "$(msg inst_storagebox_smb_2)"
    pkg_installed cifs-utils || die "$(msg inst_storagebox_smb_3)"

    local split=0 data_sub share w rest
    [[ -n ${STORAGEBOX_BACKUP_USER:-} ]] && split=1
    grep -qs "storagebox-backup.cred" "$bunit" && split=1

    # Bereits eingerichtet und keine neuen Werte übergeben? Dann Bestehendes weiterverwenden.
    if [[ -z ${STORAGEBOX_HOST:-} && -z ${STORAGEBOX_USER:-} && -f $unit && -f $CRED_FILE ]]; then
        w=$(sed -n 's|^What=//||p' "$unit")
        STORAGEBOX_HOST=${w%%/*}
        rest=${w#*/}
        share=${rest%%/*}
        data_sub=""
        [[ $rest == */* ]] && data_sub=${rest#*/}
        STORAGEBOX_USER=$share
        info "$(msg inst_storagebox_smb_4 "$STORAGEBOX_USER" "$STORAGEBOX_HOST")"
    else
        ask STORAGEBOX_HOST "Storage-Box-Host (z. B. u000000.your-storagebox.de)"
        ask STORAGEBOX_USER "Daten-Sub-Account (z. B. u000000-sub1)"
        # Passwort nur erfragen, wenn die Zugangsdatei fehlt oder zu einem anderen Benutzer gehört
        if [[ -z ${STORAGEBOX_PASSWORD:-} ]] && ! grep -qx "username=$STORAGEBOX_USER" "$CRED_FILE" 2>/dev/null; then
            ask STORAGEBOX_PASSWORD "Passwort des Daten-Sub-Accounts" secret
        fi
        share=${STORAGEBOX_SHARE:-}
        if [[ -z $share ]]; then
            if [[ $STORAGEBOX_USER == *-sub* ]]; then share=$STORAGEBOX_USER; else share=backup; fi
        fi
        if ((split)); then data_sub=""; else data_sub="polder"; fi
        data_sub=${STORAGEBOX_DATA_SUBDIR-$data_sub}
        # Bestehende Einrichtung mit demselben Zugang: deren Unterordner beibehalten (sonst neuer, leerer Ordner)
        if [[ -z ${STORAGEBOX_DATA_SUBDIR+x} && -f $unit ]]; then
            w=$(sed -n 's|^What=//||p' "$unit")
            rest=${w#*/}
            if [[ ${w%%/*} == "$STORAGEBOX_HOST" && ${rest%%/*} == "$share" ]]; then
                data_sub=""
                [[ $rest == */* ]] && data_sub=${rest#*/}
            fi
        fi
    fi
    if [[ $STORAGEBOX_HOST != *.your-storagebox.de ]]; then
        :   # allgemeiner SMB-Server: keine Prüfung der Kontonamen
    elif [[ ! $STORAGEBOX_USER =~ ^u[0-9]+(-sub[0-9]+)?$ ]]; then
        warn "$(msg inst_storagebox_smb_5 "$STORAGEBOX_USER")"
    elif [[ $STORAGEBOX_USER != *-sub* ]]; then
        warn "$(msg inst_storagebox_smb_6 "$STORAGEBOX_USER")"
    fi
    check_box_password "den Daten-Sub-Account" "${STORAGEBOX_PASSWORD:-}"
    if [[ -n ${STORAGEBOX_PASSWORD:-} ]]; then
        write_cred "$CRED_FILE" "$STORAGEBOX_USER" "$STORAGEBOX_PASSWORD"
    fi
    [[ -f $CRED_FILE ]] || die "$(msg inst_storagebox_smb_7 "$CRED_FILE")"

    # Backup-Mount: Standard ist ein eigener Sub-Account (Basisverzeichnis backup, Host wie die Daten).
    # Ohne STORAGEBOX_BACKUP_USER: Unterverzeichnis backup/ der Daten-Freigabe (Alternative "ein Account").
    local b_what="//${STORAGEBOX_HOST}/${share}/backup" b_cred=$CRED_FILE b_root="" b_sub=${STORAGEBOX_BACKUP_SUBDIR-}
    if [[ -n ${STORAGEBOX_BACKUP_USER:-} ]]; then
        local b_host=${STORAGEBOX_BACKUP_HOST:-$STORAGEBOX_HOST}
        if [[ -z ${STORAGEBOX_BACKUP_PASSWORD:-} ]] && ! grep -qx "username=$STORAGEBOX_BACKUP_USER" "$BACKUP_CRED_FILE" 2>/dev/null; then
            ask STORAGEBOX_BACKUP_PASSWORD "Passwort des Backup-Sub-Accounts" secret
        fi
        check_box_password "den Backup-Sub-Account" "${STORAGEBOX_BACKUP_PASSWORD:-}"
        if [[ -n ${STORAGEBOX_BACKUP_PASSWORD:-} ]]; then
            write_cred "$BACKUP_CRED_FILE" "$STORAGEBOX_BACKUP_USER" "$STORAGEBOX_BACKUP_PASSWORD"
        fi
        b_root="//${b_host}/${STORAGEBOX_BACKUP_USER}"
        if [[ -z ${STORAGEBOX_BACKUP_SUBDIR+x} && -f $bunit ]]; then
            local b_old
            b_old=$(sed -n 's|^What=||p' "$bunit")
            [[ $b_old == "$b_root"/* ]] && b_sub=${b_old#"$b_root"/}
        fi
        b_what="$b_root${b_sub:+/$b_sub}"
        b_cred=$BACKUP_CRED_FILE
    elif grep -qs "storagebox-backup.cred" "$bunit"; then
        b_what=$(sed -n 's|^What=||p' "$bunit")
        b_cred=$BACKUP_CRED_FILE
        info "Eigener Backup-Sub-Account bleibt bestehen ($b_what)"
    fi
    [[ -f $b_cred ]] || die "$(msg inst_storagebox_smb_8 "$b_cred")"

    # Konfiguration auf neue Pfade prüfen (Umstellung älterer Installationen, siehe BETRIEB.md)
    if [[ -f $ENV_FILE ]] && ((WANT_DATA_MOUNT)); then
        [[ $(env_get STORAGE_DIR) == "$MOUNT_POINT" && $(env_get STORAGE_MARKER) == "$MOUNT_POINT/.polder-mount-marker" ]] \
            || warn "$(msg inst_storagebox_smb_9 "$ENV_FILE" "$MOUNT_POINT" "$MOUNT_POINT")"
        [[ $(env_get STORAGE_VERIFY_DIR) == "$VERIFY_MOUNT_POINT" ]] \
            || warn "$(msg inst_storagebox_smb_10 "$ENV_FILE" "$VERIFY_MOUNT_POINT")"
    fi

    local data_what="//${STORAGEBOX_HOST}/${share}${data_sub:+/$data_sub}"
    if ((WANT_DATA_MOUNT)) && [[ -f $unit ]]; then
        storage_guard_change data "$(sed -n 's|^What=||p' "$unit")" "$data_what"
    fi
    if ((WANT_BACKUP_MOUNT)) && [[ -f $bunit ]]; then
        storage_guard_change backup "$(sed -n 's|^What=||p' "$bunit")" "$b_what"
    fi

    # Nur bei Unterordnern: einmalig über die Freigabe-Wurzel anlegen (nicht nötig bei eigenen Sub-Accounts)
    local data_dirs=()
    [[ -n $data_sub ]] && data_dirs+=("$data_sub")
    ((split)) || data_dirs+=(backup)
    if ((${#data_dirs[@]} > 0)) && ! findmnt -n -t cifs "$MOUNT_POINT" >/dev/null 2>&1; then
        mount_share_root "//${STORAGEBOX_HOST}/${share}" "$CRED_FILE" "${data_dirs[@]}"
    fi
    if ((split)) && [[ -n $b_sub ]] && ! findmnt -n -t cifs "$BACKUP_MOUNT_POINT" >/dev/null 2>&1; then
        mount_share_root "$b_root" "$b_cred" "$b_sub"
    fi

    # Mount-Units erzeugen. Daten- und Verifikations-Mount zeigen auf den Daten-Sub-Account,
    # der Backup-Mount auf den Backup-Sub-Account (bzw. backup/): der Daten-Mount sieht die Backups nicht.
    local enable_units=()
    if ((WANT_DATA_MOUNT)); then
        prepare_mountpoint "$MOUNT_POINT"
        prepare_mountpoint "$VERIFY_MOUNT_POINT"
        render_file "$DEPLOY_DIR/systemd/mnt-storagebox.mount" "$unit" 0644 root:root \
            "s|^What=.*|What=${data_what}|"
        install_file "$DEPLOY_DIR/systemd/mnt-storagebox.automount" /etc/systemd/system/mnt-storagebox.automount 0644 root:root
        render_file "$DEPLOY_DIR/systemd/$VERIFY_MOUNT_SRC" "/etc/systemd/system/$VERIFY_MOUNT_UNIT" 0644 root:root \
            "s|^What=.*|What=${data_what}|"
        install_file "$DEPLOY_DIR/systemd/$VERIFY_AUTOMOUNT_SRC" "/etc/systemd/system/$VERIFY_AUTOMOUNT_UNIT" 0644 root:root
        enable_units+=(mnt-storagebox.automount "$VERIFY_AUTOMOUNT_UNIT")
    fi
    if ((WANT_BACKUP_MOUNT)); then
        prepare_mountpoint "$BACKUP_MOUNT_POINT"
        render_file "$DEPLOY_DIR/systemd/$BACKUP_MOUNT_SRC" "$bunit" 0644 root:root \
            "s|^What=.*|What=${b_what}|;s|credentials=[^,]*|credentials=${b_cred}|"
        install_file "$DEPLOY_DIR/systemd/$BACKUP_AUTOMOUNT_SRC" "/etc/systemd/system/$BACKUP_AUTOMOUNT_UNIT" 0644 root:root
        enable_units+=("$BACKUP_AUTOMOUNT_UNIT")
    fi
    systemctl daemon-reload

    # Alter Zustand (andere Freigabe/anderes Layout eingebunden)? Dann muss erst ausgehängt werden.
    local src mp
    for mp in "$MOUNT_POINT" "$VERIFY_MOUNT_POINT"; do
        src=$(findmnt -n -t cifs -o SOURCE "$mp" 2>/dev/null | head -n 1 || true)
        if [[ -n $src && ${src,,} != "${data_what,,}" ]]; then
            die "$(msg inst_storagebox_smb_11 "$mp" "$src" "$data_what")"
        fi
    done

    systemctl enable --now "${enable_units[@]}"

    ((WANT_DATA_MOUNT)) && smb_check_data
    ((WANT_BACKUP_MOUNT)) && smb_check_backup
    return 0
}

smb_check_data() {
    # --- Daten-Mount (schreibend, Besitzer polder) ---
    trigger_mount "Daten-Mount" "$MOUNT_POINT" mnt-storagebox.mount
    storage_guard_data "$MOUNT_POINT"
    local marker=$MOUNT_POINT/.polder-mount-marker
    if [[ ! -f $marker ]]; then
        printf 'Polder mount marker – do not delete. Created %s UTC\n' "$(date -u '+%F %T')" > "$marker"
        info "Marker angelegt: $marker"
    else
        info "$(msg inst_smb_check_data_1 "$marker")"
    fi
    # Wurzel der restic-Repositories (Geräte-Backups) neben data/; Besitzer wie data/ (polder, über uid/gid des Mounts)
    mkdir -p "$MOUNT_POINT/restic"
    chown polder:polder "$MOUNT_POINT/restic" 2>/dev/null || true
    local probe="$MOUNT_POINT/.install-probe.$$"
    printf 'probe\n' > "$probe" || die "Schreibtest auf der Storage Box fehlgeschlagen"
    [[ $(cat "$probe") == probe ]] || die "Lesetest auf der Storage Box fehlgeschlagen"
    rm -f "$probe"
    info "Schreib-/Lesetest erfolgreich"

    # --- Verifikations-Mount (nur lesbar, ohne Cache) ---
    trigger_mount "Verifikations-Mount" "$VERIFY_MOUNT_POINT" "$VERIFY_MOUNT_UNIT"
    [[ -f $VERIFY_MOUNT_POINT/.polder-mount-marker ]] || die "$(msg inst_smb_check_data_2)"
    if touch "$VERIFY_MOUNT_POINT/.write-test.$$" 2>/dev/null; then
        rm -f "$VERIFY_MOUNT_POINT/.write-test.$$"
        die "$(msg inst_smb_check_data_3)"
    fi
    info "$(msg inst_smb_check_data_4)"
}

smb_check_backup() {
    # --- Backup-Mount (Besitzer postgres, 0600/0700) ---
    trigger_mount "Backup-Mount" "$BACKUP_MOUNT_POINT" "$BACKUP_MOUNT_UNIT"
    storage_guard_backup "$BACKUP_MOUNT_POINT"
    mkdir -p "$BACKUP_MOUNT_POINT/pgbackrest" "$BACKUP_MOUNT_POINT/config"
    if [[ ! -f $BACKUP_MARKER ]]; then
        printf 'Polder backup marker – do not delete. Created %s UTC\n' "$(date -u '+%F %T')" > "$BACKUP_MARKER"
        info "Backup-Marker angelegt: $BACKUP_MARKER"
    fi
}

# ---------------------------------------------------------------------------
# Storage Box per SFTP (rclone mount, FUSE) – Standard-Transport
# ---------------------------------------------------------------------------
# Transport von Box 1: STORAGEBOX_TRANSPORT, sonst der eingerichtete; neue Installationen: sftp
storage_transport() {
    local t=${STORAGEBOX_TRANSPORT:-}
    if [[ -z $t ]]; then
        if [[ -f $(lsb_env_file data) ]]; then
            t=sftp
        elif [[ -f /etc/systemd/system/mnt-storagebox.mount ]]; then
            t=smb
        else
            t=sftp
        fi
    fi
    [[ $t == sftp || $t == smb ]] || die "$(msg inst_storage_transport_1 "$t")"
    printf '%s' "$t"
}

# Rückfrage (j/N); POLDER_ASSUME_YES=1 beantwortet sie ohne Terminal mit ja
confirm() {
    local answer
    [[ ${POLDER_ASSUME_YES:-0} == 1 ]] && return 0
    [[ -t 0 ]] || die "$(msg confirm_no_tty "$1")"
    read -r -p "$1 $(msg yes_no_suffix) " answer
    [[ $answer =~ ^[jJyY]$ ]]
}

# rclone installieren bzw. auf RCLONE_VERSION bringen (nie herunterstufen: neuere Versionen bleiben)
rclone_setup() {
    local have want=${RCLONE_VERSION#v}
    have=$(lsb_rclone_version)
    if [[ -n $have ]] && lsb_version_ge "$have" "$want"; then
        info "$(msg inst_rclone_setup_1 "$have" "$LSB_RCLONE_BIN")"
        return 0
    fi
    command -v go >/dev/null 2>&1 || die "$(msg inst_rclone_setup_2)"
    info "$(msg inst_rclone_setup_3 "$RCLONE_VERSION")"
    local gotmp
    gotmp=$(mktemp -d -p /var/tmp polder-rclone-build.XXXXXX)
    mkdir -p "$gotmp/tmp"
    if ! (cd "$gotmp" && HOME=$gotmp GOPATH=$gotmp/go GOCACHE=$gotmp/cache TMPDIR=$gotmp/tmp \
        GOTOOLCHAIN=${RCLONE_GOTOOLCHAIN:-local} GOFLAGS=-trimpath GOBIN=$(dirname "$LSB_RCLONE_BIN") \
        lowprio go install -ldflags='-s -w' "github.com/rclone/rclone@$RCLONE_VERSION"); then
        chmod -R u+w "$gotmp" 2>/dev/null || true
        rm -rf "$gotmp"
        die "$(msg inst_rclone_setup_4)"
    fi
    chmod -R u+w "$gotmp" 2>/dev/null || true
    rm -rf "$gotmp"
    chmod 0755 "$LSB_RCLONE_BIN"
    have=$(lsb_rclone_version)
    lsb_version_ge "${have:-0}" "$LSB_RCLONE_MIN" || die "$(msg inst_rclone_setup_5 "${have:-?}" "$LSB_RCLONE_MIN")"
    info "rclone $have installiert ($LSB_RCLONE_BIN)"
    if systemctl list-units --plain --no-legend 'polder-storagebox@*' 2>/dev/null | grep -q running; then
        warn "$(msg inst_rclone_setup_6)"
    fi
}

# Watchdog-Skript bereitstellen: die Mount-Dienste rufen es als ExecStartPre auf
link_storage_scripts() {
    chmod 0755 "$DEPLOY_DIR/bin/polder-storage-watchdog"
    ln -sfn "$DEPLOY_DIR/bin/polder-storage-watchdog" /usr/local/sbin/polder-storage-watchdog
}

# Zugänge aus den bisherigen SMB-Units lesen (Umstellung). Setzt SB_HOST/SB_USER/SB_DATA_PATH und
# SB_B_HOST/SB_B_USER/SB_B_PATH. What=//<host>/<freigabe>[/<unterordner>]; Benutzer aus der Zugangsdatei.
sftp_layout_from_smb() {
    local unit=/etc/systemd/system/mnt-storagebox.mount bunit=/etc/systemd/system/$BACKUP_MOUNT_UNIT w rest bcred
    w=$(sed -n 's|^What=//||p' "$unit")
    SB_HOST=${w%%/*}
    rest=${w#*/}
    SB_DATA_PATH=""
    [[ $rest == */* ]] && SB_DATA_PATH=${rest#*/}
    SB_USER=$(sed -n 's/^username=//p' "$CRED_FILE" 2>/dev/null | head -n 1)
    [[ -n $SB_USER ]] || SB_USER=${rest%%/*}
    SB_B_HOST=$SB_HOST SB_B_USER=$SB_USER SB_B_PATH=backup
    if [[ -f $bunit ]]; then
        w=$(sed -n 's|^What=//||p' "$bunit")
        SB_B_HOST=${w%%/*}
        rest=${w#*/}
        SB_B_PATH=""
        [[ $rest == */* ]] && SB_B_PATH=${rest#*/}
        bcred=$(grep -o 'credentials=[^,]*' "$bunit" | head -n 1 | cut -d= -f2)
        SB_B_USER=$(sed -n 's/^username=//p' "${bcred:-$CRED_FILE}" 2>/dev/null | head -n 1)
        [[ -n $SB_B_USER ]] || SB_B_USER=${rest%%/*}
    fi
}

# Vorbereitung ohne Unterbrechung: rclone, Host-Schlüssel, eigene SSH-Schlüssel (Upload per install-ssh-key),
# Konfiguration der Instanzen data/verify/backup, Zugriffstest über SFTP (noch ohne Mount).
sftp_prepare() {
    step "Storage Box per SFTP (rclone): Vorbereitung"
    id polder >/dev/null 2>&1 || die "$(msg inst_sftp_prepare_1)"
    id postgres >/dev/null 2>&1 || die "$(msg inst_sftp_prepare_2)"
    pkg_installed fuse3 || die "$(msg inst_sftp_prepare_3)"
    command -v sftp >/dev/null 2>&1 && command -v ssh-keyscan >/dev/null 2>&1 || die "$(msg inst_sftp_prepare_4)"
    rclone_setup
    link_storage_scripts

    local data_env backup_env
    data_env=$(lsb_env_file data)
    backup_env=$(lsb_env_file backup)
    SB_HOST="" SB_USER="" SB_DATA_PATH="" SB_B_HOST="" SB_B_USER="" SB_B_PATH=""
    if [[ -z ${STORAGEBOX_HOST:-} && -z ${STORAGEBOX_USER:-} && -f $data_env ]]; then
        SB_HOST=$(lsb_conf_get "$data_env" RCLONE_SFTP_HOST)
        SB_USER=$(lsb_conf_get "$data_env" RCLONE_SFTP_USER)
        SB_DATA_PATH=$(lsb_conf_get "$data_env" REMOTE_PATH)
        SB_B_HOST=$(lsb_conf_get "$backup_env" RCLONE_SFTP_HOST "$SB_HOST")
        SB_B_USER=$(lsb_conf_get "$backup_env" RCLONE_SFTP_USER "$SB_USER")
        SB_B_PATH=$(lsb_conf_get "$backup_env" REMOTE_PATH)
        info "$(msg inst_sftp_prepare_5 "$SB_USER" "$SB_HOST" "$SB_B_USER" "$SB_B_HOST")"
    elif [[ -z ${STORAGEBOX_HOST:-} && -z ${STORAGEBOX_USER:-} && -f /etc/systemd/system/mnt-storagebox.mount ]]; then
        sftp_layout_from_smb
        info "$(msg inst_sftp_prepare_6 "$SB_USER" "$SB_HOST" "${SB_DATA_PATH:+/$SB_DATA_PATH}" "$SB_B_USER" "$SB_B_HOST" "${SB_B_PATH:+/$SB_B_PATH}")"
    else
        ask STORAGEBOX_HOST "Storage-Box-Host (z. B. u000000.your-storagebox.de)"
        ask STORAGEBOX_USER "Daten-Sub-Account (z. B. u000000-sub1)"
        SB_HOST=$STORAGEBOX_HOST SB_USER=$STORAGEBOX_USER
        if [[ -n ${STORAGEBOX_BACKUP_USER:-} ]]; then
            SB_B_HOST=${STORAGEBOX_BACKUP_HOST:-$SB_HOST} SB_B_USER=$STORAGEBOX_BACKUP_USER
            SB_DATA_PATH=${STORAGEBOX_DATA_SUBDIR-} SB_B_PATH=${STORAGEBOX_BACKUP_SUBDIR-}
        else
            # Alternative „ein Account“: Daten in polder/, Backups in backup/ desselben Zugangs
            SB_B_HOST=$SB_HOST SB_B_USER=$SB_USER
            SB_DATA_PATH=${STORAGEBOX_DATA_SUBDIR-polder} SB_B_PATH=${STORAGEBOX_BACKUP_SUBDIR-backup}
        fi
        # Bestehende Einrichtung mit demselben Zugang: deren Ordner beibehalten (sonst neuer, leerer Ordner)
        if [[ -z ${STORAGEBOX_DATA_SUBDIR+x} && -f $data_env && $(lsb_conf_get "$data_env" RCLONE_SFTP_HOST) == "$SB_HOST" \
            && $(lsb_conf_get "$data_env" RCLONE_SFTP_USER) == "$SB_USER" ]]; then
            SB_DATA_PATH=$(lsb_conf_get "$data_env" REMOTE_PATH)
        fi
        if [[ -z ${STORAGEBOX_BACKUP_SUBDIR+x} && -f $backup_env && $(lsb_conf_get "$backup_env" RCLONE_SFTP_HOST) == "$SB_B_HOST" \
            && $(lsb_conf_get "$backup_env" RCLONE_SFTP_USER) == "$SB_B_USER" ]]; then
            SB_B_PATH=$(lsb_conf_get "$backup_env" REMOTE_PATH)
        fi
    fi
    [[ -n $SB_HOST && -n $SB_USER ]] || die "$(msg inst_sftp_prepare_7)"
    if ((WANT_DATA_MOUNT)) && [[ -f $data_env ]]; then
        storage_guard_change data "$(lsb_conf_get "$data_env" RCLONE_SFTP_USER)@$(lsb_conf_get "$data_env" RCLONE_SFTP_HOST):/$(lsb_conf_get "$data_env" REMOTE_PATH)" \
            "$SB_USER@$SB_HOST:/$SB_DATA_PATH"
    fi
    if ((WANT_BACKUP_MOUNT)) && [[ -f $backup_env ]]; then
        storage_guard_change backup "$(lsb_conf_get "$backup_env" RCLONE_SFTP_USER)@$(lsb_conf_get "$backup_env" RCLONE_SFTP_HOST):/$(lsb_conf_get "$backup_env" REMOTE_PATH)" \
            "$SB_B_USER@$SB_B_HOST:/$SB_B_PATH"
    fi
    if [[ $SB_HOST != *.your-storagebox.de ]]; then
        :   # allgemeiner SFTP-Server: Schlüssel muss dort schon hinterlegt sein oder per ssh-copy-id kommen
    elif [[ ! $SB_USER =~ ^u[0-9]+(-sub[0-9]+)?$ ]]; then
        warn "$(msg inst_sftp_prepare_8 "$SB_USER")"
    elif [[ $SB_USER != *-sub* ]]; then
        warn "$(msg inst_sftp_prepare_9 "$SB_USER")"
    fi

    # Host-Schlüssel abgleichen, Schlüsselpaar je Sub-Account, Upload per install-ssh-key (Passwort aus der
    # Variablen, sonst aus der SMB-Zugangsdatei, sonst Abfrage) – nur wenn die Schlüssel-Anmeldung noch nicht geht.
    info "SSH-Zugang $SB_USER@$SB_HOST (Port $LSB_SFTP_PORT) …"
    LSB_PASSWORD=${STORAGEBOX_PASSWORD:-} lsb_setup_access "$SB_HOST" "$SB_USER" "$CRED_FILE" \
        || die "$(msg inst_sftp_prepare_10 "$SB_USER")"
    info "$(msg inst_sftp_prepare_11 "$SB_USER" "$SB_HOST" "$(lsb_key_file "$SB_USER")")"
    if [[ $SB_B_USER != "$SB_USER" || $SB_B_HOST != "$SB_HOST" ]]; then
        LSB_PASSWORD=${STORAGEBOX_BACKUP_PASSWORD:-} lsb_setup_access "$SB_B_HOST" "$SB_B_USER" "$BACKUP_CRED_FILE" \
            || die "$(msg inst_sftp_prepare_12 "$SB_B_USER")"
        info "$(msg inst_sftp_prepare_13 "$SB_B_USER" "$SB_B_HOST" "$(lsb_key_file "$SB_B_USER")")"
    fi

    # Konfiguration der drei Instanzen
    local luid lgid puid pgid changed_insts=()
    luid=$(id -u polder) lgid=$(id -g polder) puid=$(id -u postgres) pgid=$(id -g postgres)
    if ((WANT_DATA_MOUNT)); then
        lsb_write_env "$DEPLOY_DIR/rclone/data.env" data "$SB_HOST" "$SB_USER" "$SB_DATA_PATH" "$MOUNT_POINT" "$luid" "$lgid" \
            || die "$(msg inst_sftp_prepare_14)"
        ((LSB_CHANGED)) && changed_insts+=(data)
        lsb_write_env "$DEPLOY_DIR/rclone/verify.env" verify "$SB_HOST" "$SB_USER" "$SB_DATA_PATH" "$VERIFY_MOUNT_POINT" "$luid" "$lgid" \
            || die "$(msg inst_sftp_prepare_15)"
        ((LSB_CHANGED)) && changed_insts+=(verify)
    fi
    if ((WANT_BACKUP_MOUNT)); then
        lsb_write_env "$DEPLOY_DIR/rclone/backup.env" backup "$SB_B_HOST" "$SB_B_USER" "$SB_B_PATH" "$BACKUP_MOUNT_POINT" "$puid" "$pgid" \
            || die "$(msg inst_sftp_prepare_16)"
        ((LSB_CHANGED)) && changed_insts+=(backup)
    fi
    SFTP_RESTART=("${changed_insts[@]}")
    install_file "$DEPLOY_DIR/systemd/polder-storagebox@.service" /etc/systemd/system/polder-storagebox@.service 0644 root:root
    systemctl daemon-reload
    info "Konfiguration: $LSB_RCLONE_DIR/{data,verify,backup}.env"

    # Unterordner (Alternative „ein Account“ bzw. STORAGEBOX_*_SUBDIR) anlegen und Zugriff über rclone testen
    if [[ -n $SB_DATA_PATH ]] && ((WANT_DATA_MOUNT)); then
        lsb_rclone_env data mkdir ":sftp:$SB_DATA_PATH" || die "$(msg inst_sftp_prepare_17 "$SB_DATA_PATH")"
    fi
    if [[ -n $SB_B_PATH ]] && ((WANT_BACKUP_MOUNT)); then
        lsb_rclone_env backup mkdir ":sftp:$SB_B_PATH" || die "$(msg inst_sftp_prepare_18 "$SB_B_PATH")"
    fi
    if ((WANT_DATA_MOUNT)); then
        lsb_rclone_env data lsf --max-depth 1 ":sftp:$SB_DATA_PATH" >/dev/null || die "$(msg inst_sftp_prepare_19 "$SB_USER" "$SB_HOST")"
    fi
    if ((WANT_BACKUP_MOUNT)); then
        lsb_rclone_env backup lsf --max-depth 1 ":sftp:$SB_B_PATH" >/dev/null || die "$(msg inst_sftp_prepare_20 "$SB_B_USER" "$SB_B_HOST")"
    fi
    if ((WANT_DATA_MOUNT)) && lsb_rclone_env data about --json ":sftp:$SB_DATA_PATH" 2>/dev/null | grep -q '"total"'; then
        info "$(msg inst_sftp_prepare_21)"
    else
        warn "$(msg inst_sftp_prepare_22)"
    fi
}

# Darf nicht über einen noch eingebundenen SMB-Mount gelegt werden (Umstellung: storage-migrate)
sftp_assert_no_smb() {
    local mp fs
    for mp in "$MOUNT_POINT" "$VERIFY_MOUNT_POINT" "$BACKUP_MOUNT_POINT"; do
        fs=$(lsb_mount_fstype "$mp" || true)
        if [[ $fs == cifs || $fs == autofs ]]; then
            die "$(msg inst_sftp_assert_no_smb_1 "$mp" "$fs" "$0")"
        fi
    done
}

# Mounts einschalten und prüfen (wie bei SMB: Marker, Schreib-/Lesetest, Schreibschutz, Backup-Ordner)
sftp_activate() {
    step "$(msg inst_sftp_activate_1)"
    local inst unit insts=()
    if ((WANT_DATA_MOUNT)); then
        prepare_mountpoint "$MOUNT_POINT"
        prepare_mountpoint "$VERIFY_MOUNT_POINT"
        insts+=(data verify)
    fi
    if ((WANT_BACKUP_MOUNT)); then
        prepare_mountpoint "$BACKUP_MOUNT_POINT"
        insts+=(backup)
    fi
    for inst in "${insts[@]}"; do
        unit=$(lsb_unit "$inst")
        systemctl enable "$unit" >/dev/null 2>&1
        systemctl reset-failed "$unit" 2>/dev/null || true
        if [[ " ${SFTP_RESTART[*]:-} " == *" $inst "* ]] && systemctl is-active --quiet "$unit"; then
            systemctl restart "$unit" || true
        else
            systemctl start "$unit" || true
        fi
    done
    ((WANT_DATA_MOUNT)) && sftp_check_data
    ((WANT_BACKUP_MOUNT)) && sftp_check_backup
    return 0
}

sftp_check_data() {
    sftp_wait "Daten-Mount" "$MOUNT_POINT" data
    storage_guard_data "$MOUNT_POINT"
    local marker=$MOUNT_POINT/.polder-mount-marker
    if [[ ! -f $marker ]]; then
        printf 'Polder mount marker – do not delete. Created %s UTC\n' "$(date -u '+%F %T')" > "$marker"
        info "Marker angelegt: $marker"
    else
        info "$(msg inst_sftp_check_data_1 "$marker")"
    fi
    mkdir -p "$MOUNT_POINT/restic" "$MOUNT_POINT/data"
    local probe="$MOUNT_POINT/.install-probe.$$"
    printf 'probe\n' > "$probe" || die "Schreibtest auf der Storage Box fehlgeschlagen"
    [[ $(cat "$probe") == probe ]] || die "Lesetest auf der Storage Box fehlgeschlagen"
    rm -f "$probe"
    info "Schreib-/Lesetest erfolgreich"

    sftp_wait "Verifikations-Mount" "$VERIFY_MOUNT_POINT" verify
    [[ -f $VERIFY_MOUNT_POINT/.polder-mount-marker ]] || die "$(msg inst_sftp_check_data_2)"
    if touch "$VERIFY_MOUNT_POINT/.write-test.$$" 2>/dev/null; then
        rm -f "$VERIFY_MOUNT_POINT/.write-test.$$"
        die "$(msg inst_sftp_check_data_3)"
    fi
    info "$(msg inst_sftp_check_data_4)"
}

sftp_check_backup() {
    sftp_wait "Backup-Mount" "$BACKUP_MOUNT_POINT" backup
    storage_guard_backup "$BACKUP_MOUNT_POINT"
    mkdir -p "$BACKUP_MOUNT_POINT/pgbackrest" "$BACKUP_MOUNT_POINT/config"
    if [[ ! -f $BACKUP_MARKER ]]; then
        printf 'Polder backup marker – do not delete. Created %s UTC\n' "$(date -u '+%F %T')" > "$BACKUP_MARKER"
        info "Backup-Marker angelegt: $BACKUP_MARKER"
    fi
    if runuser -u polder -- test -r "$BACKUP_MARKER" 2>/dev/null; then
        die "$(msg inst_sftp_check_backup_1 "$(lsb_env_file backup)")"
    fi
    info "$(msg inst_sftp_check_backup_2)"
}

# sftp_wait NAME MOUNTPUNKT INSTANZ – auf den rclone-Mount warten, sonst Journal zeigen und abbrechen
sftp_wait() {
    local name=$1 mp=$2 inst=$3
    if ! lsb_wait_fuse "$mp" 60; then
        journalctl -u "$(lsb_unit "$inst")" -n 30 --no-pager || true
        die "$(msg inst_sftp_wait_1 "$name" "$mp")"
    fi
    info "$name eingebunden: $mp (SFTP, $(lsb_unit "$inst"))"
}

# ---------------------------------------------------------------------------
# Schritt: storage-migrate – SMB ↔ SFTP im laufenden Betrieb (ohne Server-Neustart)
# ---------------------------------------------------------------------------
# Units, die auf der Box arbeiten. Sie werden für die Umstellung angehalten (Worker beenden laufende Jobs sauber,
# Uploads landen weiter im Spool) und danach in genau dem vorherigen Zustand wieder gestartet.
MIGRATE_STOPPED=()
migrate_stop_consumers() {
    local u units=()
    mapfile -t units < <(
        printf '%s\n' polder-scheduler.timer polder-pgbackrest-full.timer polder-pgbackrest-diff.timer polder-config-backup.timer
        systemctl list-units --plain --no-legend --state=active 'polder-worker@*' 'polder-rest-server@*' 2>/dev/null | awk '{print $1}'
        printf '%s\n' polder-storage-watchdog.service
    )
    for u in polder-pgbackrest-full.service polder-pgbackrest-diff.service polder-config-backup.service; do
        systemctl is-active --quiet "$u" && die "$(msg inst_migrate_stop_consumers_1 "$u" "$u")"
    done
    for u in "${units[@]}"; do
        systemctl is-active --quiet "$u" || continue
        MIGRATE_STOPPED+=("$u")
    done
    if ((${#MIGRATE_STOPPED[@]} > 0)); then
        info "Halte an: ${MIGRATE_STOPPED[*]} (Worker beenden laufende Jobs, bis zu 2 min)"
        systemctl stop "${MIGRATE_STOPPED[@]}" || warn "$(msg inst_migrate_stop_consumers_2)"
    fi
}

migrate_start_consumers() {
    ((${#MIGRATE_STOPPED[@]} > 0)) || return 0
    systemctl reset-failed "${MIGRATE_STOPPED[@]}" 2>/dev/null || true
    systemctl start "${MIGRATE_STOPPED[@]}" || warn "Nicht alle Units starteten wieder: systemctl --failed"
    info "Wieder gestartet: ${MIGRATE_STOPPED[*]}"
    # PHP-FPM liest danach über die neuen Mounts (laufende Anfragen enden normal)
    systemctl reload "php${PHP_VERSION}-fpm" 2>/dev/null || true
}

# SMB-Mounts (Box 1 und weitere Boxen) aushängen, Units deaktivieren und beiseitelegen. Hängende mount.cifs-
# Prozesse bleiben bis zum nächsten Neustart im Kernel, stören die SFTP-Mounts aber nicht (eigener Weg, kein cifs).
SMB_PARKED=/etc/polder/smb-units.disabled
migrate_unmount_smb() {
    local units=(mnt-storagebox.automount mnt-storagebox.mount "$VERIFY_AUTOMOUNT_UNIT" "$VERIFY_MOUNT_UNIT"
        "$BACKUP_AUTOMOUNT_UNIT" "$BACKUP_MOUNT_UNIT")
    local mps=("$MOUNT_POINT" "$VERIFY_MOUNT_POINT" "$BACKUP_MOUNT_POINT")
    local conf u mp f hung
    shopt -s nullglob
    for conf in /etc/polder/storageboxes.d/box*.conf; do
        [[ -n $(lsb_conf_get "$conf" MOUNT_UNIT) ]] || continue
        units+=("$(lsb_conf_get "$conf" AUTOMOUNT_UNIT)" "$(lsb_conf_get "$conf" MOUNT_UNIT)")
        units+=("$(lsb_conf_get "$conf" VERIFY_AUTOMOUNT_UNIT)" "$(lsb_conf_get "$conf" VERIFY_MOUNT_UNIT)")
        mps+=("$(lsb_conf_get "$conf" MOUNT)" "$(lsb_conf_get "$conf" VERIFY_MOUNT)")
    done
    shopt -u nullglob
    for u in "${units[@]}"; do
        [[ -n $u ]] || continue
        [[ $u == *.automount ]] && timeout 30 systemctl disable "$u" >/dev/null 2>&1
        timeout 30 systemctl stop "$u" >/dev/null 2>&1 || true
    done
    for mp in "${mps[@]}"; do
        [[ -n $mp ]] || continue
        # zuerst cifs, dann ggf. darunterliegendes autofs (je oberster Mount)
        for _ in 1 2 3; do
            case $(lsb_mount_fstype "$mp" || true) in
                cifs | autofs) timeout -k 2 15 umount -l "$mp" >/dev/null 2>&1 || true ;;
                *) break ;;
            esac
        done
        case $(lsb_mount_fstype "$mp" || true) in
            cifs | autofs) die "$(msg inst_migrate_unmount_smb_1 "$mp")" ;;
        esac
    done
    mkdir -p "$SMB_PARKED"
    chmod 0750 "$SMB_PARKED"
    for u in "${units[@]}"; do
        f=/etc/systemd/system/$u
        [[ -n $u && -f $f ]] && mv -f "$f" "$SMB_PARKED/"
    done
    systemctl daemon-reload
    hung=$(lsb_hung_procs smb | wc -l)
    if ((hung > 0)); then
        warn "$(msg inst_migrate_unmount_smb_2 "$hung")"
    fi
    info "$(msg inst_migrate_unmount_smb_3 "$SMB_PARKED")"
}

# Weitere Boxen auf den Ziel-Transport bringen (polder-storage-add ist idempotent und kennt beide Wege)
migrate_boxes() {
    local to=$1 conf nr host user
    shopt -s nullglob
    for conf in /etc/polder/storageboxes.d/box*.conf; do
        nr=$(lsb_conf_get "$conf" NR) host=$(lsb_conf_get "$conf" HOST) user=$(lsb_conf_get "$conf" USER)
        [[ $nr =~ ^[0-9]+$ && -n $host && -n $user ]] || { warn "$(msg inst_migrate_boxes_1 "$conf")"; continue; }
        info "Box $nr ($user@$host) → $to"
        STORAGEBOX_TRANSPORT=$to POLDER_STORAGE_ADD_QUIET=1 "$DEPLOY_DIR/bin/polder-storage-add" "$nr" "$host" "$user" \
            || die "$(msg inst_migrate_boxes_2 "$nr" "$0" "$( [[ $to == sftp ]] && echo smb || echo sftp )")"
    done
    shopt -u nullglob
}

step_storage_migrate() {
    local to=${1:-sftp} inst
    [[ $to == sftp || $to == smb ]] || die "Aufruf: $0 storage-migrate [sftp|smb]"
    step "Storage Box umstellen auf $to (im laufenden Betrieb, ohne Neustart)"
    if [[ $to == sftp ]]; then
        # 1. Alles vorbereiten, solange SMB noch läuft (Schlüssel, Host-Key, rclone, Konfiguration, Zugriffstest)
        sftp_prepare
        local marker_remote
        marker_remote=$(lsb_rclone_env data cat ":sftp:${SB_DATA_PATH:+$SB_DATA_PATH/}.polder-mount-marker" 2>/dev/null | head -c 200 || true)
        [[ -n $marker_remote ]] || die "$(msg inst_storage_migrate_1)"
        info "$(msg inst_storage_migrate_2 "${marker_remote%%$'\n'*}")"
        confirm "$(msg inst_confirm_switch)" \
            || die "$(msg inst_storage_migrate_3)"
        # 2. Kurze Unterbrechung: anhalten, SMB aushängen, rclone-Mounts starten und prüfen
        migrate_stop_consumers
        migrate_unmount_smb
        sftp_activate
        migrate_boxes sftp
        migrate_start_consumers
        info "$(msg inst_storage_migrate_4 "$0")"
    else
        # Rückweg: rclone-Mounts stoppen, Konfiguration beiseitelegen, SMB-Units neu erzeugen (Zugangsdateien bleiben)
        [[ -f $CRED_FILE || -n ${STORAGEBOX_PASSWORD:-} ]] || die "$(msg inst_storage_migrate_5 "$CRED_FILE")"
        confirm "$(msg inst_confirm_back)" || die "$(msg inst_storage_migrate_6)"
        migrate_stop_consumers
        # Zugänge für die SMB-Units aus der rclone-Konfiguration (Passwörter: vorhandene Zugangsdateien)
        local d_env b_env
        d_env=$(lsb_env_file data) b_env=$(lsb_env_file backup)
        if [[ -f $d_env && -z ${STORAGEBOX_USER:-} ]]; then
            export STORAGEBOX_HOST STORAGEBOX_USER STORAGEBOX_DATA_SUBDIR STORAGEBOX_BACKUP_SUBDIR
            STORAGEBOX_HOST=$(lsb_conf_get "$d_env" RCLONE_SFTP_HOST)
            STORAGEBOX_USER=$(lsb_conf_get "$d_env" RCLONE_SFTP_USER)
            STORAGEBOX_DATA_SUBDIR=$(lsb_conf_get "$d_env" REMOTE_PATH)
            if [[ -f $b_env && $(lsb_conf_get "$b_env" RCLONE_SFTP_USER) != "$STORAGEBOX_USER" ]]; then
                export STORAGEBOX_BACKUP_USER STORAGEBOX_BACKUP_HOST
                STORAGEBOX_BACKUP_USER=$(lsb_conf_get "$b_env" RCLONE_SFTP_USER)
                STORAGEBOX_BACKUP_HOST=$(lsb_conf_get "$b_env" RCLONE_SFTP_HOST)
                STORAGEBOX_BACKUP_SUBDIR=$(lsb_conf_get "$b_env" REMOTE_PATH)
            else
                STORAGEBOX_BACKUP_SUBDIR=""
            fi
        fi
        local parked=$LSB_RCLONE_DIR/disabled
        mkdir -p "$parked"
        for inst in data verify backup; do
            systemctl disable --now "$(lsb_unit "$inst")" >/dev/null 2>&1 || true
            timeout -k 2 15 fusermount3 -uz "$(lsb_conf_get "$(lsb_env_file "$inst")" MOUNT_POINT /nonexistent)" >/dev/null 2>&1 || true
            [[ -f $(lsb_env_file "$inst") ]] && mv -f "$(lsb_env_file "$inst")" "$parked/"
        done
        # geparkte SMB-Units nicht wiederverwenden: storagebox_smb erzeugt sie aus den Vorlagen neu
        STORAGEBOX_TRANSPORT=smb storagebox_smb
        migrate_boxes smb
        migrate_start_consumers
        info "$(msg inst_storage_migrate_7 "$parked" "$0")"
    fi
    systemctl restart polder-storage-watchdog.service 2>/dev/null || true
    sleep 15
    polder-healthcheck >/dev/null 2>&1 && info "$(msg inst_storage_migrate_8)" || warn "$(msg inst_storage_migrate_9)"
}

# ---------------------------------------------------------------------------
# Schritt: import-mount – optionaler rclone-Mount für den Takeout-Import (eigener Sub-Account)
# ---------------------------------------------------------------------------
step_import_mount() {
    step "Import-Mount per SFTP (rclone)"
    pkg_installed fuse3 || die "$(msg inst_import_mount_1)"
    rclone_setup
    link_storage_scripts
    local mp=${IMPORT_MOUNT_POINT:-/mnt/import} host user rpath fs envf
    envf=$(lsb_env_file import)
    host=${IMPORT_HOST:-$(lsb_conf_get "$envf" RCLONE_SFTP_HOST "$(lsb_conf_get "$(lsb_env_file data)" RCLONE_SFTP_HOST)")}
    user=${IMPORT_USER:-$(lsb_conf_get "$envf" RCLONE_SFTP_USER)}
    [[ -n $host ]] || { ask IMPORT_HOST "Storage-Box-Host des Import-Accounts"; host=$IMPORT_HOST; }
    [[ -n $user ]] || { ask IMPORT_USER "Import-Sub-Account (z. B. u000000-sub3)"; user=$IMPORT_USER; }
    # Pfad relativ zum Basisverzeichnis: leer, wenn das Basisverzeichnis des Sub-Accounts schon „google import“ ist
    rpath=${IMPORT_PATH-$(lsb_conf_get "$envf" REMOTE_PATH)}
    [[ $user != "$(lsb_conf_get "$(lsb_env_file data)" RCLONE_SFTP_USER)" ]] \
        || die "$(msg inst_import_mount_2)"
    fs=$(lsb_mount_fstype "$mp" || true)
    case $fs in
        "" | fuse.rclone) ;;
        *) die "$(msg inst_import_mount_3 "$mp" "$fs" "$mp")" ;;
    esac
    LSB_PASSWORD=${IMPORT_PASSWORD:-} lsb_setup_access "$host" "$user" /root/import.cred \
        || die "$(msg inst_import_mount_4 "$user")"
    lsb_write_env "$DEPLOY_DIR/rclone/import.env" import "$host" "$user" "$rpath" "$mp" "$(id -u polder)" "$(id -g polder)" \
        || die "$(msg inst_import_mount_5)"
    install_file "$DEPLOY_DIR/systemd/polder-storagebox@.service" /etc/systemd/system/polder-storagebox@.service 0644 root:root
    systemctl daemon-reload
    lsb_rclone_env import lsf --max-depth 1 ":sftp:$rpath" >/dev/null || die "$(msg inst_import_mount_6 "$rpath" "$user" "$host")"
    prepare_mountpoint "$mp"
    systemctl enable polder-storagebox@import.service >/dev/null 2>&1
    systemctl restart polder-storagebox@import.service || true
    sftp_wait "Import-Mount" "$mp" import
    runuser -u polder -- test -w "$mp" || warn "$(msg inst_import_mount_7 "$mp")"
    info "Import-Mount aktiv: $mp → $user@$host:${rpath:-<Basisverzeichnis>}. Entfernen: systemctl disable --now polder-storagebox@import && rm $envf"
}

# ---------------------------------------------------------------------------
# Schritt: postgres
# ---------------------------------------------------------------------------
# Verwalteten Block (zwischen Markern) in eine Konfigurationsdatei schreiben.
# managed_block DATEI top|end INHALT   – top = vor die erste Regelzeile, end = ans Dateiende
managed_block() {
    local file=$1 pos=$2 content=$3 clean new
    clean=$(mktemp)
    new=$(mktemp)
    sed '/^# BEGIN polder$/,/^# END polder$/d' "$file" > "$clean"
    if [[ $pos == end ]]; then
        { cat "$clean"; printf '# BEGIN polder\n%s\n# END polder\n' "$content"; } > "$new"
    else
        local line placed=0
        while IFS= read -r line || [[ -n $line ]]; do
            if (( ! placed )) && [[ ! $line =~ ^[[:space:]]*(#|$) ]]; then
                printf '# BEGIN polder\n%s\n# END polder\n' "$content"
                placed=1
            fi
            printf '%s\n' "$line"
        done < "$clean" > "$new"
        if (( ! placed )); then
            printf '# BEGIN polder\n%s\n# END polder\n' "$content" >> "$new"
        fi
    fi
    if cmp -s "$new" "$file"; then
        CHANGED=0
    else
        cat "$new" > "$file"
        CHANGED=1
    fi
    rm -f "$clean" "$new"
}

step_postgres() {
    step "PostgreSQL $PG_VERSION"
    local etc=/etc/postgresql/$PG_VERSION/main svc="postgresql@$PG_VERSION-main"
    [[ -d $etc ]] || die "$(msg inst_postgres_1 "$PG_VERSION")"
    id polder-api >/dev/null 2>&1 || die "$(msg inst_postgres_2)"
    local restart=0

    render_file "$DEPLOY_DIR/postgresql/polder.conf" "$etc/conf.d/90-polder.conf" 0644 root:root \
        "s|@PG_VERSION@|$PG_VERSION|g"
    (( CHANGED )) && restart=1

    # Benutzer polder und polder-api verbinden sich beide als Datenbankrolle $DB_USER (Peer über Socket, ohne
    # Passwort: es gibt keines, das gestohlen werden könnte; TCP-Zugang zur Datenbank ist nicht nötig)
    managed_block "$etc/pg_ident.conf" end "polder_map  polder      $DB_USER
polder_map  polder-api  $DB_USER"
    (( CHANGED )) && restart=1
    managed_block "$etc/pg_hba.conf" top "local   $DB_NAME   $DB_USER   peer   map=polder_map"
    (( CHANGED )) && restart=1

    if (( restart )); then
        systemctl restart "$svc"
        info "$(msg inst_postgres_3)"
    else
        info "$(msg inst_postgres_4)"
    fi
    systemctl enable "$svc" >/dev/null 2>&1 || true
    wait_for 30 pg_isready -q -h /var/run/postgresql || die "$(msg inst_postgres_5)"

    if [[ $(as_pg psql -tAc "SELECT 1 FROM pg_roles WHERE rolname = '$DB_USER'") != 1 ]]; then
        as_pg psql -v ON_ERROR_STOP=1 -c "CREATE ROLE \"$DB_USER\" LOGIN"
        info "Rolle $DB_USER angelegt"
    else
        info "$(msg inst_postgres_6 "$DB_USER")"
    fi
    if [[ $(as_pg psql -tAc "SELECT 1 FROM pg_database WHERE datname = '$DB_NAME'") != 1 ]]; then
        as_pg createdb --owner="$DB_USER" --encoding=UTF8 "$DB_NAME"
        info "Datenbank $DB_NAME angelegt"
    else
        info "$(msg inst_postgres_7 "$DB_NAME")"
    fi
    as_pg psql -v ON_ERROR_STOP=1 -q -c "REVOKE ALL ON DATABASE \"$DB_NAME\" FROM PUBLIC" \
        -c "GRANT ALL ON DATABASE \"$DB_NAME\" TO \"$DB_USER\""

    local who
    who=$( (cd / && runuser -u polder -- psql -U "$DB_USER" -d "$DB_NAME" -tAc 'SELECT current_user') 2>&1 ) || true
    [[ $who == "$DB_USER" ]] || die "Peer-Anmeldung als polder fehlgeschlagen: $who"
    who=$( (cd / && runuser -u polder-api -- psql -U "$DB_USER" -d "$DB_NAME" -tAc 'SELECT current_user') 2>&1 ) || true
    [[ $who == "$DB_USER" ]] || die "Peer-Anmeldung als polder-api fehlgeschlagen: $who"
    info "$(msg inst_postgres_8 "$DB_USER")"
}

# ---------------------------------------------------------------------------
# Schritt: keys
# ---------------------------------------------------------------------------
# Schlüssel gehören root:polder-keys (Mitglieder: nur polder und polder-api)
keys_fix_perms() {
    chown root:polder-keys "$KEY_DIR"
    chmod 0750 "$KEY_DIR"
    local f
    shopt -s nullglob
    for f in "$KEY_DIR"/kek-*; do
        chown root:polder-keys "$f"
        chmod 0640 "$f"
    done
    shopt -u nullglob
}

step_keys() {
    local action=${1:-ensure}
    local version keyfile
    version=$(env_get KEK_CURRENT_VERSION 1)
    keyfile=$KEY_DIR/kek-$version
    case "$action" in
        unlock)
            # Für key:rotate: Der Benutzer polder muss die neue Schlüsseldatei anlegen können.
            chmod 0770 "$KEY_DIR"
            warn "$(msg inst_keys_1)"
            warn "Nach key:rotate ZWINGEND:  $0 keys lock"
            return
            ;;
        lock)
            keys_fix_perms
            info "$(msg inst_keys_2)"
            return
            ;;
        ensure) ;;
        *) die "Unbekannte Aktion '$action' (erlaubt: unlock, lock)" ;;
    esac

    step "$(msg inst_keys_3)"
    ensure_dir "$KEY_DIR" 0750 root:polder-keys
    if [[ -f $keyfile ]]; then
        keys_fix_perms
        info "$(msg inst_keys_4 "$keyfile")"
        return
    fi
    [[ -x $SERVER_DIR/bin/polder ]] || die "$(msg inst_keys_5 "$SERVER_DIR")"

    # Schutz vor Datenverlust: Existieren schon verschlüsselte Daten, ist ein NEUER Schlüssel falsch
    # (Totalverlust-Wiederherstellung: erst den gesicherten Schlüssel nach $KEY_DIR legen, siehe BETRIEB.md 8.2).
    local has_data=""
    if [[ -d $DATA_MOUNT/data ]] && [[ -n $(find "$DATA_MOUNT/data" -type f -print -quit 2>/dev/null) ]]; then
        has_data="$(msg inst_keys_has_files "$DATA_MOUNT")"
    elif [[ $(runuser -u polder -- psql -U "$DB_USER" -d "$DB_NAME" -tAc "SELECT count(*) FROM blobs" 2>/dev/null || true) =~ ^[1-9][0-9]*$ ]]; then
        has_data="$(msg inst_keys_has_rows)"
    fi
    if [[ -n $has_data && ${POLDER_ALLOW_NEW_KEY:-0} != 1 ]]; then
        die "$(msg inst_keys_6 "$keyfile" "$has_data")"
    fi

    chmod 0770 "$KEY_DIR"   # nur für die Dauer der Erzeugung (Gruppe polder-keys)
    if ! as_polder "$SERVER_DIR/bin/polder" key:generate; then
        keys_fix_perms
        die "$(msg inst_keys_gen_failed)"
    fi
    keys_fix_perms
    [[ -f $keyfile ]] || die "$(msg inst_keys_7 "$keyfile" "$version")"

    banner \
        "$(msg inst_kek_banner_1 "$keyfile")" \
        "" \
        "$(msg inst_kek_banner_2)" \
        "$(msg inst_kek_banner_3)" \
        "" \
        "$(msg inst_kek_banner_4)" \
        "$(msg inst_kek_banner_5)" \
        "$(msg inst_kek_banner_6 "$keyfile")" \
        "$(msg inst_kek_banner_7 "$keyfile")" \
        "$(msg inst_kek_banner_8 "$version")" \
        "$(msg inst_kek_banner_9)" \
        "" \
        "$(msg inst_kek_banner_10)"
}

# ---------------------------------------------------------------------------
# Schritt: app
# ---------------------------------------------------------------------------
step_app() {
    step "Anwendung (Code, composer, PHP)"
    id polder >/dev/null 2>&1 || die "$(msg inst_app_1)"
    pkg_installed "php${PHP_VERSION}-fpm" || die "$(msg inst_app_2)"

    if [[ ! -d $APP_DIR/.git ]]; then
        local url=${POLDER_REPO_URL:-}
        if [[ -z $url ]] && git -C "$DEPLOY_DIR" rev-parse --git-dir >/dev/null 2>&1; then
            url=$(git -C "$DEPLOY_DIR" remote get-url origin 2>/dev/null || true)
        fi
        [[ -n $url ]] || die "$(msg inst_app_3 "$APP_DIR")"
        local branch_args=()
        [[ -n ${POLDER_BRANCH:-} ]] && branch_args=(--branch "$POLDER_BRANCH")
        git clone "${branch_args[@]}" "$url" "$APP_DIR" \
            || die "$(msg inst_app_4)"
        info "$(msg inst_app_5 "$APP_DIR")"
    else
        info "$(msg inst_app_6 "$APP_DIR" "$(git -C "$APP_DIR" rev-parse --short HEAD)")"
    fi

    [[ -f $SERVER_DIR/composer.json ]] || die "$(msg inst_app_7 "$SERVER_DIR")"
    (cd "$SERVER_DIR" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction)
    [[ -f $SERVER_DIR/bin/polder ]] || die "$(msg inst_app_8 "$SERVER_DIR")"
    chmod 0755 "$SERVER_DIR/bin/polder"

    # PHP-FPM-Pool und CLI-Einstellungen
    local fpm_dir=/etc/php/$PHP_VERSION/fpm
    render_file "$DEPLOY_DIR/php/polder.conf" "$fpm_dir/pool.d/polder.conf" 0644 root:root "s|__PHP_VERSION__|$PHP_VERSION|g"
    local pool_changed=$CHANGED
    if [[ -f $fpm_dir/pool.d/www.conf ]]; then
        mv -f "$fpm_dir/pool.d/www.conf" "$fpm_dir/pool.d/www.conf.disabled"
        pool_changed=1
        info "Standardpool www deaktiviert"
    fi
    render_file "$DEPLOY_DIR/php/polder-cli.ini" "/etc/php/$PHP_VERSION/cli/conf.d/99-polder.ini" 0644 root:root "s|__PHP_VERSION__|$PHP_VERSION|g"
    "php-fpm$PHP_VERSION" -t
    systemctl enable "php${PHP_VERSION}-fpm" >/dev/null 2>&1
    # reload liest auch geänderte Pool-Dateien neu und lässt laufende Anfragen (Uploads, Downloads) zu Ende laufen
    if ! systemctl is-active --quiet "php${PHP_VERSION}-fpm"; then
        systemctl restart "php${PHP_VERSION}-fpm"
    else
        systemctl reload "php${PHP_VERSION}-fpm"
    fi
    (( pool_changed )) && info "$(msg inst_app_9)"
    info "PHP-FPM-Pool polder aktiv (Socket /run/php/php${PHP_VERSION}-fpm-polder.sock)"

    step_keys ensure

    info "$(msg inst_app_10)"
    as_polder "$SERVER_DIR/bin/polder" storage:init || warn "$(msg inst_app_11)"

    info "Datenbankmigrationen …"
    if as_polder "$SERVER_DIR/bin/polder" db:migrate; then
        info "Migrationen angewendet"
        step_modules
    else
        warn "$(msg inst_app_12 "$ENV_FILE" "$SERVER_DIR")"
    fi
}

# ---------------------------------------------------------------------------
# Schritt: nginx
# ---------------------------------------------------------------------------
NGINX_AVAILABLE=/etc/nginx/sites-available
NGINX_ENABLED=/etc/nginx/sites-enabled

# nginx_activate full|bootstrap
nginx_activate() {
    local which=$1 target
    if [[ $which == full ]]; then
        target=$NGINX_AVAILABLE/$DOMAIN.conf
    else
        target=$NGINX_AVAILABLE/$DOMAIN.bootstrap.conf
    fi
    local previous=""
    [[ -L $NGINX_ENABLED/$DOMAIN.conf ]] && previous=$(readlink "$NGINX_ENABLED/$DOMAIN.conf")
    ln -sfn "$target" "$NGINX_ENABLED/$DOMAIN.conf"
    if ! nginx -t; then
        # Kaputte Konfiguration nicht aktiv lassen (sonst startet nginx nach einem Reboot nicht mehr)
        if [[ -n $previous ]]; then ln -sfn "$previous" "$NGINX_ENABLED/$DOMAIN.conf"; else rm -f "$NGINX_ENABLED/$DOMAIN.conf"; fi
        die "$(msg inst_nginx_activate_1)"
    fi
    if systemctl is-active --quiet nginx; then
        systemctl reload nginx
    else
        systemctl enable --now nginx
    fi
    info "nginx-Konfiguration aktiv: $which"
}

step_nginx() {
    step "nginx"
    pkg_installed nginx || die "$(msg inst_nginx_1)"
    ensure_dir /var/www/acme 0755 root:root
    render_file "$DEPLOY_DIR/nginx/polder-fastcgi.conf" /etc/nginx/snippets/polder-fastcgi.conf 0644 root:root "s|__PHP_VERSION__|$PHP_VERSION|g"
    install_file "$DEPLOY_DIR/nginx/polder-web-headers.conf" /etc/nginx/snippets/polder-web-headers.conf 0644 root:root
    # Web-Oberfläche: statisch aus dem Checkout; nginx (www-data) muss sie lesen können
    if [[ ! -r $APP_DIR/web/index.html ]]; then
        warn "$(msg inst_nginx_2 "$APP_DIR")"
    elif id www-data >/dev/null 2>&1 && ! runuser -u www-data -- test -r "$APP_DIR/web/js/main.js"; then
        warn "$(msg inst_nginx_3 "$APP_DIR")"
    fi
    # Vorlagen mit Platzhalter @DOMAIN@ (Site-Name, server_name, Zertifikatspfad)
    [[ -n $DOMAIN ]] || die "$(msg inst_nginx_4)"
    render_file "$DEPLOY_DIR/nginx/polder.conf" "$NGINX_AVAILABLE/$DOMAIN.conf" 0644 root:root "s|@DOMAIN@|$DOMAIN|g;s|__PHP_VERSION__|$PHP_VERSION|g"
    render_file "$DEPLOY_DIR/nginx/polder.bootstrap.conf" "$NGINX_AVAILABLE/$DOMAIN.bootstrap.conf" 0644 root:root "s|@DOMAIN@|$DOMAIN|g"
    # Vom Server gebaute Clients (polder-build-clients) unter /downloads/
    ensure_dir /var/www/polder-clients 0755 root:root
    ensure_dir /var/www/polder-clients/files 0755 root:root
    rm -f "$NGINX_ENABLED/default"
    if [[ -r /etc/letsencrypt/live/$DOMAIN/fullchain.pem ]]; then
        nginx_activate full
    else
        nginx_activate bootstrap
        info "$(msg inst_nginx_5)"
    fi
}

# ---------------------------------------------------------------------------
# Schritt: tls
# ---------------------------------------------------------------------------
step_tls() {
    step "TLS-Zertifikat (Let's Encrypt)"
    pkg_installed certbot || die "$(msg inst_tls_1)"
    local live=/etc/letsencrypt/live/$DOMAIN
    ACME_EMAIL=${ACME_EMAIL:-$ADMIN_EMAIL}
    [[ -n $ACME_EMAIL ]] || die "$(msg inst_tls_2)"

    if [[ ! -r $live/fullchain.pem ]]; then
        [[ -f $NGINX_AVAILABLE/$DOMAIN.bootstrap.conf ]] || die "$(msg inst_tls_3)"
        nginx_activate bootstrap

        local dns_ips local_ips
        dns_ips=$(getent ahosts "$DOMAIN" | awk '{print $1}' | sort -u | tr '\n' ' ' || true)
        local_ips=$(ip -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | sort -u | tr '\n' ' ' || true)
        info "DNS $DOMAIN → ${dns_ips:-$(msg inst_dns_none)}"
        if [[ -z $dns_ips ]]; then
            die "$(msg inst_tls_4 "$DOMAIN")"
        fi
        local match=0 ip
        for ip in $dns_ips; do
            [[ " $local_ips " == *" $ip "* ]] && match=1
        done
        (( match )) || warn "$(msg inst_tls_5 "$local_ips")"

        local staging=()
        [[ ${CERTBOT_STAGING:-0} == 1 ]] && staging=(--staging)
        # webroot statt "--nginx": certbot fasst die handgepflegte nginx-Konfiguration nicht an
        certbot certonly --webroot -w /var/www/acme -d "$DOMAIN" -m "$ACME_EMAIL" \
            --agree-tos --no-eff-email --non-interactive "${staging[@]}"
    else
        info "$(msg inst_tls_6 "$live")"
    fi

    # Nach jeder Erneuerung nginx neu laden
    local hook
    hook=$(mktemp)
    printf '#!/bin/sh\nsystemctl reload nginx\n' > "$hook"
    install_file "$hook" /etc/letsencrypt/renewal-hooks/deploy/polder-nginx-reload.sh 0755 root:root
    rm -f "$hook"

    nginx_activate full
    systemctl enable --now certbot.timer >/dev/null 2>&1 || warn "$(msg inst_tls_7)"
    if certbot renew --dry-run >/dev/null 2>&1; then
        info "Test der automatischen Erneuerung erfolgreich"
    else
        warn "$(msg inst_tls_8)"
    fi
}

# ---------------------------------------------------------------------------
# Schritt: services
# ---------------------------------------------------------------------------
step_services() {
    step "$(msg inst_services_1)"
    id polder >/dev/null 2>&1 || die "$(msg inst_services_2)"
    local f unit_changed=0

    # Hilfsskripte als Symlinks: ein git pull aktualisiert sie automatisch
    for f in polder-storage-watchdog polder-config-backup polder-healthcheck polder-update polder-sandbox-check polder-storage-add polder-alert-gate; do
        chmod 0755 "$DEPLOY_DIR/bin/$f"
        ln -sfn "$DEPLOY_DIR/bin/$f" "/usr/local/sbin/$f"
    done

    install_file "$DEPLOY_DIR/tmpfiles/polder.conf" /etc/tmpfiles.d/polder.conf 0644 root:root
    systemd-tmpfiles --create /etc/tmpfiles.d/polder.conf

    shopt -s nullglob
    for f in "$DEPLOY_DIR"/systemd/*.service "$DEPLOY_DIR"/systemd/*.timer; do
        install_file "$f" "/etc/systemd/system/$(basename "$f")" 0644 root:root
        (( CHANGED )) && unit_changed=1
    done
    local d
    for d in "$DEPLOY_DIR"/systemd/*.service.d; do
        local unit_dir
        unit_dir=$(basename "$d")
        # Drop-in für PHP-FPM: gilt für die konfigurierte Version (php<Version>-fpm.service)
        [[ $unit_dir == php-fpm.service.d ]] && unit_dir="php${PHP_VERSION}-fpm.service.d"
        for f in "$d"/*.conf; do
            install_file "$f" "/etc/systemd/system/$unit_dir/$(basename "$f")" 0644 root:root
            (( CHANGED )) && unit_changed=1
        done
    done
    shopt -u nullglob
    # Die Mount-Units werden im Schritt 'storagebox' mit den echten Werten erzeugt.
    systemctl daemon-reload
    (( unit_changed )) && warn "$(msg inst_services_3)"

    if [[ ! -x $SERVER_DIR/bin/polder ]]; then
        warn "$(msg inst_services_4 "$SERVER_DIR")"
        systemctl enable polder-storage-watchdog.service polder-scheduler.timer polder-healthcheck.timer >/dev/null 2>&1
        local w
        for w in "${WORKERS[@]}"; do systemctl enable "polder-worker@$w.service" >/dev/null 2>&1; done
        return
    fi

    systemctl enable polder-storage-watchdog.service
    # Neustart, damit der Watchdog nach Skript-/Unit-Änderungen (z. B. Backup-Mount) neu startet
    systemctl restart polder-storage-watchdog.service
    local w
    for w in "${WORKERS[@]}"; do
        systemctl enable --now "polder-worker@$w.service"
    done
    systemctl enable --now polder-scheduler.timer polder-healthcheck.timer
    info "$(msg inst_services_5 "${WORKERS[*]}")"
    rest_server_setup
}

# rest-server (Geräte-Backups) bauen bzw. auf REST_SERVER_VERSION bringen, Box 1 einrichten und starten.
rest_server_setup() {
    local have=""
    # Verzeichnisse, die sonst nur Schritt 'users' anlegt (Update einer bestehenden Installation ohne 'users')
    ensure_dir /var/cache/polder/restic 2770 polder:polder
    ensure_dir /etc/polder/storageboxes.d 0750 root:polder
    [[ -x $REST_SERVER_BIN ]] && have=$("$REST_SERVER_BIN" --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -n 1 || true)
    if [[ "v${have#v}" != "$REST_SERVER_VERSION" ]]; then
        command -v go >/dev/null 2>&1 || die "$(msg inst_rest_server_setup_1)"
        info "$(msg inst_rest_server_setup_2 "$REST_SERVER_VERSION")"
        local gotmp
        # Auf der Platte (/var/tmp), nicht in /tmp: das ist auf Debian 13 ein tmpfs im RAM (Module + Cache ≈ 200 MB)
        gotmp=$(mktemp -d -p /var/tmp polder-rest-server-build.XXXXXX)
        mkdir -p "$gotmp/tmp"
        # Eigener GOPATH/Cache, kein Nachladen anderer Go-Versionen (GOTOOLCHAIN=local). Niedrige Priorität und
        # eigene Speichergrenze (wie polder-build-agent): der Build läuft neben dem Betrieb.
        if ! (cd "$gotmp" && HOME=$gotmp GOPATH=$gotmp/go GOCACHE=$gotmp/cache TMPDIR=$gotmp/tmp GOTOOLCHAIN=local \
            GOFLAGS=-trimpath GOBIN=/usr/local/bin \
            lowprio go install "github.com/restic/rest-server/cmd/rest-server@$REST_SERVER_VERSION"); then
            chmod -R u+w "$gotmp" 2>/dev/null || true
            rm -rf "$gotmp"
            die "$(msg inst_rest_server_setup_3)"
        fi
        # Der Go-Modul-Cache ist schreibgeschützt angelegt
        chmod -R u+w "$gotmp" 2>/dev/null || true
        rm -rf "$gotmp"
        chmod 0755 "$REST_SERVER_BIN"
        info "rest-server $("$REST_SERVER_BIN" --version 2>/dev/null | head -n 1) installiert"
        systemctl try-restart 'polder-rest-server@*' 2>/dev/null || true
    else
        info "$(msg inst_rest_server_setup_4 "$REST_SERVER_VERSION")"
    fi
    # Box 1: Repositories unter /mnt/storagebox/restic, Port 8101 (8100 + Box)
    local restic_dir=${RESTIC_REPO_DIR:-$DATA_MOUNT/restic}
    if [[ ! -f /etc/polder/rest-server-1.env ]]; then
        printf 'RESTIC_DIR=%s\nPORT=8101\n' "$restic_dir" > /etc/polder/rest-server-1.env
        chown root:polder /etc/polder/rest-server-1.env
        chmod 0640 /etc/polder/rest-server-1.env
    fi
    if [[ -n $RESTIC_REPO_DIR ]] || [[ $(lsb_mount_fstype "$DATA_MOUNT" || true) == @(cifs|fuse.rclone) ]] || [[ -f $DATA_MOUNT/.polder-mount-marker ]]; then
        runuser -u polder -- mkdir -p "$restic_dir" || warn "$(msg inst_rest_server_setup_5 "$restic_dir")"
    else
        warn "$(msg inst_rest_server_setup_6 "$restic_dir")"
    fi
    systemctl enable --now polder-rest-server@1.service || warn "$(msg inst_rest_server_setup_7)"
}

# ---------------------------------------------------------------------------
# Schritt: hardening
# ---------------------------------------------------------------------------
step_hardening() {
    step "$(msg inst_hardening_1)"

    # --- Zeit ---
    timedatectl set-timezone UTC
    if ! pkg_installed systemd-timesyncd && ! pkg_installed chrony && ! pkg_installed ntpsec; then
        DEBIAN_FRONTEND=noninteractive apt-get install -y systemd-timesyncd
    fi
    timedatectl set-ntp true 2>/dev/null || true
    info "Zeitzone UTC, Zeitsynchronisation aktiv"

    # --- nftables ---
    local ports
    ports=$(sshd -T 2>/dev/null | awk '$1 == "port" {print $2}' | sort -u | tr '\n' ' ')
    if [[ -n $ports && $ports != "22 " ]]; then
        die "sshd lauscht auf Port(s) ${ports}statt 22. Erst deploy/nftables/polder.nft anpassen, sonst sperrst du dich aus."
    fi
    install_file "$DEPLOY_DIR/nftables/polder.nft" /etc/nftables.d/polder.nft 0644 root:root
    if ! grep -q 'nftables.d' /etc/nftables.conf 2>/dev/null; then
        [[ -f /etc/nftables.conf ]] && cp -n /etc/nftables.conf /etc/nftables.conf.orig-polder
        printf '#!/usr/sbin/nft -f\n# Von Polder install.sh verwaltet. Eigene Regeln: /etc/nftables.d/*.nft\ninclude "/etc/nftables.d/*.nft"\n' > /etc/nftables.conf
    fi
    nft -c -f /etc/nftables.d/polder.nft
    nft -f /etc/nftables.d/polder.nft
    systemctl enable nftables >/dev/null 2>&1
    info "nftables aktiv (eingehend nur 22, 80, 443, ICMP)"

    # --- SSH ---
    local keys_found=0 kf
    for kf in /root/.ssh/authorized_keys /home/*/.ssh/authorized_keys; do
        [[ -s $kf ]] && keys_found=1
    done
    if (( ! keys_found )) && [[ ${POLDER_FORCE_SSH:-0} != 1 ]]; then
        warn "$(msg inst_hardening_2)"
    else
        install_file "$DEPLOY_DIR/ssh/polder-hardening.conf" /etc/ssh/sshd_config.d/00-polder-hardening.conf 0644 root:root
        sshd -t
        systemctl reload ssh
        if [[ $(sshd -T | awk '$1 == "passwordauthentication" {print $2}') != no ]]; then
            warn "$(msg inst_hardening_3)"
        else
            info "$(msg inst_hardening_4)"
        fi
    fi

    # --- fail2ban ---
    install_file "$DEPLOY_DIR/fail2ban/polder.local" /etc/fail2ban/jail.d/polder.local 0644 root:root
    systemctl enable fail2ban >/dev/null 2>&1
    systemctl restart fail2ban
    info "fail2ban aktiv (sshd, nginx-limit-req)"

    # --- unattended-upgrades ---
    install_file "$DEPLOY_DIR/apt/20auto-upgrades" /etc/apt/apt.conf.d/20auto-upgrades 0644 root:root
    install_file "$DEPLOY_DIR/apt/52polder-unattended-upgrades" /etc/apt/apt.conf.d/52polder-unattended-upgrades 0644 root:root
    systemctl enable --now apt-daily.timer apt-daily-upgrade.timer >/dev/null 2>&1 || true
    info "Automatische Sicherheitsupdates aktiv (ohne automatischen Neustart)"

    # --- logrotate ---
    install_file "$DEPLOY_DIR/logrotate/polder" /etc/logrotate.d/polder 0644 root:root
    logrotate -d /etc/logrotate.d/polder >/dev/null 2>&1 || warn "logrotate-Konfiguration meldet Probleme: logrotate -d /etc/logrotate.d/polder"
    info "$(msg inst_hardening_5)"

    # --- Journal begrenzen (kleine 40-GB-SSD) ---
    install_file "$DEPLOY_DIR/journald/polder.conf" /etc/systemd/journald.conf.d/polder.conf 0644 root:root
    (( CHANGED )) && systemctl restart systemd-journald
    info "Journal auf 500 MB begrenzt"

    # --- Swap (4 GB RAM: Puffer für ffmpeg/vips-Spitzen) ---
    local swap_mb=${POLDER_SWAP_MB:-2048}
    if (( swap_mb > 0 )) && [[ -z $(swapon --noheadings --show 2>/dev/null) ]]; then
        if [[ ! -e /swapfile ]]; then
            fallocate -l "${swap_mb}M" /swapfile 2>/dev/null || dd if=/dev/zero of=/swapfile bs=1M count="$swap_mb" status=none
            chmod 0600 /swapfile
            mkswap /swapfile >/dev/null
        fi
        swapon /swapfile
        grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
        printf 'vm.swappiness = 10\n' > /etc/sysctl.d/90-polder-swap.conf
        sysctl -q -p /etc/sysctl.d/90-polder-swap.conf || true
        info "$(msg inst_hardening_6 "${swap_mb}")"
    fi
}

# ---------------------------------------------------------------------------
# Schritt: backup
# ---------------------------------------------------------------------------
step_backup() {
    step "Backups (pgBackRest, Konfiguration)"
    pkg_installed pgbackrest || die "$(msg inst_backup_1)"
    if ((WANT_BACKUP_MOUNT)); then
        timeout 60 ls "$BACKUP_MOUNT_POINT" >/dev/null 2>&1 || true   # Automount auslösen (SMB)
        case $(lsb_mount_fstype "$BACKUP_MOUNT_POINT" || true) in
            cifs | fuse.rclone) ;;
            *) die "$(msg inst_backup_2 "$BACKUP_MOUNT_POINT")" ;;
        esac
    else
        [[ -d $BACKUP_TARGET ]] || die "$(msg inst_backup_3 "$BACKUP_TARGET")"
    fi
    local etc=/etc/postgresql/$PG_VERSION/main

    ensure_dir /etc/pgbackrest 0755 root:root
    ensure_dir /etc/pgbackrest/conf.d 0750 postgres:postgres
    ensure_dir /var/spool/pgbackrest 0750 postgres:postgres
    ensure_dir /var/log/pgbackrest 0750 postgres:postgres
    render_file "$DEPLOY_DIR/pgbackrest/pgbackrest.conf" /etc/pgbackrest/pgbackrest.conf 0640 root:postgres \
        "s|@PG_VERSION@|$PG_VERSION|g;s|@BACKUP_TARGET@|$BACKUP_TARGET|g"
    mkdir -p "$BACKUP_TARGET/pgbackrest" "$BACKUP_TARGET/config"

    # Passphrase des Repositorys: einmalig zufällig erzeugen
    local cipher=/etc/pgbackrest/conf.d/10-cipher.conf
    if [[ ! -f $cipher ]]; then
        local pass tmp
        pass=$(openssl rand -base64 48 | tr -d '\n')
        tmp=$(mktemp)
        printf '[global]\nrepo1-cipher-pass=%s\n' "$pass" > "$tmp"
        install_file "$tmp" "$cipher" 0600 postgres:postgres
        rm -f "$tmp"
        banner \
            "$(msg inst_pgb_banner_1)" \
            "" \
            "  $pass" \
            "" \
            "$(msg inst_pgb_banner_2)" \
            "$(msg inst_pgb_banner_3 "$cipher")" \
            "$(msg inst_pgb_banner_4)" \
            "$(msg inst_pgb_banner_5 "$cipher")"
    else
        chown postgres:postgres "$cipher"
        chmod 0600 "$cipher"
        info "$(msg inst_backup_4 "$cipher")"
    fi

    # WAL-Archivierung (benötigt Neustart, wenn archive_mode noch aus ist)
    render_file "$DEPLOY_DIR/postgresql/polder-archive.conf" "$etc/conf.d/91-polder-archive.conf" 0644 root:root \
        "s|@PG_VERSION@|$PG_VERSION|g"
    if (( CHANGED )) || [[ $(as_pg psql -tAc 'SHOW archive_mode') != on ]]; then
        systemctl restart "postgresql@$PG_VERSION-main"
        wait_for 30 pg_isready -q -h /var/run/postgresql || die "$(msg inst_backup_5)"
        info "$(msg inst_backup_6)"
    fi

    as_pg pgbackrest --stanza=polder stanza-create
    if as_pg pgbackrest --stanza=polder check; then
        info "$(msg inst_backup_7)"
    else
        warn "$(msg inst_backup_8)"
    fi
    if ! as_pg pgbackrest --stanza=polder --output=json info | jq -e '.[0].backup | length > 0' >/dev/null 2>&1; then
        info "Erste Vollsicherung …"
        as_pg pgbackrest --stanza=polder --type=full backup || warn "Erste Vollsicherung fehlgeschlagen"
    fi

    backup_timers
}

backup_timers() {
    [[ -f /etc/systemd/system/polder-pgbackrest-full.timer ]] || step_services
    systemctl enable --now polder-pgbackrest-full.timer polder-pgbackrest-diff.timer
    info "pgBackRest-Timer aktiv (voll So 03:15, diff Mo–Sa 03:15 UTC)"

    # Konfigurations-Backup (age)
    local rec=/etc/polder/backup-recipient.txt
    if [[ -n ${BACKUP_AGE_RECIPIENT:-} ]]; then
        local tmp
        tmp=$(mktemp)
        printf '%s\n' "$BACKUP_AGE_RECIPIENT" > "$tmp"
        install_file "$tmp" "$rec" 0640 root:polder
        rm -f "$tmp"
    fi
    if [[ -s $rec ]]; then
        systemctl enable --now polder-config-backup.timer
        if "$DEPLOY_DIR/bin/polder-config-backup"; then
            info "$(msg inst_backup_timers_1)"
        else
            warn "Konfigurations-Backup fehlgeschlagen – siehe Meldung oben"
        fi
    else
        warn "$(msg inst_backup_timers_2 "$rec")"
    fi
}

# ---------------------------------------------------------------------------
# Schritt: agent
# ---------------------------------------------------------------------------
step_agent() {
    step "$(msg inst_agent_1)"
    if ! pkg_installed golang-go; then
        DEBIAN_FRONTEND=noninteractive apt-get install -y golang-go
    fi
    chmod 0755 "$DEPLOY_DIR/bin/polder-build-clients" "$DEPLOY_DIR/bin/polder-build-agent"
    ln -sfn "$DEPLOY_DIR/bin/polder-build-clients" /usr/local/sbin/polder-build-clients
    ln -sfn "$DEPLOY_DIR/bin/polder-build-agent" /usr/local/sbin/polder-build-agent
    if [[ ! -f $APP_DIR/client/go.mod ]]; then
        warn "$(msg inst_agent_2 "$APP_DIR")"
        return
    fi
    [[ $(conf_get BUILD_ANDROID 0) == 1 ]] && step_clients android
    if "$DEPLOY_DIR/bin/polder-build-clients" --url "https://$DOMAIN"; then
        info "$(msg inst_agent_3 "$DOMAIN")"
    else
        warn "$(msg inst_agent_4)"
    fi
}

# Werkzeuge für die Client-Builds: NSIS (Windows-Installer); mit „android“ zusätzlich JDK, Android-SDK und ein
# eigener Signaturschlüssel dieser Installation (nie im Repository, /etc/polder/android, 0600 root).
# Platzbedarf Android: SDK ca. 1,5 GB, Gradle-Cache ca. 1–2 GB; Build ca. 3 GB Arbeitsspeicher.
step_clients() {
    local what=${1:-}
    step "$(msg inst_clients_1 "${what:+ ($what)}")"
    export DEBIAN_FRONTEND=noninteractive
    apt-get install -y --no-upgrade nsis golang-go jq unzip >/dev/null
    info "$(msg inst_clients_2)"
    [[ $what == android ]] || return 0
    local root=/opt/polder-build sdk=/opt/polder-build/android-sdk jdk
    jdk=$(apt-cache search --names-only '^openjdk-(21|17)-jdk-headless$' | awk '{print $1}' | sort -r | head -n 1)
    [[ -n $jdk ]] || die "Kein passendes JDK (openjdk-21/17-jdk-headless) in den Paketquellen"
    apt-get install -y --no-upgrade "$jdk" >/dev/null
    ensure_dir "$root" 0755 root:root
    if [[ ! -x $sdk/cmdline-tools/latest/bin/sdkmanager ]]; then
        local zip=commandlinetools-linux-11076708_latest.zip tmp
        tmp=$(mktemp -d)
        curl -fsSL --retry 3 -o "$tmp/$zip" "https://dl.google.com/android/repository/$zip" || die "$(msg inst_clients_3)"
        mkdir -p "$sdk/cmdline-tools"
        unzip -q "$tmp/$zip" -d "$tmp"
        rm -rf "$sdk/cmdline-tools/latest"
        mv "$tmp/cmdline-tools" "$sdk/cmdline-tools/latest"
        rm -rf "$tmp"
    fi
    info "$(msg inst_clients_4)"
    yes | "$sdk/cmdline-tools/latest/bin/sdkmanager" --sdk_root="$sdk" --licenses >/dev/null 2>&1 || true
    "$sdk/cmdline-tools/latest/bin/sdkmanager" --sdk_root="$sdk" "platforms;android-36" "build-tools;36.0.0" "platform-tools" >/dev/null \
        || die "$(msg inst_clients_5)"
    # Eigener Signaturschlüssel (einmalig): ohne ihn lassen sich Updates der App nicht installieren
    local kdir=/etc/polder/android ks=/etc/polder/android/release.jks props=/etc/polder/android/keystore.properties pass
    ensure_dir "$kdir" 0700 root:root
    if [[ ! -f $ks ]]; then
        pass=$(openssl rand -base64 33 | tr -dc 'A-Za-z0-9' | head -c 32)
        keytool -genkeypair -keystore "$ks" -storepass "$pass" -keypass "$pass" -alias polder -keyalg RSA -keysize 4096 \
            -validity 10000 -dname "CN=Polder ${DOMAIN:-}" >/dev/null 2>&1 || die "$(msg inst_clients_6)"
        printf 'storeFile=%s\nstorePassword=%s\nkeyAlias=polder\nkeyPassword=%s\n' "$ks" "$pass" "$pass" > "$props"
        chmod 0600 "$ks" "$props"
        banner "$(msg inst_android_banner_1 "$ks")" "" \
            "$(msg inst_android_banner_2 "$props")" \
            "$(msg inst_android_banner_3)" "" \
            "$(msg inst_android_banner_4)" \
            "  $(keytool -list -v -keystore "$ks" -storepass "$pass" -alias polder 2>/dev/null | awk '/SHA1:/{print $2; exit}')"
    else
        info "$(msg inst_clients_7 "$ks")"
    fi
    conf_set BUILD_ANDROID 1
}

# ---------------------------------------------------------------------------
# Checkliste
# ---------------------------------------------------------------------------
checklist() {
    local keyfile
    keyfile=$KEY_DIR/kek-$(env_get KEK_CURRENT_VERSION 1)
    printf '\n%s%s%s\n' "$C_BLU" "$(msg inst_check_title)" "$C_OFF"
    msgl inst_check_1 "$keyfile"
    msgl inst_check_1b
    msgl inst_check_2
    msgl inst_check_3a
    msgl inst_check_3b
    msgl inst_check_3c "$0"
    msgl inst_check_4
    msgl inst_check_5
    msgl inst_check_6
    msgl inst_check_7
    msgl inst_check_8
}

# Einrichtungs-Key erzeugen und anzeigen (Web-Einrichtung; auch bei Übernahme, solange sie nicht abgeschlossen ist)
step_setup_key() {
    [[ -x $SERVER_DIR/bin/polder ]] || die "$(msg inst_setup_key_1 "$SERVER_DIR")"
    local key
    if ! key=$(as_polder "$SERVER_DIR/bin/polder" setup:key --quiet 2>&1); then
        info "$(msg inst_setupkey_none "$key")"
        return 0
    fi
    banner \
        "$(msg inst_web_banner_1)" \
        "" \
        "$(msg inst_web_banner_2 "${DOMAIN:-<domain>}")" \
        "$(msg inst_web_banner_3)" \
        "" \
        "         $key" \
        "" \
        "$(msg inst_web_banner_4)" \
        "$(msg inst_web_banner_5 "$SERVER_DIR")"
}

# ---------------------------------------------------------------------------
# Hauptprogramm
# ---------------------------------------------------------------------------
usage() {
    sed -n '2,/^set -euo/p' "$0" | sed -e '/^set -euo/d' -e 's/^# \{0,1\}//'
}

main() {
    parse_install_options "$@"
    set -- "${INSTALL_ARGS[@]}"
    local cmd=${1:-help}
    case "$cmd" in
        help | -h | --help) usage; return ;;
    esac
    [[ $EUID -eq 0 ]] || die "$(msg must_be_root)"
    if [[ -r /etc/os-release ]] && ! grep -qE '^VERSION_CODENAME=(trixie|bookworm)' /etc/os-release; then
        warn "$(msg inst_os_warn)"
    fi
    exec 8>/run/polder-install.lock
    flock -n 8 || die "$(msg inst_already_running)"
    [[ $cmd == all || $cmd == configure ]] && step_configure
    resolve_storage_paths

    case "$cmd" in
        all)
            local s
            for s in packages users storage postgres app nginx tls services hardening backup agent; do
                "step_$s"
            done
            checklist
            step_setup_key
            ;;
        packages | users | storage | storagebox | postgres | app | nginx | tls | services | hardening | backup | agent)
            "step_$cmd"
            ;;
        configure)
            info "$(msg next_all "$0")"
            ;;
        modules)
            shift
            if [[ -n ${1:-} ]]; then
                MODULES=$(normalize_modules "$1") || die "$(msg invalid_modules "$1" "${MODULE_LIST// /, }")"
                conf_set MODULES "$MODULES"
            fi
            step_modules
            ;;
        setup-key)
            step_setup_key
            ;;
        clients)
            shift
            step_clients "${1:-}"
            ;;
        storage-migrate)
            shift
            step_storage_migrate "${1:-sftp}"
            ;;
        import-mount)
            step_import_mount
            ;;
        rclone)
            step "rclone"
            rclone_setup
            ;;
        keys)
            shift
            step_keys "${1:-ensure}"
            ;;
        checklist)
            checklist
            ;;
        *)
            usage
            die "$(msg unknown_step "$cmd")"
            ;;
    esac
}

main "$@"
