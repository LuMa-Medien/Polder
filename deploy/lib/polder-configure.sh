# shellcheck shell=bash
# Polder – Abfrage und Speicherung der Installationsantworten (wird von install.sh eingebunden).
#
# Antworten stehen in /etc/polder/install.conf (0600 root, KEY='wert'); ein erneuter Lauf schlägt sie als
# Standard vor. Übernahme einer bestehenden Installation („übernehmen“): Werte werden aus polder.env, den
# vorhandenen Mount-Konfigurationen und der Datenbank erkannt und vorbelegt; nichts wird gelöscht oder
# überschrieben (vorhandene Schlüssel, Daten, Konfigurationswerte bleiben).
#
# Nicht interaktiv: jede Antwort auch als Umgebungsvariable (gleicher Name, z. B. DOMAIN=…, STORAGE_MODE=local)
# bzw. als Option von install.sh (--domain=…, --email=…, --data=local:/pfad|smb|sftp, --backup=…, --modules=…, --yes).

INSTALL_CONF=/etc/polder/install.conf

# Wert aus install.conf (ohne sie zu sourcen)
conf_get() {
    local key=$1 default=${2:-} line val
    line=$(grep -E "^${key}=" "$INSTALL_CONF" 2>/dev/null | tail -n 1 || true)
    [[ -n $line ]] || { printf '%s' "$default"; return; }
    val=${line#*=}
    if [[ $val == \'*\' ]]; then
        val=${val:1:${#val}-2}
        val=${val//\'\\\'\'/\'}
    fi
    printf '%s' "${val:-$default}"
}

# conf_set KEY WERT – ersetzt bzw. ergänzt (Werte in einfachen Anführungszeichen)
conf_set() {
    local key=$1 val=$2 tmp q
    q=${val//\'/\'\\\'\'}
    mkdir -p "$(dirname "$INSTALL_CONF")"
    tmp=$(mktemp)
    grep -vE "^${key}=" "$INSTALL_CONF" 2>/dev/null > "$tmp" || true
    printf "%s='%s'\n" "$key" "$q" >> "$tmp"
    install -m 0600 -o root -g root "$tmp" "$INSTALL_CONF"
    rm -f "$tmp"
}

# env_set KEY WERT – Wert in polder.env setzen (Dotenv: in doppelten Anführungszeichen, \ " $ maskiert).
# Mit „keep“ als 3. Argument nur, wenn der Schlüssel dort noch leer ist (Übernahme: Vorhandenes bleibt).
env_set() {
    local key=$1 val=$2 mode=${3:-} tmp esc
    [[ -f $ENV_FILE ]] || return 0
    if [[ $mode == keep && -n $(env_get "$key") ]]; then
        return 0
    fi
    esc=${val//\\/\\\\}; esc=${esc//\"/\\\"}; esc=${esc//\$/\\\$}
    tmp=$(mktemp)
    grep -vE "^#? ?${key}=" "$ENV_FILE" > "$tmp" || true
    printf '%s="%s"\n' "$key" "$esc" >> "$tmp"
    cat "$tmp" > "$ENV_FILE"
    rm -f "$tmp"
}

# ask_default VAR "Frage" STANDARD [secret|optional] – Umgebung > Terminal-Eingabe > Standard
ask_default() {
    local var=$1 prompt=$2 default=${3:-} kind=${4:-} val
    if [[ -n ${!var+x} && -n ${!var} ]]; then
        return
    fi
    if [[ ! -t 0 || ${POLDER_ASSUME_YES:-0} == 1 ]]; then
        [[ -n $default || $kind == optional || $kind == secret ]] || die "$(msg cfg_missing_value "$var" "$var")"
        printf -v "$var" '%s' "$default"
        return
    fi
    if [[ $kind == secret ]]; then
        read -r -s -p "$prompt${default:+$(msg cfg_kept_hint)}: " val; printf '\n'
    else
        read -r -p "$prompt${default:+ [$default]}: " val
    fi
    printf -v "$var" '%s' "${val:-$default}"
}

# choose VAR "Frage" STANDARD OPTION… – Auswahl aus festen Werten
choose() {
    local var=$1 prompt=$2 default=$3; shift 3
    local opts=("$@") o
    while true; do
        ask_default "$var" "$prompt ($(IFS=/; printf '%s' "${opts[*]}"))" "$default"
        for o in "${opts[@]}"; do
            [[ ${!var} == "$o" ]] && return 0
        done
        warn "$(msg cfg_invalid_choice "${!var}")"
        [[ -t 0 && ${POLDER_ASSUME_YES:-0} != 1 ]] || die "$(msg cfg_must_be_one_of "$var" "${opts[*]}")"
        printf -v "$var" '%s' ''
    done
}

# Optionen von install.sh in Umgebungsvariablen übersetzen
parse_install_options() {
    INSTALL_ARGS=()
    local a
    for a in "$@"; do
        case $a in
            --domain=*) DOMAIN=${a#*=} ;;
            --email=*) ADMIN_EMAIL=${a#*=} ;;
            --data=*) STORAGE_MODE=${a#*=}; [[ $STORAGE_MODE == local:* ]] && { DATA_DIR=${STORAGE_MODE#local:}; STORAGE_MODE=local; } ;;
            --backup=*) BACKUP_MODE=${a#*=}; [[ $BACKUP_MODE == local:* ]] && { BACKUP_DIR=${BACKUP_MODE#local:}; BACKUP_MODE=local; } ;;
            --db-name=*) DB_NAME=${a#*=} ;;
            --db-user=*) DB_USER=${a#*=} ;;
            --modules=*) MODULES=${a#*=} ;;
            --android) BUILD_ANDROID=1 ;;
            --lang=*) ;; # siehe polder-i18n.sh
            --locale=*) DEFAULT_LOCALE=${a#*=} ;;
            --yes | -y) POLDER_ASSUME_YES=1 ;;
            *) INSTALL_ARGS+=("$a") ;;
        esac
    done
}

# Vorhandene Installation erkennen (Übernahme)
detect_existing() {
    ADOPT=0
    [[ -f $ENV_FILE || -f $INSTALL_CONF ]] && ADOPT=1
    if command -v psql >/dev/null 2>&1 && [[ $(cd / && runuser -u postgres -- psql -tAc \
        "SELECT 1 FROM pg_database WHERE datname = '$(conf_get DB_NAME polder)'" 2>/dev/null || true) == 1 ]]; then
        ADOPT=1
    fi
}

# Bisherigen Speicher-Modus aus der Konfiguration ableiten (Übernahme ohne install.conf)
guess_storage_mode() {
    if [[ -f $(lsb_env_file data) ]]; then printf 'sftp'
    elif [[ -f /etc/systemd/system/mnt-storagebox.mount ]]; then printf 'smb'
    elif [[ -n $(env_get STORAGE_DIR) && $(env_get STORAGE_DIR) != /mnt/storagebox ]]; then printf 'local'
    elif [[ -f $ENV_FILE ]]; then printf 'sftp'
    else printf 'local'; fi
}

guess_backup_mode() {
    if [[ -f $(lsb_env_file backup) ]]; then printf 'sftp'
    elif [[ -f "/etc/systemd/system/$BACKUP_MOUNT_UNIT" ]]; then printf 'smb'
    else printf 'local'; fi
}

# Wählbare Module (Reihenfolge wie in der Oberfläche)
MODULE_LIST="backup dashboard photos drive"

# normalize_modules LISTE – Komma/Leerzeichen getrennt, Groß-/Kleinschreibung egal → Katalogreihenfolge, kommagetrennt.
# Rückgabe 1 bei unbekanntem Namen oder leerer Auswahl.
normalize_modules() {
    local in=${1,,} m x
    local -a out=() given=()
    in=${in//[[:space:]]/,}
    IFS=, read -ra given <<< "$in"
    for x in "${given[@]}"; do
        [[ -z $x ]] && continue
        [[ " $MODULE_LIST " == *" $x "* ]] || return 1
    done
    for m in $MODULE_LIST; do
        [[ ,$in, == *,"$m",* ]] && out+=("$m")
    done
    ((${#out[@]} > 0)) || return 1
    (IFS=,; printf '%s' "${out[*]}")
}

# Vorschlag für die Modulauswahl: bei Übernahme bisher aktive bzw. die Module mit Daten (polder modules --suggest),
# sonst alle
suggest_modules() {
    local s=""
    if ((${ADOPT:-0})) && [[ -x ${SERVER_DIR:-/opt/polder/server}/bin/polder ]] && id polder >/dev/null 2>&1; then
        s=$(as_polder "${SERVER_DIR:-/opt/polder/server}/bin/polder" modules --suggest 2>/dev/null || true)
        s=$(normalize_modules "$s" 2>/dev/null || true)
    fi
    printf '%s' "${s:-${MODULE_LIST// /,}}"
}

# Modulauswahl in die Datenbank (verwaltete Einstellung MODULES) – nach den Migrationen
step_modules() {
    MODULES=${MODULES:-$(conf_get MODULES)}
    if [[ -z $MODULES ]]; then
        info "$(msg mod_none_saved)"
        return 0
    fi
    [[ -x $SERVER_DIR/bin/polder ]] || die "$(msg mod_missing_polder "$SERVER_DIR")"
    if as_polder "$SERVER_DIR/bin/polder" modules "$MODULES" --quiet; then
        info "$(msg mod_active "$MODULES")"
    else
        warn "$(msg mod_failed "$SERVER_DIR")"
    fi
}

step_configure() {
    step "$(msg cfg_title)"
    detect_existing
    if ((ADOPT)); then
        info "$(msg cfg_adopt)"
    fi
    local d
    d=$(conf_get DOMAIN "$(env_get PUBLIC_URL | sed -E 's#^https?://##; s#/.*##')")
    ask_default DOMAIN "$(msg cfg_domain)" "${d:-}"
    [[ $DOMAIN =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ && $DOMAIN == *.* ]] || die "$(msg cfg_invalid_domain "$DOMAIN")"
    ask_default ADMIN_EMAIL "$(msg cfg_email)" "$(conf_get ADMIN_EMAIL "$(env_get ALERT_MAIL_TO)")"
    [[ $ADMIN_EMAIL == *@*.* ]] || die "$(msg cfg_invalid_email "$ADMIN_EMAIL")"

    choose DEFAULT_LOCALE "$(msg cfg_locale)" "$(conf_get DEFAULT_LOCALE "$( ((ADOPT)) && printf de || printf en)")" en de
    ask_default DB_NAME "$(msg cfg_db_name)" "$(conf_get DB_NAME "$(env_get DB_DSN | sed -nE 's/.*dbname=([A-Za-z0-9_]+).*/\1/p')")"
    DB_NAME=${DB_NAME:-polder}
    ask_default DB_USER "$(msg cfg_db_user)" "$(conf_get DB_USER "$(env_get DB_USER polder)")"
    [[ $DB_NAME =~ ^[a-z_][a-z0-9_]{0,62}$ && $DB_USER =~ ^[a-z_][a-z0-9_]{0,62}$ ]] || die "$(msg cfg_db_invalid)"

    msg cfg_storage_intro
    choose STORAGE_MODE "$(msg cfg_storage_mode)" "$(conf_get STORAGE_MODE "$(guess_storage_mode)")" local smb sftp
    if [[ $STORAGE_MODE == local ]]; then
        ask_default DATA_DIR "$(msg cfg_data_dir)" "$(conf_get DATA_DIR "$( [[ $(env_get STORAGE_DIR) != /mnt/storagebox ]] && env_get STORAGE_DIR)")"
        DATA_DIR=${DATA_DIR:-/srv/polder/data}
    fi
    msg cfg_backup_intro
    choose BACKUP_MODE "$(msg cfg_backup_mode)" "$(conf_get BACKUP_MODE "$(guess_backup_mode)")" local smb sftp
    if [[ $BACKUP_MODE == local ]]; then
        ask_default BACKUP_DIR "$(msg cfg_backup_dir)" "$(conf_get BACKUP_DIR /srv/polder/backup)"
    fi
    if [[ $STORAGE_MODE != local && $BACKUP_MODE != local && $STORAGE_MODE != "$BACKUP_MODE" ]]; then
        die "$(msg cfg_same_way)"
    fi
    if [[ $STORAGE_MODE != local || $BACKUP_MODE != local ]]; then
        msg cfg_net_intro
        ask_default STORAGEBOX_HOST "$(msg cfg_host)" "$(conf_get STORAGEBOX_HOST)"
        ask_default STORAGEBOX_USER "$(msg cfg_user_data)" "$(conf_get STORAGEBOX_USER)"
        if [[ $STORAGE_MODE == smb || $BACKUP_MODE == smb ]]; then
            ask_default STORAGEBOX_SHARE "$(msg cfg_share)" "$(conf_get STORAGEBOX_SHARE)" optional
        fi
        ask_default STORAGEBOX_BACKUP_USER "$(msg cfg_backup_user)" "$(conf_get STORAGEBOX_BACKUP_USER)" optional
        conf_set STORAGEBOX_HOST "$STORAGEBOX_HOST"
        conf_set STORAGEBOX_USER "$STORAGEBOX_USER"
        conf_set STORAGEBOX_SHARE "${STORAGEBOX_SHARE:-}"
        conf_set STORAGEBOX_BACKUP_USER "${STORAGEBOX_BACKUP_USER:-}"
        # Passwörter fragt der Schritt „storage“ nur, wenn keine Zugangsdatei bzw. kein SSH-Schlüssel da ist
    fi

    msg cfg_modules_intro
    local mod_default
    mod_default=$(conf_get MODULES "")
    [[ -n $mod_default ]] || mod_default=$(suggest_modules)
    while true; do
        ask_default MODULES "$(msg cfg_modules "${MODULE_LIST// /, }")" "$mod_default"
        if m=$(normalize_modules "$MODULES"); then
            MODULES=$m
            break
        fi
        warn "$(msg cfg_modules_invalid "$MODULES")"
        [[ -t 0 && ${POLDER_ASSUME_YES:-0} != 1 ]] || die "MODULES: mindestens eines aus ${MODULE_LIST// /, }"
        MODULES=''
    done

    msg cfg_optional_intro
    ask_default SMTP_DSN "$(msg cfg_smtp)" "" secret
    ask_default MAIL_FROM "$(msg cfg_mail_from)" "$(env_get MAIL_FROM)" optional
    ask_default GOOGLE_WEB_CLIENT_ID "$(msg cfg_google_web)" "$(env_get GOOGLE_WEB_CLIENT_ID)" optional
    ask_default GOOGLE_ANDROID_CLIENT_IDS "$(msg cfg_google_android)" "$(env_get GOOGLE_ANDROID_CLIENT_IDS)" optional
    ask_default FCM_PROJECT_ID "$(msg cfg_fcm_project)" "$(env_get FCM_PROJECT_ID)" optional
    if [[ -n ${FCM_PROJECT_ID:-} ]]; then
        ask_default FCM_SENDER_ID "$(msg cfg_fcm_sender)" "$(env_get FCM_SENDER_ID)" optional
        ask_default FCM_ANDROID_APP_ID "$(msg cfg_fcm_app)" "$(env_get FCM_ANDROID_APP_ID)" optional
        ask_default FCM_ANDROID_API_KEY "$(msg cfg_fcm_key)" "$(env_get FCM_ANDROID_API_KEY)" optional
        ask_default FCM_SERVICE_ACCOUNT "$(msg cfg_fcm_sa)" "" optional
    fi
    choose BUILD_ANDROID "$(msg cfg_android)" "$(conf_get BUILD_ANDROID 0)" 0 1

    local k m
    for k in DOMAIN ADMIN_EMAIL DEFAULT_LOCALE DB_NAME DB_USER STORAGE_MODE BACKUP_MODE BUILD_ANDROID MODULES; do
        conf_set "$k" "${!k}"
    done
    [[ $STORAGE_MODE == local ]] && conf_set DATA_DIR "$DATA_DIR"
    [[ $BACKUP_MODE == local ]] && conf_set BACKUP_DIR "$BACKUP_DIR"
    info "$(msg cfg_saved "$INSTALL_CONF")"
}

# Werte aus install.conf in polder.env übernehmen (nach Schritt users, der polder.env anlegt)
apply_configuration() {
    [[ -f $ENV_FILE ]] || return 0
    local keep=keep
    env_set PUBLIC_URL "https://$DOMAIN" "$keep"
    env_set DB_DSN "pgsql:host=/var/run/postgresql;dbname=$DB_NAME" "$keep"
    env_set DB_USER "$DB_USER" "$keep"
    env_set ALERT_MAIL_TO "$ADMIN_EMAIL" "$keep"
    env_set STORAGE_DIR "$DATA_MOUNT" "$keep"
    env_set STORAGE_MARKER "$DATA_MOUNT/.polder-mount-marker" "$keep"
    env_set STORAGE_VERIFY_DIR "$VERIFY_MOUNT" "$keep"
    [[ -n $RESTIC_REPO_DIR ]] && env_set RESTIC_REPO_DIR "$RESTIC_REPO_DIR" "$keep"
    local k
    [[ -n ${DEFAULT_LOCALE:-} ]] && env_set DEFAULT_LOCALE "$DEFAULT_LOCALE" "$keep"
    for k in SMTP_DSN MAIL_FROM GOOGLE_WEB_CLIENT_ID GOOGLE_ANDROID_CLIENT_IDS FCM_PROJECT_ID FCM_SENDER_ID FCM_ANDROID_APP_ID FCM_ANDROID_API_KEY; do
        [[ -n ${!k:-} ]] && env_set "$k" "${!k}" "$keep"
    done
    if [[ -n ${FCM_SERVICE_ACCOUNT:-} && -r $FCM_SERVICE_ACCOUNT && ! -f /etc/polder/fcm-service-account.json ]]; then
        install -m 0640 -o root -g polder "$FCM_SERVICE_ACCOUNT" /etc/polder/fcm-service-account.json
        env_set FCM_SERVICE_ACCOUNT_FILE /etc/polder/fcm-service-account.json keep
        info "FCM-Dienstkonto nach /etc/polder/fcm-service-account.json kopiert"
    fi
    info "Konfiguration in $ENV_FILE ergänzt (vorhandene Werte bleiben)"
}

# Speicherorte aus den Antworten (für alle Schritte): DATA_MOUNT/VERIFY_MOUNT = Daten, BACKUP_TARGET = Server-Backups
resolve_storage_paths() {
    STORAGE_MODE=${STORAGE_MODE:-$(conf_get STORAGE_MODE "$(guess_storage_mode)")}
    BACKUP_MODE=${BACKUP_MODE:-$(conf_get BACKUP_MODE "$(guess_backup_mode)")}
    RESTIC_REPO_DIR=""
    if [[ $STORAGE_MODE == local ]]; then
        DATA_DIR=${DATA_DIR:-$(conf_get DATA_DIR /srv/polder/data)}
        DATA_MOUNT=$DATA_DIR
        VERIFY_MOUNT=$DATA_DIR
    else
        DATA_MOUNT=$MOUNT_POINT
        VERIFY_MOUNT=$VERIFY_MOUNT_POINT
    fi
    if [[ $BACKUP_MODE == local ]]; then
        BACKUP_DIR=${BACKUP_DIR:-$(conf_get BACKUP_DIR /srv/polder/backup)}
        BACKUP_TARGET=$BACKUP_DIR/server
        # Geräte-Backups (restic) beim lokalen Backup-Speicher, getrennt von den Daten
        RESTIC_REPO_DIR=$BACKUP_DIR/restic
    else
        BACKUP_TARGET=$BACKUP_MOUNT_POINT
    fi
    BACKUP_MARKER=$BACKUP_TARGET/.polder-backup-marker
    WANT_DATA_MOUNT=0 WANT_BACKUP_MOUNT=0
    [[ $STORAGE_MODE != local ]] && WANT_DATA_MOUNT=1
    [[ $BACKUP_MODE != local ]] && WANT_BACKUP_MOUNT=1
    NETWORK_MODE=""
    ((WANT_DATA_MOUNT)) && NETWORK_MODE=$STORAGE_MODE
    ((WANT_BACKUP_MOUNT)) && NETWORK_MODE=${NETWORK_MODE:-$BACKUP_MODE}
    DOMAIN=${DOMAIN:-$(conf_get DOMAIN)}
    ADMIN_EMAIL=${ADMIN_EMAIL:-$(conf_get ADMIN_EMAIL)}
    DB_NAME=${DB_NAME:-$(conf_get DB_NAME polder)}
    DB_USER=${DB_USER:-$(conf_get DB_USER polder)}
}

# Schutz vor einem falschen, leeren Speicherort (z. B. anderer Unterordner nach einer Umstellung): Fehlt der Marker,
# ist das Verzeichnis leer und kennt die Datenbank schon gespeicherte Dateien, wird KEIN neuer Marker angelegt.
storage_guard_data() { # VERZEICHNIS
    local dir=$1 n
    [[ -f $dir/.polder-mount-marker || ${POLDER_ALLOW_EMPTY_STORAGE:-0} == 1 ]] && return 0
    [[ -n $(find "$dir/data" "$dir/restic" -mindepth 1 -print -quit 2>/dev/null) ]] && return 0
    n=$(cd / && runuser -u postgres -- psql -d "$DB_NAME" -tAc \
        "SELECT count(*) FROM blobs WHERE state IN ('stored', 'verified', 'failed')" 2>/dev/null || true)
    [[ $n =~ ^[1-9][0-9]*$ ]] || return 0
    die "$(msg inst_storage_guard "$dir" "$n")"
}

# Dasselbe für den Backup-Speicher: Waren schon Server-Backups eingerichtet (Passphrase vorhanden), muss der
# Ordner Marker oder pgBackRest-Daten enthalten.
storage_guard_backup() { # VERZEICHNIS
    local dir=$1 cipher=/etc/pgbackrest/conf.d/10-cipher.conf
    [[ -f $dir/.polder-backup-marker || ${POLDER_ALLOW_EMPTY_STORAGE:-0} == 1 ]] && return 0
    [[ -f $cipher ]] || return 0
    [[ -n $(find "$dir/pgbackrest" -mindepth 1 -print -quit 2>/dev/null) ]] && return 0
    die "$(msg inst_backup_guard "$dir" "$cipher")"
}

# Speicherort ändert sich gegenüber der bestehenden Einrichtung? Dann abbrechen (Daten werden nicht verschoben).
storage_guard_change() { # ART(data|backup) ALT NEU
    local what=$1 old=$2 new=$3
    [[ -z $old || ${old,,} == "${new,,}" || ${POLDER_ALLOW_STORAGE_CHANGE:-0} == 1 ]] && return 0
    die "$(msg inst_storage_changed "$(msg "inst_storage_what_$what")" "$old" "$new")"
}

# Lokaler Speicher: Verzeichnisse mit Marker (Watchdog und PHP prüfen ihn wie bei einem Mount)
storage_local() {
    if [[ $STORAGE_MODE == local ]]; then
        step "Daten-Speicher lokal: $DATA_DIR"
        ensure_dir "$DATA_DIR" 2770 polder:polder
        # DATA_DIR gehört polder: Unterordner und Marker als polder anlegen (polder-fs.sh)
        polder_dir "$DATA_DIR/data" || die "$(msg inst_unsafe_path "$DATA_DIR/data")"
        storage_guard_data "$DATA_DIR"
        if [[ ! -f $DATA_DIR/.polder-mount-marker ]]; then
            printf 'Polder Speicher-Marker – nicht löschen. Angelegt %s UTC\n' "$(date -u '+%F %T')" | polder_write "$DATA_DIR/.polder-mount-marker" 0644
            info "Marker angelegt: $DATA_DIR/.polder-mount-marker"
        fi
        [[ -z $RESTIC_REPO_DIR ]] && ensure_dir "$DATA_DIR/restic" 2770 polder:polder
        info "Daten-Verzeichnis bereit ($(df -h --output=avail "$DATA_DIR" | tail -n 1 | tr -d ' ') frei)"
    fi
    if [[ $BACKUP_MODE == local ]]; then
        step "Backup-Speicher lokal: $BACKUP_DIR"
        ensure_dir "$BACKUP_DIR" 0755 root:root
        # Server-Backups gehören postgres (der Nutzer polder hat keinen Zugriff), Geräte-Backups polder
        ensure_dir "$BACKUP_TARGET" 0700 postgres:postgres
        ensure_dir "$BACKUP_TARGET/pgbackrest" 0700 postgres:postgres
        ensure_dir "$BACKUP_TARGET/config" 0700 root:root
        ensure_dir "$RESTIC_REPO_DIR" 2770 polder:polder
        storage_guard_backup "$BACKUP_TARGET"
        if [[ ! -f $BACKUP_MARKER ]]; then
            printf 'Polder Backup-Marker – nicht löschen. Angelegt %s UTC\n' "$(date -u '+%F %T')" > "$BACKUP_MARKER"
            chown postgres:postgres "$BACKUP_MARKER"
        fi
        if [[ $STORAGE_MODE == local ]] && [[ $(stat -c %d "$DATA_DIR") == $(stat -c %d "$BACKUP_DIR") ]]; then
            warn "Daten und Backups liegen auf demselben Dateisystem – fällt die Platte aus, sind beide weg. Besser: Backups auf eine andere Platte oder einen Netzwerkspeicher."
        fi
    fi
}
