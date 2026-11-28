#!/bin/bash
# Baut das macOS-Installationspaket „Polder.pkg“ (unsigniert, Universal: arm64 + x86_64).
#
#   build-pkg.sh --app "<Polder.app>" --agent <polder-agent> --restic <restic> \
#                --version 1.2.3 [--license LICENSE] --out Polder.pkg
#
# --license zeigt die Lizenz von Polder im Installer an (Seite „Lizenz“).
#
# --app, --agent und --restic sind bereits Universal-Binaries (lipo) und ad-hoc signiert (codesign -s -);
# das erledigt der CI-Job „desktop-macos“. Das Paket legt ab:
#   /Applications/Polder.app
#   /Library/Application Support/Polder Agent/{polder-agent,restic,uninstall.sh}
# preinstall hält den alten Dienst/die alte App an, postinstall richtet den launchd-Dienst ein
# (polder-agent install-service --gui-user <Benutzer>), schaltet den Autostart der App für den Benutzer ein
# und öffnet die App. Benötigt macOS (pkgbuild, productbuild, PlistBuddy).
set -euo pipefail

APP="" AGENT="" RESTIC="" VERSION="" OUT="" LICENSE=""
while [ $# -gt 0 ]; do
  case "$1" in
    --app) APP="$2"; shift 2 ;;
    --agent) AGENT="$2"; shift 2 ;;
    --restic) RESTIC="$2"; shift 2 ;;
    --version) VERSION="$2"; shift 2 ;;
    --license) LICENSE="$2"; shift 2 ;;
    --out) OUT="$2"; shift 2 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done
for v in APP AGENT RESTIC VERSION OUT; do
  if [ -z "${!v}" ]; then echo "Missing: --$(echo "$v" | tr '[:upper:]' '[:lower:]')" >&2; exit 2; fi
done
[ -d "$APP" ] || { echo "App not found: $APP" >&2; exit 1; }
[ -f "$AGENT" ] || { echo "polder-agent not found: $AGENT" >&2; exit 1; }
[ -f "$RESTIC" ] || { echo "restic not found: $RESTIC" >&2; exit 1; }

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# pkgbuild versteht nur reine Versionsnummern (x.y.z): „v1.2.3-4-gabc“ → „1.2.3“
pkgversion="$(printf '%s' "$VERSION" | sed -E 's/^v//; s/^([0-9]+(\.[0-9]+){0,2}).*/\1/')"
case "$pkgversion" in [0-9]*) ;; *) pkgversion="0.0.0" ;; esac

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
root="$work/root"
support="$root/Library/Application Support/Polder Agent"
mkdir -p "$root/Applications" "$support"

ditto "$APP" "$root/Applications/Polder.app"
install -m 755 "$AGENT" "$support/polder-agent"
install -m 755 "$RESTIC" "$support/restic"
install -m 755 "$here/uninstall.sh" "$support/uninstall.sh"

# Die App darf nicht „relokatibel“ sein (sonst aktualisiert der Installer eine beliebige Kopie irgendwo auf der Platte)
pkgbuild --analyze --root "$root" "$work/components.plist" >/dev/null
count="$(/usr/libexec/PlistBuddy -c 'Print' "$work/components.plist" | grep -c 'BundleIsRelocatable' || true)"
for ((i = 0; i < count; i++)); do
  /usr/libexec/PlistBuddy -c "Set :$i:BundleIsRelocatable false" "$work/components.plist"
  /usr/libexec/PlistBuddy -c "Set :$i:BundleOverwriteAction upgrade" "$work/components.plist" || true
done

pkgbuild --root "$root" \
  --component-plist "$work/components.plist" \
  --identifier "com.lumamedien.polder.pkg" \
  --version "$pkgversion" \
  --install-location "/" \
  --scripts "$here/scripts" \
  "$work/Polder-component.pkg"

mkdir -p "$work/resources"
# je Sprache ein Ordner (en.lproj = Standard, de.lproj); der Installer wählt nach der Systemsprache
cp -R "$here/resources/." "$work/resources/"
lic=""
if [ -n "$LICENSE" ]; then
  [ -f "$LICENSE" ] || { echo "License not found: $LICENSE" >&2; exit 1; }
  cp "$LICENSE" "$work/resources/LICENSE.txt"
  lic='<license file="LICENSE.txt" mime-type="text/plain"/>'
fi
sed -e "s/@VERSION@/$pkgversion/g" -e "s#@LICENSE@#$lic#" "$here/distribution.xml" > "$work/distribution.xml"

productbuild --distribution "$work/distribution.xml" \
  --resources "$work/resources" \
  --package-path "$work" \
  --version "$pkgversion" \
  "$OUT"

echo "Package created: $OUT"
pkgutil --check-signature "$OUT" 2>&1 | head -3 || true
