# shellcheck shell=bash
# Datei- und Verzeichnisoperationen der Root-Skripte in Bereichen, die der Dienstnutzer polder beschreiben kann
# (z. B. /var/lib/polder, /var/log/polder, /var/cache/polder, lokaler Daten-Speicher).
#
# Dort kann polder Pfade jederzeit gegen Symlinks tauschen. root darf dort deshalb nie chown, chmod, tar, install oder
# Umleitungen (>) ausführen – sie folgen Symlinks, und ein vorbereiteter Link würde root eine beliebige Datei
# überschreiben oder polder übereignen lassen. Solche Schritte laufen hier als polder (runuser): ein Link führt dann
# höchstens dorthin, wo polder ohnehin schreiben darf.
#
# Erwartet: Nutzer und Gruppe polder existieren, runuser ist vorhanden, polder-i18n.sh ist geladen (msg).

POLDER_FS_USER=${POLDER_FS_USER:-polder}

# polder_controls PFAD – 0, wenn polder einen der Elternordner beschreiben kann (den Pfad also tauschen kann).
# Geprüft wird der Pfad wie geschrieben (realpath -s): ein untergeschobener Symlink wird nicht aufgelöst, sein
# beschreibbarer Elternordner zählt.
polder_controls() {
    local p parent
    p=$(realpath -m -s -- "$1")
    while parent=$(dirname -- "$p"); [[ $parent != "$p" ]]; do
        runuser -u "$POLDER_FS_USER" -- test -w "$parent" 2>/dev/null && return 0
        p=$parent
    done
    return 1
}

# polder_physical PFAD – erwarteter physischer Ort: Symlinks nur im Teil auflösen, den polder nicht tauschen kann
polder_physical() {
    local p rest="" base
    p=$(realpath -m -s -- "$1")
    while polder_controls "$p"; do
        rest="/$(basename -- "$p")$rest"
        p=$(dirname -- "$p")
    done
    base=$(realpath -e -- "$p") || return 1
    [[ $base == / ]] && base=""
    printf '%s%s' "$base" "$rest"
}

# polder_dir PFAD [MODUS] – Verzeichnis im Besitz von polder anlegen und Rechte setzen.
# Kann polder den Pfad tauschen, legt polder es selbst an; Besitzer und Rechte setzt root dann nur am Arbeitsverzeichnis
# („.“ nach cd -P), nachdem geprüft ist, dass es physisch am erwarteten Ort liegt – so folgt root keinem Symlink.
polder_dir() {
    local path=$1 mode=${2:-} want
    if ! polder_controls "$path"; then
        mkdir -p -- "$path"
        chown "$POLDER_FS_USER:$POLDER_FS_USER" -- "$path"
        [[ -z $mode ]] || chmod "$mode" -- "$path"
        return 0
    fi
    if [[ -L $path ]] || { [[ -e $path ]] && [[ ! -d $path ]]; }; then
        printf '%s\n' "$(msg fs_not_dir "$path")" >&2
        return 1
    fi
    [[ -e $path ]] || runuser -u "$POLDER_FS_USER" -- mkdir -p -- "$path" || return 1
    want=$(polder_physical "$path") || return 1
    (
        cd -P -- "$path" 2>/dev/null && [[ $(pwd -P) == "$want" ]] || { printf '%s\n' "$(msg fs_not_dir "$path")" >&2; exit 1; }
        chown "$POLDER_FS_USER:$POLDER_FS_USER" .
        [[ -z $mode ]] || chmod "$mode" .
    )
}

# polder_write ZIEL [MODUS] – Inhalt von stdin als polder schreiben (Temporärdatei, dann umbenennen; Standard 0640).
# Ein Symlink am Ziel wird ersetzt, nicht verfolgt; Rechte von polder genügen (Ziel liegt in einem polder-Bereich).
polder_write() {
    local dst=$1 mode=${2:-0640}
    # shellcheck disable=SC2016 # $1/$2 werden in der Unter-Shell ausgewertet
    runuser -u "$POLDER_FS_USER" -- sh -c '
        set -e
        tmp=$(mktemp "$1.XXXXXX")
        trap "rm -f \"\$tmp\"" EXIT
        cat > "$tmp"
        chmod "$2" "$tmp"
        mv -f "$tmp" "$1"
        trap - EXIT
    ' sh "$dst" "$mode"
}
