#!/usr/bin/env bash
# Polder – Prüfung vor dem Veröffentlichen: findet Geheimnisse und instanzspezifische Angaben im Repository.
#
# Aufruf (aus dem Repository):  scripts/check-public.sh
#   POLDER_PRIVATE_PATTERNS=/pfad/ausserhalb/muster.txt scripts/check-public.sh
#
# Geprüft werden alle von Git verwalteten Textdateien (ohne Fremdcode: vendor/, Lock-Dateien) auf
#   - private Schlüssel und Zertifikate (PEM-Blöcke, Schlüssel-/Keystore-Dateien, .env-Dateien mit Werten),
#   - Zugangsdaten-Muster (Google-API-Schlüssel, OAuth-Client-IDs, GitHub-/AWS-/Slack-Token, Firebase-Projekte),
#   - IPv4-/IPv6-Adressen außerhalb von Dokumentations-, privaten und Loopback-Bereichen,
#   - Storage-Box-Kennungen (uNNNNN…) außer den Beispielen u123456/u000000,
#   - E-Mail-Adressen außerhalb von Beispiel-Domains.
# Zusätzlich optional eine PRIVATE Musterdatei (ein erweiterter regulärer Ausdruck je Zeile, # = Kommentar) mit
# echten Namen der eigenen Installation – sie gehört NICHT ins Repository.
#
# Bewusst zugelassene Fundstellen stehen in scripts/check-public.allow („Pfad-Regex<TAB>Treffer-Regex“).
# Rückgabe: 0 = nichts gefunden, 1 = Funde (Liste auf stdout).
set -uo pipefail

ROOT=$(git rev-parse --show-toplevel 2>/dev/null) || { echo "Kein Git-Repository" >&2; exit 2; }
cd "$ROOT" || exit 2
ALLOW=scripts/check-public.allow
found=0
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

# Textdateien ohne Fremdcode
git ls-files -z | tr '\0' '\n' | grep -vE '(^|/)vendor/|(^|/)composer\.lock$|(^|/)go\.sum$|\.(png|jpg|jpeg|gif|ico|webp|jar|zip|gz)$|^android/gradle/wrapper/' > "$TMP/files"

allowed() { # allowed PFAD TREFFER
    [[ -r $ALLOW ]] || return 1
    local p t
    while IFS=$'\t' read -r p t; do
        [[ -z $p || $p == \#* ]] && continue
        [[ $1 =~ $p && $2 =~ $t ]] && return 0
    done < "$ALLOW"
    return 1
}

report() { # report KATEGORIE PFAD:ZEILE:TREFFER
    local cat=$1 line=$2 path hit
    path=${line%%:*}
    hit=${line#*:*:}
    allowed "$path" "$hit" && return 0
    printf '[%s] %s\n' "$cat" "$line"
    found=1
}

scan() { # scan KATEGORIE REGEX [grep-Optionen]
    local cat=$1 re=$2; shift 2
    local line
    while IFS= read -r line; do
        report "$cat" "$line"
    done < <(xargs -d '\n' -a "$TMP/files" grep -IHnoE "$@" -- "$re" 2>/dev/null)
}

# --- Dateien, die nie ins Repository gehören --------------------------------------------------------------
while IFS= read -r f; do
    case $f in
        *.env.example | deploy/rclone/*.env) ;;   # Vorlagen ohne Werte
        *.pem | *.key | *.p12 | *.pfx | *.jks | *.keystore | *id_rsa* | *id_ed25519* | *.env | *.cred | *service-account*.json | google-services.json | */google-services.json | keystore.properties | */keystore.properties | local.properties | */local.properties)
            report Datei "$f:0:$f" ;;
    esac
done < "$TMP/files"

# --- Geheimnisse ---------------------------------------------------------------------------------------------
scan Schluessel '-----BEGIN ([A-Z]+ )?PRIVATE KEY-----'
scan Google-API 'AIza[0-9A-Za-z_-]{35}'
scan OAuth-Client '[0-9]{6,}-[0-9a-z]{20,}\.apps\.googleusercontent\.com'
scan Firebase-App '1:[0-9]{6,}:(android|web|ios):[0-9a-f]{6,}'
scan Token '(ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}|AKIA[0-9A-Z]{16}|xox[baprs]-[A-Za-z0-9-]{10,}|sk_live_[A-Za-z0-9]{16,}'

# --- Storage-Box-Kennungen ------------------------------------------------------------------------------------
while IFS= read -r line; do
    hit=${line#*:*:}
    [[ $hit =~ ^u(123456|000000)(-sub[0-9]+)?$ ]] && continue
    report Kennung "$line"
done < <(xargs -d '\n' -a "$TMP/files" grep -IHnoE -- '\bu[0-9]{5,}(-sub[0-9]+)?\b' 2>/dev/null)

# --- IPv4 außerhalb von Doku-, privaten und Loopback-Bereichen ------------------------------------------------
is_public_ipv4() {
    local IFS=. o a b
    read -r -a o <<< "$1"
    ((${#o[@]} == 4)) || return 1
    for a in "${o[@]}"; do
        [[ $a =~ ^(0|[1-9][0-9]{0,2})$ ]] && ((a <= 255)) || return 1   # führende Nullen: keine Adresse (Zeit, Datum)
    done
    a=${o[0]} b=${o[1]}
    ((a == 0 || a == 10 || a == 127 || a >= 224)) && return 1
    ((a == 169 && b == 254)) && return 1
    ((a == 172 && b >= 16 && b <= 31)) && return 1
    ((a == 192 && b == 168)) && return 1
    ((a == 100 && b >= 64 && b <= 127)) && return 1
    [[ $1 == 192.0.2.* || $1 == 198.51.100.* || $1 == 203.0.113.* || $1 == 198.18.* || $1 == 198.19.* || $1 == 255.255.255.255 ]] && return 1
    [[ $1 == 1.1.1.1 || $1 == 8.8.8.8 || $1 == 9.9.9.9 || $1 == 1.0.0.1 || $1 == 8.8.4.4 ]] && return 1   # bekannte öffentliche Resolver
    return 0
}
while IFS= read -r line; do
    hit=${line#*:*:}
    is_public_ipv4 "$hit" && report IPv4 "$line"
done < <(xargs -d '\n' -a "$TMP/files" grep -IHnoE -- '(^|[^0-9.])([0-9]{1,3}\.){3}[0-9]{1,3}([^0-9.]|$)' 2>/dev/null \
    | sed -E 's/^([^:]+:[0-9]+:)[^0-9]*([0-9.]+[0-9]).*$/\1\2/')

# --- IPv6: globale Adressen außer 2001:db8::/32 ----------------------------------------------------------------
while IFS= read -r line; do
    hit=${line#*:*:}
    [[ ${hit,,} == 2001:db8* || ${hit,,} == 2001:0db8* ]] && continue
    # Uhrzeiten/Daten (2026:10:00:01) sind keine Adressen: echte enthalten „::“ oder Hex-Buchstaben
    [[ $hit == *::* || ${hit,,} =~ [a-f] ]] || continue
    report IPv6 "$line"
done < <(xargs -d '\n' -a "$TMP/files" grep -IHnoiE -- '\b[23][0-9a-f]{3}:[0-9a-f]{1,4}:[0-9a-f:]*[0-9a-f]\b' 2>/dev/null)

# --- E-Mail-Adressen außerhalb von Beispiel-Domains -------------------------------------------------------------
while IFS= read -r line; do
    hit=${line#*:*:}
    dom=${hit#*@}
    dom=${dom,,}
    [[ $dom =~ (^|\.)example(\.(org|com|net))?$ || $dom =~ \.(invalid|test|localhost|example)$ || $dom == localhost ]] && continue
    [[ $dom =~ \.(service|timer|mount|automount|socket|target|path)$ ]] && continue   # systemd-Instanzen (unit@instanz.service)
    [[ $dom =~ \.(internal|local)$ ]] && continue   # interne Testnamen
    report E-Mail "$line"
done < <(xargs -d '\n' -a "$TMP/files" grep -IHnoE -- '[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}' 2>/dev/null)

# --- Private Muster (nur lokal) -----------------------------------------------------------------------------------
if [[ -n ${POLDER_PRIVATE_PATTERNS:-} ]]; then
    [[ -r $POLDER_PRIVATE_PATTERNS ]] || { echo "Musterdatei $POLDER_PRIVATE_PATTERNS nicht lesbar" >&2; exit 2; }
    case $(readlink -f "$POLDER_PRIVATE_PATTERNS") in
        "$ROOT"/*) echo "Die private Musterdatei darf nicht im Repository liegen." >&2; exit 2 ;;
    esac
    grep -vE '^\s*(#|$)' "$POLDER_PRIVATE_PATTERNS" > "$TMP/private"
    if [[ -s $TMP/private ]]; then
        while IFS= read -r line; do
            printf '[privat] %s\n' "$line"
            found=1
        done < <(xargs -d '\n' -a "$TMP/files" grep -IHniE -f "$TMP/private" 2>/dev/null | cut -c1-200)
        # auch Dateinamen
        while IFS= read -r f; do
            printf '[privat] Dateiname: %s\n' "$f"
            found=1
        done < <(grep -iE -f "$TMP/private" "$TMP/files")
    fi
fi

if ((found)); then
    echo "check-public: Funde – bitte entfernen oder (begründet) in $ALLOW zulassen." >&2
    exit 1
fi
echo "check-public: keine Funde."
