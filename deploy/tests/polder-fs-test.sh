#!/usr/bin/env bash
# Test für deploy/lib/polder-fs.sh (Gesamtprüfung M1): Root-Skripte dürfen in Bereichen, die polder beschreiben kann,
# keinem untergeschobenen Symlink folgen. Läuft als root (CI: sudo); legt bei Bedarf Nutzer und Gruppe polder an.
# Aufruf: sudo deploy/tests/polder-fs-test.sh
set -euo pipefail
cd "$(dirname "$0")/../.."
[[ $EUID -eq 0 ]] || { echo "als root ausführen" >&2; exit 1; }
id polder >/dev/null 2>&1 || useradd --system --user-group --no-create-home --shell /usr/sbin/nologin polder

. deploy/lib/polder-i18n.sh
. deploy/lib/polder-fs.sh

fail=0
ok() { printf 'ok   %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }

base=$(mktemp -d /run/polder-fs-test.XXXXXX)   # Elternordner gehört root (nicht /tmp: für alle beschreibbar)
trap 'rm -rf "$base"' EXIT
chmod 0755 "$base"
area=$base/lib-polder            # wie /var/lib/polder: gehört polder
install -d -o polder -g polder -m 2770 "$area"
victim=$base/victim              # gehört root, polder hat keinen Zugriff
install -d -o root -g root -m 0700 "$victim"
printf 'geheim\n' > "$victim/file"
chmod 0600 "$victim/file"

# 1. Verzeichnis gegen Symlink getauscht → kein chown/chmod des Ziels
runuser -u polder -- ln -s "$victim" "$area/clients"
if polder_dir "$area/clients" 2770 2>/dev/null; then bad "polder_dir folgt Symlink ohne Fehler"; fi
[[ $(stat -c '%U %a' "$victim") == "root 700" ]] && ok "Symlink-Ziel von polder_dir unverändert" || bad "Symlink-Ziel verändert: $(stat -c '%U %a' "$victim")"
rm -f "$area/clients"

# 2. Datei schreiben, Ziel bzw. Temporärname als Symlink vorbereitet → Ziel unverändert
runuser -u polder -- mkdir "$area/clients"
runuser -u polder -- ln -s "$victim/file" "$area/clients/macos-src.tar.gz.new"
runuser -u polder -- ln -s "$victim/file" "$area/clients/macos-src.tar.gz"
printf 'inhalt\n' | polder_write "$area/clients/macos-src.tar.gz" 0640
[[ $(cat "$victim/file") == geheim && $(stat -c '%U %a' "$victim/file") == "root 600" ]] && ok "Symlink-Ziel von polder_write unverändert" || bad "Symlink-Ziel überschrieben"
[[ ! -L $area/clients/macos-src.tar.gz && $(cat "$area/clients/macos-src.tar.gz") == inhalt ]] && ok "Datei ersetzt den Symlink" || bad "Datei nicht geschrieben"
[[ $(stat -c '%U %a' "$area/clients/macos-src.tar.gz") == "polder 640" ]] && ok "Besitzer polder, 0640" || bad "Rechte: $(stat -c '%U %a' "$area/clients/macos-src.tar.gz")"

# 3. Eltern-Ordner gegen Symlink getauscht (tiefer Pfad) → nichts im Ziel angelegt
runuser -u polder -- mv "$area/clients" "$area/clients.alt"
runuser -u polder -- ln -s "$victim" "$area/spool"
polder_dir "$area/spool/import" 2770 2>/dev/null || true
[[ ! -e $victim/import ]] && ok "kein Ordner im Ziel eines getauschten Elternordners" || bad "Ordner im Ziel angelegt"

# 3b. vorhandener Ordner hinter getauschtem Elternordner → Besitzer/Rechte des Ziels unverändert
install -d -o root -g root -m 0700 "$victim/import"
polder_dir "$area/spool/import" 2770 2>/dev/null && bad "polder_dir hinter Symlink ohne Fehler"
[[ $(stat -c '%U %a' "$victim/import") == "root 700" ]] && ok "Ziel hinter getauschtem Elternordner unverändert" || bad "Ziel verändert: $(stat -c '%U %a' "$victim/import")"
rm -f "$area/spool"

# 3c. Ordner fremden Besitzers im polder-Bereich (z. B. von polder-api angelegt) → wird polder übereignet
install -d -o nobody -m 0700 "$area/restic"
polder_dir "$area/restic" 2770
[[ $(stat -c '%U %a' "$area/restic") == "polder 2770" ]] && ok "fremder Ordner im polder-Bereich übereignet" || bad "fremder Ordner: $(stat -c '%U %a' "$area/restic")"

# 4. Normalfall: Ordner in polder-Bereich und unterhalb eines root-Ordners
polder_dir "$area/new/sub" 2770
[[ $(stat -c '%U %a' "$area/new/sub") == "polder 2770" ]] && ok "polder_dir legt an (polder-Bereich)" || bad "polder_dir: $(stat -c '%U %a' "$area/new/sub")"
polder_dir "$base/rootarea" 2770
[[ $(stat -c '%U %a' "$base/rootarea") == "polder 2770" ]] && ok "polder_dir legt an (root-Bereich)" || bad "polder_dir root-Bereich"
polder_controls "$area/x" && ok "polder_controls erkennt polder-Bereich" || bad "polder_controls polder-Bereich"
polder_controls "$base/y" && bad "polder_controls meldet root-Bereich" || ok "polder_controls: root-Bereich"

# 5. polder-build-clients nutzt polder_dir/polder_write statt root-tar/chown/chmod im polder-Bereich
if grep -nE 'tar -c[a-z]*f "\$MACOS_DIR|chown [^#]*\$MACOS_DIR|chmod [^#]*\$MACOS_DIR|install -d[^#]*\$MACOS_DIR' deploy/bin/polder-build-clients; then
    bad "polder-build-clients schreibt als root in MACOS_DIR"
else
    ok "polder-build-clients ohne Root-Schreibzugriffe auf MACOS_DIR"
fi

exit "$fail"
