# shellcheck shell=bash
# Polder – gemeinsame Funktionen für die Storage-Box-Mounts (SMB per Kernel-CIFS oder SFTP per rclone/FUSE).
# Wird eingebunden (source) von install.sh, polder-storage-add, polder-storage-watchdog und polder-healthcheck.
#
# SFTP-Transport (Standard, docs/BETRIEB.md „Storage Box per SFTP (rclone)“):
#   - je Mount ein Dienst polder-storagebox@<instanz>.service (rclone mount, Type=notify)
#   - Konfiguration je Instanz: /etc/polder/rclone/<instanz>.env (Vorlagen: deploy/rclone/<rolle>.env)
#   - SSH-Schlüssel je Sub-Account: /etc/polder/storagebox-<benutzer>.key (0600 root)
#   - Host-Schlüssel der Boxen: /etc/polder/storagebox.known_hosts (beim Einrichten abgeglichen)
# Instanzen: data, verify, backup (Box 1), box<N>, verify-box<N> (weitere Boxen), import (optional).
#
# Alle Funktionen tragen das Präfix lsb_; sie geben Fehler über den Rückgabewert zurück und brechen nie ab.

LSB_RCLONE_DIR=${POLDER_RCLONE_DIR:-/etc/polder/rclone}
LSB_KNOWN_HOSTS=${POLDER_STORAGEBOX_KNOWN_HOSTS:-/etc/polder/storagebox.known_hosts}
LSB_KEY_DIR=${POLDER_STORAGEBOX_KEY_DIR:-/etc/polder}
LSB_RCLONE_BIN=${POLDER_RCLONE_BIN:-/usr/local/bin/rclone}
LSB_STATE_DIR=${POLDER_STATE_DIR:-/run/polder}
# Port 23 = erweiterter SSH-Dienst der Storage Box (SFTP und eingeschränkte Shell mit df/md5sum, install-ssh-key)
LSB_SFTP_PORT=${POLDER_STORAGEBOX_SFTP_PORT:-23}
# Mindestversion: --sftp-connections und --direct-io gibt es erst ab 1.67 (genutzt von install.sh/Healthcheck)
# shellcheck disable=SC2034
LSB_RCLONE_MIN=1.67.0

# Unit und Konfigurationsdatei einer Instanz
lsb_unit() { printf 'polder-storagebox@%s.service' "$1"; }
lsb_env_file() { printf '%s/%s.env' "$LSB_RCLONE_DIR" "$1"; }
# Läuft diese Instanz per SFTP (rclone)? Maßgeblich ist, ob ihre Konfiguration existiert.
lsb_is_sftp() { [[ -f $(lsb_env_file "$1") ]]; }

# Wert aus einer KEY=VALUE-Datei lesen, ohne sie zu sourcen (Anführungszeichen werden entfernt)
lsb_conf_get() {
    local file=$1 key=$2 default=${3:-} line val
    line=$(grep -E "^${key}=" "$file" 2>/dev/null | tail -n 1 || true)
    if [[ -z $line ]]; then
        printf '%s' "$default"
        return
    fi
    val=${line#*=}; val=${val%\"}; val=${val#\"}; val=${val%\'}; val=${val#\'}
    printf '%s' "${val:-$default}"
}

# ---------------------------------------------------------------------------
# Mounts – nur über /proc/self/mountinfo, nie per stat/findmnt auf den Pfad selbst:
# ein hängender Mount würde sonst auch die Prüfung blockieren.
# ---------------------------------------------------------------------------
# Oberste mountinfo-Zeile für genau diesen Mountpunkt (bei Automount liegt der echte Mount über autofs)
lsb_mountinfo_line() {
    local esc=$1
    esc=${esc//\\/\\134}; esc=${esc// /\\040}
    LSB_MP=$esc awk '$5 == ENVIRON["LSB_MP"] { line = $0 } END { if (line != "") print line }' /proc/self/mountinfo 2>/dev/null
}

# Dateisystemtyp des obersten Mounts (cifs, fuse.rclone, autofs …); Rückgabe 1 = nichts eingebunden
lsb_mount_fstype() {
    local l
    l=$(lsb_mountinfo_line "$1")
    [[ -n $l ]] || return 1
    l=${l#* - }
    printf '%s\n' "${l%% *}"
}

# Gerätenummer major:minor des obersten Mounts (bei FUSE = Verbindung unter /sys/fs/fuse/connections/<minor>)
lsb_mount_devid() {
    local l
    l=$(lsb_mountinfo_line "$1")
    [[ -n $l ]] || return 1
    awk '{print $3}' <<< "$l"
}

# Mount-Optionen (Mount- und Superblock-Optionen, durch Komma getrennt)
lsb_mount_options() {
    local l super
    l=$(lsb_mountinfo_line "$1")
    [[ -n $l ]] || return 1
    super=${l#* - }; super=${super#* }; super=${super#* }
    printf '%s,%s\n' "$(awk '{print $6}' <<< "$l")" "$super"
}

# Zustand eines Prozesses (R, S, D, Z …) oder leer, wenn es ihn nicht gibt
lsb_proc_state() {
    local rest
    { read -r rest < "/proc/$1/stat"; } 2>/dev/null || return 0
    rest=${rest##*) }
    printf '%s' "${rest%% *}"
}

# lsb_probe SCHLÜSSEL DATEI SEKUNDEN
# Liest den Anfang der Datei in einem Hintergrundprozess und wartet höchstens SEKUNDEN.
#   0 = lesbar   1 = Fehler oder Zeitüberschreitung   2 = Leseprozess hängt (Zustand D, nicht abbrechbar)
# Hängt ein früherer Test mit demselben Schlüssel noch, wird kein neuer gestartet (Rückgabe 2): so stapeln
# sich bei einem hängenden Kernel-Mount keine Prozesse.
lsb_probe() {
    local key=$1 file=$2 secs=$3 pidf pid st i rc
    pidf=$LSB_STATE_DIR/probe-$key.pid
    if [[ -r $pidf ]]; then
        pid=$(<"$pidf")
        if [[ $pid =~ ^[0-9]+$ && -r /proc/$pid/comm && $(< "/proc/$pid/comm") == head ]]; then
            st=$(lsb_proc_state "$pid")
            if [[ -n $st && $st != Z ]]; then
                return 2
            fi
        fi
        rm -f "$pidf"
    fi
    head -c 64 -- "$file" >/dev/null 2>&1 &
    pid=$!
    for ((i = 0; i < secs * 10; i++)); do
        st=$(lsb_proc_state "$pid")
        if [[ -z $st || $st == Z ]]; then
            wait "$pid" 2>/dev/null
            rc=$?
            ((rc == 0)) && return 0
            return 1
        fi
        sleep 0.1
    done
    kill -KILL "$pid" 2>/dev/null
    sleep 0.5
    st=$(lsb_proc_state "$pid")
    if [[ -n $st && $st != Z ]]; then
        mkdir -p "$LSB_STATE_DIR" 2>/dev/null
        printf '%s\n' "$pid" > "$pidf" 2>/dev/null
        # aus der Jobliste nehmen: kein „Killed“ im Journal, wenn er später endet
        disown "$pid" 2>/dev/null
        return 2
    fi
    wait "$pid" 2>/dev/null
    return 1
}

# Prozesse im Zustand D (nicht unterbrechbar), die an der Storage Box hängen. Ausgabe je Zeile: PID KOMMANDO WCHAN
#   lsb_hung_procs smb|sftp|all [MOUNTPUNKT…]
# smb:  mount.cifs bzw. Wartestellen im cifs-Modul; sftp: Wartestellen in FUSE; zusätzlich jeder Prozess im
# Zustand D, dessen Arbeitsverzeichnis unter einem der Mountpunkte liegt.
lsb_hung_procs() {
    local kind=${1:-all} d pid rest st comm wchan cwd mp hit
    shift || true
    for d in /proc/[0-9]*; do
        { read -r rest < "$d/stat"; } 2>/dev/null || continue
        st=${rest##*) }; st=${st%% *}
        [[ $st == D ]] || continue
        pid=${d#/proc/}
        comm=${rest#*(}; comm=${comm%)*}
        wchan=$(cat "$d/wchan" 2>/dev/null || true)
        hit=0
        case $kind in
            smb) [[ $comm == mount.cifs || $wchan =~ (cifs|smb|wait_for_response|compound_send_recv) ]] && hit=1 ;;
            sftp | fuse) [[ $comm == fusermount* || $wchan =~ (fuse|request_wait_answer) ]] && hit=1 ;;
            *) hit=1 ;;
        esac
        if ((!hit && $# > 0)); then
            cwd=$(readlink "$d/cwd" 2>/dev/null || true)
            for mp in "$@"; do
                [[ -n $cwd && ($cwd == "$mp" || $cwd == "$mp"/*) ]] && hit=1
            done
        fi
        ((hit)) && printf '%s %s %s\n' "$pid" "$comm" "${wchan:-?}"
    done
    return 0
}

# FUSE-Verbindung eines rclone-Mounts abbrechen: alle hängenden Zugriffe enden sofort mit einem Fehler
# (ENOTCONN), ohne Neustart. Nur für fuse.rclone – nie für andere Dateisysteme.
lsb_fuse_abort() {
    local mp=$1 dev minor
    [[ $(lsb_mount_fstype "$mp") == fuse.rclone ]] || return 1
    dev=$(lsb_mount_devid "$mp") || return 1
    minor=${dev#*:}
    [[ $minor =~ ^[0-9]+$ ]] || return 1
    if [[ ! -e /sys/fs/fuse/connections/$minor ]]; then
        mount -t fusectl fusectl /sys/fs/fuse/connections 2>/dev/null || true
    fi
    [[ -w /sys/fs/fuse/connections/$minor/abort ]] || return 1
    printf '1\n' > "/sys/fs/fuse/connections/$minor/abort"
}

# ---------------------------------------------------------------------------
# rclone
# ---------------------------------------------------------------------------
# Versionsvergleich a.b.c >= x.y.z
lsb_version_ge() {
    [[ $(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n 1) == "$2" ]]
}

# Version (x.y.z) des rclone-Programms oder leer
lsb_rclone_version() {
    local bin=${1:-$LSB_RCLONE_BIN}
    [[ -x $bin ]] || return 0
    "$bin" version 2>/dev/null | head -n 1 | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -n 1 || true
}

# rclone mit der Konfiguration einer Instanz ausführen (ohne Konfigurationsdatei, alles über RCLONE_*-Variablen).
#   lsb_rclone_env INSTANZ BEFEHL [ARGUMENTE…]  – die Pfadangabe :sftp:<REMOTE_PATH> ergänzt der Aufrufer
lsb_rclone_env() {
    local inst=$1 envf
    shift
    envf=$(lsb_env_file "$inst")
    [[ -r $envf ]] || return 1
    (
        set -a
        # shellcheck disable=SC1090
        . "$envf"
        set +a
        exec "$LSB_RCLONE_BIN" "$@" --config=/dev/null --sftp-shell-type=unix --contimeout=20s --timeout=60s --low-level-retries=2
    )
}

# Belegung über rclone about (SFTP statvfs bzw. df über SSH) als JSON in eine Datei schreiben (atomar).
# Der Speicherpool (PHP) liest sie statt statvfs auf dem FUSE-Mount, siehe StoragePool::measure().
lsb_write_usage() {
    local inst=$1 out=$2 remote tmp
    remote=":sftp:$(lsb_conf_get "$(lsb_env_file "$inst")" REMOTE_PATH)"
    tmp="$out.tmp.$$"
    if timeout -k 5 90 bash -c 'source "$1"; lsb_rclone_env "$2" about "$3" --json' _ "${BASH_SOURCE[0]}" "$inst" "$remote" > "$tmp" 2>/dev/null \
        && grep -q '"total"' "$tmp"; then
        chmod 0644 "$tmp"
        mv -f "$tmp" "$out"
        return 0
    fi
    rm -f "$tmp"
    return 1
}

# ---------------------------------------------------------------------------
# SSH-Schlüssel und Host-Schlüssel (Einrichtung, nur install.sh / polder-storage-add)
# ---------------------------------------------------------------------------
lsb_key_file() { printf '%s/storagebox-%s.key' "$LSB_KEY_DIR" "$1"; }

# Schlüsselpaar für einen Sub-Account anlegen (ed25519, ohne Passphrase, 0600 root), falls es fehlt
lsb_ensure_key() {
    local user=$1 key
    key=$(lsb_key_file "$user")
    if [[ ! -f $key ]]; then
        ssh-keygen -q -t ed25519 -N '' -C "polder-$(hostname -s)-$user" -f "$key" || return 1
    fi
    chown root:root "$key" "$key.pub"
    chmod 0600 "$key"
    chmod 0644 "$key.pub"
}

# Host-Schlüssel der Box (Port 23) holen, Fingerabdrücke abgleichen und in die known_hosts-Datei eintragen.
# Abgleich: STORAGEBOX_HOSTKEY_SHA256 (Liste „SHA256:…“, durch Leerzeichen/Komma getrennt; einer muss passen)
# oder – mit Terminal – Bestätigung nach Vergleich mit den Angaben von Hetzner. Ohne beides: Abbruch.
# Ein bereits eingetragener Host wird nicht erneut abgefragt (geänderte Schlüssel fallen beim Verbinden auf).
lsb_known_hosts_add() {
    local host=$1 entry tmp fps fp want ok=0 answer
    entry="[$host]:$LSB_SFTP_PORT"
    if [[ -f $LSB_KNOWN_HOSTS ]] && ssh-keygen -F "$entry" -f "$LSB_KNOWN_HOSTS" >/dev/null 2>&1; then
        return 0
    fi
    tmp=$(mktemp)
    if ! ssh-keyscan -T 15 -p "$LSB_SFTP_PORT" -t ed25519,ecdsa,rsa "$host" > "$tmp" 2>/dev/null || [[ ! -s $tmp ]]; then
        rm -f "$tmp"
        printf 'Host-Schlüssel von %s (Port %s) nicht abrufbar – SSH beim Sub-Account aktiv? Port 23 erreichbar?\n' "$host" "$LSB_SFTP_PORT" >&2
        return 1
    fi
    fps=$(ssh-keygen -lf "$tmp" 2>/dev/null | awk '{print $2 " " $NF}')
    printf 'Host-Schlüssel von %s:\n%s\n' "$entry" "$(sed 's/^/    /' <<< "$fps")" >&2
    if [[ -n ${STORAGEBOX_HOSTKEY_SHA256:-} ]]; then
        for want in ${STORAGEBOX_HOSTKEY_SHA256//,/ }; do
            while read -r fp _; do
                [[ $fp == "$want" ]] && ok=1
            done <<< "$fps"
        done
        if ((!ok)); then
            rm -f "$tmp"
            printf 'Kein Fingerabdruck stimmt mit STORAGEBOX_HOSTKEY_SHA256 überein – Abbruch (Angriff oder falscher Host?).\n' >&2
            return 1
        fi
    elif [[ ${POLDER_ASSUME_YES:-0} != 1 && -t 0 ]]; then
        read -r -p "Stimmen diese Fingerabdrücke mit den Angaben von Hetzner überein (Hetzner Docs: Storage Box, SSH-Host-Keys)? [j/N] " answer
        if [[ ! $answer =~ ^[jJyY]$ ]]; then
            rm -f "$tmp"
            return 1
        fi
    else
        rm -f "$tmp"
        printf 'Host-Schlüssel nicht bestätigt: STORAGEBOX_HOSTKEY_SHA256 setzen oder interaktiv ausführen.\n' >&2
        return 1
    fi
    touch "$LSB_KNOWN_HOSTS"
    ssh-keygen -R "$entry" -f "$LSB_KNOWN_HOSTS" >/dev/null 2>&1 || true
    rm -f "$LSB_KNOWN_HOSTS.old"
    cat "$tmp" >> "$LSB_KNOWN_HOSTS"
    rm -f "$tmp"
    chown root:root "$LSB_KNOWN_HOSTS"
    chmod 0644 "$LSB_KNOWN_HOSTS"
}

# Gemeinsame ssh/sftp-Optionen: fester Host-Schlüssel, nie StrictHostKeyChecking=no
lsb_ssh_opts() {
    printf '%s\n' -o "UserKnownHostsFile=$LSB_KNOWN_HOSTS" -o StrictHostKeyChecking=yes -o GlobalKnownHostsFile=/dev/null \
        -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=2
}

# Anmeldung per Schlüssel möglich? (SFTP-Sitzung mit „pwd“, keine Shell-Befehle nötig)
lsb_key_login_ok() {
    local host=$1 user=$2 key opts
    key=$(lsb_key_file "$user")
    [[ -r $key ]] || return 1
    mapfile -t opts < <(lsb_ssh_opts)
    printf 'pwd\n' | timeout 60 sftp -q -b - -P "$LSB_SFTP_PORT" -i "$key" "${opts[@]}" -o IdentitiesOnly=yes \
        -o BatchMode=yes -o PasswordAuthentication=no "$user@$host" >/dev/null 2>&1
}

# Passwort aus einer SMB-Zugangsdatei (password=…), falls der Benutzer passt
lsb_cred_password() {
    local cred=$1 user=$2
    [[ -r $cred ]] || return 1
    grep -qx "username=$user" "$cred" || return 1
    sed -n 's/^password=//p' "$cred" | head -n 1
}

# Öffentlichen Schlüssel per install-ssh-key (Port 23) beim Sub-Account hinterlegen. Das Passwort kommt aus
# der Umgebungsvariablen LSB_PASSWORD (nie auf die Kommandozeile) und wird über SSH_ASKPASS übergeben.
# Hetzner legt den Schlüssel dabei im OpenSSH- und im RFC4716-Format an, vorhandene Schlüssel bleiben.
lsb_install_key() {
    local host=$1 user=$2 key askpass opts rc answer
    key=$(lsb_key_file "$user")
    [[ -r $key.pub && -n ${LSB_PASSWORD:-} ]] || return 1
    if [[ ${POLDER_ASSUME_YES:-0} != 1 ]]; then
        [[ -t 0 ]] || { printf 'Schlüssel-Upload braucht eine Bestätigung (Terminal) oder POLDER_ASSUME_YES=1.\n' >&2; return 1; }
        read -r -p "Öffentlichen Schlüssel $key.pub per install-ssh-key bei $user@$host hinterlegen? [j/N] " answer
        [[ $answer =~ ^[jJyY]$ ]] || return 1
    fi
    askpass=$(mktemp)
    printf '#!/bin/sh\nprintf "%%s\\n" "$LSB_PASSWORD"\n' > "$askpass"
    chmod 0700 "$askpass"
    mapfile -t opts < <(lsb_ssh_opts)
    LSB_PASSWORD=$LSB_PASSWORD SSH_ASKPASS=$askpass SSH_ASKPASS_REQUIRE=force DISPLAY=${DISPLAY:-:0} \
        timeout 90 ssh -p "$LSB_SFTP_PORT" "${opts[@]}" -o PreferredAuthentications=password,keyboard-interactive \
        -o PubkeyAuthentication=no -o NumberOfPasswordPrompts=1 "$user@$host" install-ssh-key < "$key.pub" >&2
    rc=$?
    rm -f "$askpass"
    return "$rc"
}

# Prüfen bzw. einrichten: Host-Schlüssel, eigenes Schlüsselpaar, Schlüssel beim Sub-Account hinterlegt.
#   lsb_setup_access HOST BENUTZER [ZUGANGSDATEI]
# Passwort für den Upload: LSB_PASSWORD, sonst aus der SMB-Zugangsdatei, sonst Abfrage (Terminal).
lsb_setup_access() {
    local host=$1 user=$2 cred=${3:-} pw
    lsb_known_hosts_add "$host" || return 1
    lsb_ensure_key "$user" || return 1
    if lsb_key_login_ok "$host" "$user"; then
        return 0
    fi
    pw=${LSB_PASSWORD:-}
    [[ -n $pw || -z $cred ]] || pw=$(lsb_cred_password "$cred" "$user" || true)
    if [[ -z $pw ]]; then
        [[ -t 0 ]] || { printf 'Kein Passwort für %s (für den einmaligen Schlüssel-Upload).\n' "$user" >&2; return 1; }
        read -r -s -p "Passwort von $user (nur für den Schlüssel-Upload): " pw
        printf '\n' >&2
    fi
    LSB_PASSWORD=$pw lsb_install_key "$host" "$user" || return 1
    lsb_key_login_ok "$host" "$user"
}

# Konfiguration einer Instanz aus einer Vorlage (deploy/rclone/<rolle>.env) schreiben.
#   lsb_write_env VORLAGE INSTANZ HOST BENUTZER REMOTE_PATH MOUNTPUNKT UID GID
# Liefert 0, wenn sich die Datei geändert hat oder neu ist (LSB_CHANGED=1), sonst LSB_CHANGED=0.
lsb_write_env() {
    local tpl=$1 inst=$2 host=$3 user=$4 rpath=$5 mp=$6 uid=$7 gid=$8 dst tmp
    [[ $host =~ ^[A-Za-z0-9.-]+$ && $user =~ ^[A-Za-z0-9_-]+$ && $uid =~ ^[0-9]+$ && $gid =~ ^[0-9]+$ ]] || return 1
    # Pfade: keine Anführungszeichen, Backslashes, | oder Steuerzeichen (Leerzeichen sind erlaubt)
    [[ $rpath != *[\"\\\|\$\`]* && $mp != *[\"\\\|\$\`\ ]* && ! $rpath =~ [[:cntrl:]] && $mp == /* ]] || return 1
    dst=$(lsb_env_file "$inst")
    mkdir -p "$LSB_RCLONE_DIR"
    chmod 0750 "$LSB_RCLONE_DIR"
    tmp=$(mktemp)
    sed -e "s|@HOST@|$host|g" -e "s|@USER@|$user|g" -e "s|@KEY_FILE@|$(lsb_key_file "$user")|g" \
        -e "s|@KNOWN_HOSTS@|$LSB_KNOWN_HOSTS|g" -e "s|@PORT@|$LSB_SFTP_PORT|g" \
        -e "s|@REMOTE_PATH@|$rpath|g" -e "s|@MOUNT_POINT@|$mp|g" -e "s|@UID@|$uid|g" -e "s|@GID@|$gid|g" \
        -e "s|@INSTANCE@|$inst|g" "$tpl" > "$tmp"
    # Ergebnis für den Aufrufer (geändert ja/nein)
    # shellcheck disable=SC2034
    LSB_CHANGED=0
    if [[ ! -f $dst ]] || ! cmp -s "$tmp" "$dst"; then
        install -m 0640 -o root -g root "$tmp" "$dst"
        # shellcheck disable=SC2034
        LSB_CHANGED=1
    fi
    rm -f "$tmp"
    return 0
}

# Warten, bis der rclone-Mount steht (fuse.rclone in mountinfo); Rückgabe 1 nach SEKUNDEN
lsb_wait_fuse() {
    local mp=$1 secs=${2:-60} i
    for ((i = 0; i < secs; i++)); do
        [[ $(lsb_mount_fstype "$mp") == fuse.rclone ]] && return 0
        sleep 1
    done
    return 1
}
