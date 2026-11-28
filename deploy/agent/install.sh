#!/usr/bin/env bash
# Polder Agent - installation on Linux servers (Debian/Ubuntu) / Installation auf Linux-Servern
#
# Output language: LC_ALL / LC_MESSAGES / LANG (de* = Deutsch, otherwise English), or --lang en|de.
# Ausgabesprache: LC_ALL / LC_MESSAGES / LANG (de* = Deutsch, sonst Englisch) oder --lang en|de.
#
# Aufruf (als root):
#   curl -fsSL @POLDER_SERVER_URL@/agent/install.sh | sudo bash
#   curl -fsSL @POLDER_SERVER_URL@/agent/install.sh | sudo bash -s -- --name "Webserver 1"
#
# Ablauf: restic + ca-certificates installieren (apt), polder-agent vom Polder-Server laden und
# die Prüfsumme prüfen, nach /usr/local/bin installieren, Gerät koppeln (Code erscheint hier
# im Terminal), systemd-Dienst einrichten, Status anzeigen.
# Erneut ausführen = Update (Kopplung und Einstellungen bleiben erhalten).
#
# Optionen:
#   --server URL   Polder-Server (Standard: der Server, von dem dieses Skript stammt)
#   --name NAME    Gerätename bei der Kopplung (Standard: Rechnername)
#   --no-pair      nicht koppeln (später: polder-agent pair)
#   --no-service   keinen Dienst einrichten
#   --lang en|de   Sprache der Ausgaben (Standard: nach LANG, sonst Englisch)
set -euo pipefail

SERVER=${POLDER_SERVER:-@POLDER_SERVER_URL@}
case $SERVER in @*@) SERVER="" ;; esac   # nicht eingesetzt (polder-build-clients): --server bzw. POLDER_SERVER nötig
DEVICE_NAME=""
PAIR=1
SERVICE=1
MIN_RESTIC=0.17.0
# 0.18.1: 0.18.0 kann Datenbank-Dumps nicht unter /luma-db/… speichern (restic #5324)
RESTIC_RELEASE=0.18.1
BIN=/usr/local/bin/polder-agent

if [[ -t 1 ]]; then
    C_RED=$'\e[31m'; C_GRN=$'\e[32m'; C_YEL=$'\e[33m'; C_BLU=$'\e[1;36m'; C_OFF=$'\e[0m'
else
    C_RED=''; C_GRN=''; C_YEL=''; C_BLU=''; C_OFF=''
fi
# Sprache der Ausgaben: LC_ALL/LC_MESSAGES/LANG, Standard Englisch; --lang überschreibt
L=en
case "${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}" in de* | DE*) L=de ;; esac
# msg 'English (printf-Format)' 'Deutsch (printf-Format)' [Argumente]
msg() {
    local f=$1
    [[ $L == de ]] && f=$2
    shift 2
    # shellcheck disable=SC2059
    printf "$f" "$@"
}
info() { printf '%s[ ok ]%s %s\n' "$C_GRN" "$C_OFF" "$*"; }
step() { printf '\n%s==> %s%s\n' "$C_BLU" "$*" "$C_OFF"; }
warn() { printf '%s[warn]%s %s\n' "$C_YEL" "$C_OFF" "$*" >&2; }
die()  { printf '%s[%s]%s %s\n' "$C_RED" "$(msg ERROR FEHLER)" "$C_OFF" "$*" >&2; exit 1; }

usage() {
    if [[ $L == de ]]; then
        cat <<'USAGE'
Polder Agent – Installation auf Linux-Servern (Debian/Ubuntu)

Aufruf (als root):
  curl -fsSL SERVER/agent/install.sh | sudo bash
  curl -fsSL SERVER/agent/install.sh | sudo bash -s -- --name "Webserver 1"

Optionen:
  --server URL   Polder-Server (Standard: der Server, von dem dieses Skript stammt)
  --name NAME    Gerätename bei der Kopplung (Standard: Rechnername)
  --no-pair      nicht koppeln (später: polder-agent pair)
  --no-service   keinen Dienst einrichten
  --lang en|de   Sprache der Ausgaben (Standard: nach LANG, sonst Englisch)
Erneut ausführen = Update (Kopplung und Einstellungen bleiben erhalten).
USAGE
    else
        cat <<'USAGE'
Polder Agent - installation on Linux servers (Debian/Ubuntu)

Usage (as root):
  curl -fsSL SERVER/agent/install.sh | sudo bash
  curl -fsSL SERVER/agent/install.sh | sudo bash -s -- --name "Web server 1"

Options:
  --server URL   Polder server (default: the server this script came from)
  --name NAME    Device name used when pairing (default: host name)
  --no-pair      do not pair (later: polder-agent pair)
  --no-service   do not set up a service
  --lang en|de   Language of the output (default: by LANG, otherwise English)
Running it again = update (pairing and settings are kept).
USAGE
    fi
}

# --lang vorab lesen, damit auch die Meldungen zu den übrigen Optionen übersetzt sind
prev=""
for a in "$@"; do
    [[ $prev == --lang ]] && case $a in de | de_* | de-*) L=de ;; en | en_* | en-*) L=en ;; esac
    case $a in --lang=de*) L=de ;; --lang=en*) L=en ;; esac
    prev=$a
done

while [[ $# -gt 0 ]]; do
    case $1 in
        --server) SERVER=${2:?$(msg "--server needs a URL" "--server braucht eine URL")}; shift 2 ;;
        --name) DEVICE_NAME=${2:?$(msg "--name needs a name" "--name braucht einen Namen")}; shift 2 ;;
        --no-pair) PAIR=0; shift ;;
        --no-service) SERVICE=0; shift ;;
        --lang) shift 2 ;; # bereits ausgewertet
        --lang=*) shift ;;
        -h | --help) usage; exit 0 ;;
        *) die "$(msg "Unknown option: %s" "Unbekannte Option: %s" "$1")" ;;
    esac
done
SERVER=${SERVER%/}
[[ -n $SERVER ]] || die "$(msg "Server address missing: --server https://polder.example.org (or download the script from your own server)" "Server-Adresse fehlt: --server https://polder.example.org (bzw. das Skript vom eigenen Server laden)")"


[[ $EUID -eq 0 ]] || die "$(msg "Please run as root (... | sudo bash)." "Bitte als root ausführen (… | sudo bash).")"
[[ $(uname -s) == Linux ]] || die "$(msg "This script is for Linux only. Windows/macOS: use the installer from the web app (Devices & backups)." "Dieses Skript ist nur für Linux. Windows/macOS: Installer aus dem Web (Geräte & Backups).")"

# --- System prüfen -------------------------------------------------------------------
# /etc/os-release setzt u. a. NAME, VERSION, ID – deshalb heißt der Gerätename hier DEVICE_NAME
. /etc/os-release 2>/dev/null || true
case " ${ID:-} ${ID_LIKE:-} " in
    *" debian "* | *" ubuntu "*) DEBIAN=1 ;;
    *) DEBIAN=0 ;;
esac
if ((DEBIAN)); then
    info "$(msg "System: %s" "System: %s" "${PRETTY_NAME:-Debian/Ubuntu}")"
else
    warn "$(msg "System %s is not Debian/Ubuntu - please install restic yourself (at least %s)." "System %s ist kein Debian/Ubuntu – restic bitte selbst installieren (mindestens %s)." "${PRETTY_NAME:-unknown}" "$MIN_RESTIC")"
fi

case $(uname -m) in
    x86_64 | amd64) ARCH=amd64 ;;
    aarch64 | arm64) ARCH=arm64 ;;
    *) die "$(msg "Processor %s is not supported (amd64 and arm64 only)." "Prozessor %s wird nicht unterstützt (nur amd64 und arm64)." "$(uname -m)")" ;;
esac

# --- Pakete ---------------------------------------------------------------------------
version_ge() { [[ $(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n1) == "$2" ]]; }
restic_version() { restic version 2>/dev/null | awk '{print $2}'; }

if ((DEBIAN)); then
    # Nur fehlende Pakete installieren, vorhandene nie aktualisieren (--no-upgrade): ein Upgrade von
    # ca-certificates/curl zöge z. B. openssl nach, und needrestart startete Dienste mit Kundenverkehr neu
    # (NEEDRESTART_MODE=l: nur auflisten). Eingabe aus /dev/null – bei „curl … | bash“ ist stdin das Skript.
    step "$(msg "Checking packages (restic, ca-certificates, curl, bzip2)" "Pakete prüfen (restic, ca-certificates, curl, bzip2)")"
    export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l
    MISSING=()
    for p in restic ca-certificates curl bzip2; do
        dpkg-query -W -f='${Status}' "$p" 2>/dev/null | grep -q 'install ok installed' || MISSING+=("$p")
    done
    if ((${#MISSING[@]})); then
        apt-get update -qq </dev/null
        apt-get install -y -qq --no-upgrade --no-install-recommends \
            -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "${MISSING[@]}" </dev/null >/dev/null
        info "$(msg "Installed: %s" "Installiert: %s" "${MISSING[*]}")"
    else
        info "$(msg "Packages present (no change)" "Pakete vorhanden (keine Änderung)")"
    fi
fi
command -v curl >/dev/null || die "$(msg "curl is missing." "curl fehlt.")"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

# Offizielle restic-Version (z. B. für Ubuntu 24.04 mit restic 0.16) nach /usr/local/bin –
# geprüft gegen die SHA256SUMS derselben Veröffentlichung.
install_restic_release() {
    local f=restic_${RESTIC_RELEASE}_linux_$ARCH.bz2
    local base=https://github.com/restic/restic/releases/download/v$RESTIC_RELEASE
    command -v bunzip2 >/dev/null || return 1
    curl -fsSL --retry 4 --retry-delay 3 --retry-all-errors --proto '=https' --proto-redir '=https' -o "$TMP/$f" "$base/$f" || return 1
    curl -fsSL --retry 4 --retry-delay 3 --retry-all-errors --proto '=https' --proto-redir '=https' -o "$TMP/SHA256SUMS" "$base/SHA256SUMS" || return 1
    (cd "$TMP" && grep " \*\{0,1\}$f\$" SHA256SUMS | sed 's/ \*/  /' | sha256sum -c --status) || return 1
    bunzip2 -c "$TMP/$f" > "$TMP/restic" || return 1
    install -m 0755 -o root -g root "$TMP/restic" /usr/local/bin/restic
    hash -r
}

[[ -x /usr/local/bin/restic ]] && PATH=/usr/local/bin:$PATH
RV=$(restic_version || true)
if ! version_ge "${RV:-0}" "$MIN_RESTIC"; then
    warn "$(msg "restic %s is too old (at least %s needed) - downloading restic %s from GitHub ..." "restic %s ist zu alt (mindestens %s) – lade restic %s von GitHub …" "${RV:-?}" "$MIN_RESTIC" "$RESTIC_RELEASE")"
    if install_restic_release && version_ge "$(restic_version)" "$MIN_RESTIC"; then
        info "$(msg "restic %s installed to /usr/local/bin" "restic %s nach /usr/local/bin installiert" "$(restic_version)")"
    else
        die "$(msg "restic %s is too old. Please install restic >= %s (https://github.com/restic/restic/releases) and run the script again." "restic %s ist zu alt. Bitte restic ≥ %s installieren (https://github.com/restic/restic/releases) und das Skript erneut ausführen." "${RV:-?}" "$MIN_RESTIC")"
    fi
fi
if [[ "$(restic_version)" == "0.18.0" ]]; then
    # z. B. Debian 13: Datenbank-Dumps brauchen Ordner in --stdin-filename (erst wieder ab 0.18.1)
    warn "$(msg "restic 0.18.0 stores database dumps only under fallback names - downloading restic %s from GitHub ..." "restic 0.18.0 speichert Datenbank-Dumps nur unter Ausweichnamen – lade restic %s von GitHub …" "$RESTIC_RELEASE")"
    install_restic_release || warn "$(msg "restic %s could not be installed - database dumps continue with fallback names." "restic %s nicht installierbar – Datenbank-Dumps laufen mit Ausweichnamen weiter." "$RESTIC_RELEASE")"
fi
info "restic $(restic_version) ($(command -v restic))"

# --- polder-agent laden und prüfen ------------------------------------------------------
step "$(msg "Downloading polder-agent (%s)" "polder-agent laden (%s)" "$SERVER")"
FILE=polder-agent-linux-$ARCH
# Programm (läuft als root) und Prüfsumme nur über https, auch nach Weiterleitungen; http nur, wenn
# --server ausdrücklich http:// angibt (Entwicklung) – dann schützt die Prüfsumme nicht vor Manipulation.
PROTO='=https'
if [[ $SERVER == http://* ]]; then
    warn "$(msg "Server without https - the program and checksum can be altered in transit." "Server ohne https – Programm und Prüfsumme können unterwegs verändert werden.")"
    PROTO='=https,http'
fi
curl -fsSL --proto "$PROTO" --proto-redir "$PROTO" -o "$TMP/$FILE" "$SERVER/agent/$FILE" || die "$(msg "Download of %s failed." "Download von %s fehlgeschlagen." "$SERVER/agent/$FILE")"
curl -fsSL --proto "$PROTO" --proto-redir "$PROTO" -o "$TMP/$FILE.sha256" "$SERVER/agent/$FILE.sha256" || die "$(msg "Checksum could not be downloaded." "Prüfsumme nicht ladbar.")"
# Prüfsumme ausdrücklich für diese Datei vergleichen (sha256sum -c prüfte die Datei, die in der
# .sha256-Datei steht – nicht zwingend $FILE)
WANT=$(awk 'NR==1 {print tolower($1)}' "$TMP/$FILE.sha256")
GOT=$(sha256sum "$TMP/$FILE" | awk '{print $1}')
[[ $WANT =~ ^[0-9a-f]{64}$ && $WANT == "$GOT" ]] || die "$(msg "Checksum does not match - download damaged or tampered with." "Prüfsumme stimmt nicht – Download beschädigt oder manipuliert.")"
info "$(msg "Checksum OK" "Prüfsumme in Ordnung")"

UPDATE=0
[[ -x $BIN ]] && UPDATE=1
install -m 0755 -o root -g root "$TMP/$FILE" "$BIN.new"
mv -f "$BIN.new" "$BIN"
# Hinweise zu Drittkomponenten (vom Server mitgeliefert; fehlen sie bei einem älteren Server, ist das kein Fehler)
if curl -fsSL --proto "$PROTO" --proto-redir "$PROTO" -o "$TMP/THIRD_PARTY_NOTICES.txt" "$SERVER/agent/THIRD_PARTY_NOTICES.txt" 2>/dev/null; then
    install -d -m 0755 /usr/share/doc/polder-agent
    install -m 0644 -o root -g root "$TMP/THIRD_PARTY_NOTICES.txt" /usr/share/doc/polder-agent/THIRD_PARTY_NOTICES.txt
fi
info "$(msg "Installed: %s" "Installiert: %s" "$("$BIN" version --lang="$L" | head -n1)")"

# --- Koppeln --------------------------------------------------------------------------
if ((PAIR)); then
    step "$(msg "Pairing the device" "Gerät koppeln")"
    args=(pair --server "$SERVER" --no-browser --lang "$L")
    [[ -n $DEVICE_NAME ]] && args+=(--name "$DEVICE_NAME")
    # Ist das Gerät schon gekoppelt, meldet polder-agent das nur (Update).
    "$BIN" "${args[@]}" </dev/null || die "$(msg "Pairing failed - try again: polder-agent pair --server %s" "Kopplung fehlgeschlagen – erneut versuchen: polder-agent pair --server %s" "$SERVER")"
fi

# --- Dienst ---------------------------------------------------------------------------
if ((SERVICE)); then
    step "$(msg "Setting up the service (systemd)" "Dienst einrichten (systemd)")"
    "$BIN" install-service --lang "$L" </dev/null
fi

step "$(msg "Status" "Status")"
sleep 2
"$BIN" status --lang "$L" </dev/null || true

printf '\n'
if ((UPDATE)); then
    info "$(msg "Update complete." "Update abgeschlossen.")"
else
    info "$(msg "Installation complete." "Installation abgeschlossen.")"
fi
if [[ $L == de ]]; then
    cat <<'EOF'

  Nützliche Befehle:
    polder-agent status                    Zustand anzeigen
    polder-agent backup --wait             jetzt sichern
    polder-agent snapshots                 Sicherungsstände
    polder-agent restore --time "YYYY-MM-DD HH:MM" --path /etc --target /root/restore
    journalctl -u polder-agent -f          Protokoll des Dienstes

  Einstellungen (Zeitplan, Ausschlüsse, Upload-Limit) im Web unter „Geräte & Backups“.
  Die erste Sicherung startet, sobald du die Einstellungen im Web bestätigt hast (neu gekoppelte
  Server: „Sicherung aktivieren“ am Gerät) – vorher Zeitfenster (für Server mit Kundenverkehr nachts), Auswahl,
  Ausschlüsse (z. B. Kartenkacheln, Caches, Plesk-Dumps) und Datenbanken prüfen. Die erste Sicherung
  liest alle Daten einmal. Manuell sichern geht jederzeit: polder-agent backup. Der Dienst läuft mit niedriger Priorität
  (höchstens die Hälfte der Kerne, 40 % RAM, Upload ohne Web-Limit 20 MiB/s) und wartet bei hoher Last;
  ändern: systemctl edit polder-agent bzw. „limits“ in /etc/polder-agent/config.json (BETRIEB.md 15.5).
EOF
else
    cat <<'EOF'

  Useful commands:
    polder-agent status                    show the state
    polder-agent backup --wait             back up now
    polder-agent snapshots                 list snapshots
    polder-agent restore --time "YYYY-MM-DD HH:MM" --path /etc --target /root/restore
    journalctl -u polder-agent -f          service log

  Settings (schedule, exclusions, upload limit) are in the web app under "Devices & backups".
  The first backup starts once you have confirmed the settings in the web app (newly paired
  servers: "Activate backup" on the device) - first check the time window (at night for servers with
  customer traffic), selection, exclusions (e.g. map tiles, caches, Plesk dumps) and databases. The first
  backup reads all data once. You can back up manually at any time: polder-agent backup. The service runs
  at low priority (at most half of the cores, 40 % RAM, upload without a web limit 20 MiB/s) and waits
  under high load; change this with: systemctl edit polder-agent or "limits" in /etc/polder-agent/config.json (BETRIEB.md 15.5).
EOF
fi
