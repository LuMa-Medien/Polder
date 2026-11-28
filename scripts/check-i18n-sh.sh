#!/usr/bin/env bash
# Prüft, dass die Tabellen MSG_EN und MSG_DE in deploy/lib/polder-i18n.sh dieselben Schlüssel und gleich viele
# printf-Platzhalter haben. Aufruf: scripts/check-i18n-sh.sh
set -euo pipefail
cd "$(dirname "$0")/.."
# shellcheck source=deploy/lib/polder-i18n.sh
. deploy/lib/polder-i18n.sh
rc=0
for k in "${!MSG_EN[@]}"; do
    if [[ -z ${MSG_DE[$k]+x} ]]; then
        echo "fehlt in de: $k"
        rc=1
        continue
    fi
    en=${MSG_EN[$k]//%%/}
    de=${MSG_DE[$k]//%%/}
    ne=$(grep -o '%s' <<<"$en" | wc -l || true)
    nd=$(grep -o '%s' <<<"$de" | wc -l || true)
    [[ $ne == "$nd" ]] || { echo "Platzhalter verschieden: $k (en $ne, de $nd)"; rc=1; }
done
for k in "${!MSG_DE[@]}"; do
    [[ -n ${MSG_EN[$k]+x} ]] || { echo "fehlt in en: $k"; rc=1; }
done
((rc == 0)) && echo "OK: ${#MSG_EN[@]} Schlüssel in en und de"
exit "$rc"
