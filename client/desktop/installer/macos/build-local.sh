#!/bin/bash
# Baut „Polder.pkg“ direkt auf einem Mac (Intel oder Apple Silicon) und installiert es – Ersatz für den
# CI-Job „desktop-macos“, wenn kein Artefakt verfügbar ist. Aufruf aus einem entpackten Quellstand:
#
#   bash client/desktop/installer/macos/build-local.sh            # für diesen Mac (Intel bzw. Apple Silicon)
#   UNIVERSAL=1 bash client/desktop/installer/macos/build-local.sh   # Universal-Paket (beide Prozessoren)
#   NO_INSTALL=1 …                                                   # nur bauen, nicht installieren
#
# Braucht die Xcode-Kommandozeilenwerkzeuge (fragt sonst nach der Installation). Go und die Wails-CLI landen
# nur in ~/.polder-build (nichts systemweit). Am Ende fragt „sudo installer“ nach dem Mac-Passwort.
# Ein lokal gebautes Paket ist nicht in Quarantäne – Gatekeeper meldet es also nicht als „beschädigt“.
set -euo pipefail

RESTIC_VERSION="${RESTIC_VERSION:-0.18.1}"
WAILS_VERSION="v2.16.0"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
client="$(cd "$here/../../.." && pwd)"
# POLDER_BUILD_WORK: eigener Arbeitsordner (z. B. temporär; build-macos.sh des Servers löscht ihn danach)
work="${POLDER_BUILD_WORK:-$HOME/.polder-build}"
# Sprache der Ausgaben: LC_ALL/LC_MESSAGES/LANG, sonst bevorzugte Sprache des Benutzers; Standard Englisch
lang=en
case "${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}" in
  de*) lang=de ;;
  en* | C | POSIX | C.*) ;;
  *) /usr/bin/defaults read -g AppleLanguages 2>/dev/null | sed -n '2p' | grep -qi 'de' && lang=de ;;
esac
# msg "English" "Deutsch"
msg() { if [ "$lang" = de ]; then printf '%s' "$2"; else printf '%s' "$1"; fi; }
step() { printf '\n==> %s\n' "$*"; }

[ "$(uname -s)" = Darwin ] || { { msg "macOS only." "Nur auf macOS."; echo; } >&2; exit 1; }
if ! xcode-select -p >/dev/null 2>&1; then
  xcode-select --install || true
  { msg "Please finish the installation of the Xcode command line tools in the dialog and run this command again." "Bitte die Installation der Xcode-Kommandozeilenwerkzeuge im Dialog abschließen und den Befehl danach erneut ausführen."; echo; } >&2
  exit 1
fi

case "$(uname -m)" in
  x86_64) arch=amd64 ;;
  arm64) arch=arm64 ;;
  *) echo "Unknown architecture: $(uname -m)" >&2; exit 1 ;;
esac
mkdir -p "$work"
# aus einem ZIP entpackt fehlen ggf. die Ausführungsrechte (die Paket-Skripte brauchen sie)
chmod +x "$here/build-pkg.sh" "$here/scripts/"* "$client/desktop/scripts/fetch-restic.sh"
export GOPATH="$work/gopath" GOCACHE="$work/gocache" GOTOOLCHAIN=auto
export PATH="$work/go/bin:$GOPATH/bin:$PATH"

step "$(msg "Providing Go" "Go bereitstellen")"
if ! "$work/go/bin/go" version >/dev/null 2>&1; then
  ver="$(curl -fsSL 'https://go.dev/VERSION?m=text' | head -1)"
  case "$ver" in go1.*) ;; *) echo "Cannot determine the Go version: $ver" >&2; exit 1 ;; esac
  curl -fsSL "https://go.dev/dl/${ver}.darwin-${arch}.tar.gz" | tar -xz -C "$work"
fi
go version

step "Wails-CLI ${WAILS_VERSION}"
go install "github.com/wailsapp/wails/v2/cmd/wails@${WAILS_VERSION}"

# POLDER_VERSION: Version des Servers (build-macos.sh), sonst ein lokaler Stand
version="${POLDER_VERSION:-v0.0.0-mac-$(date +%Y%m%d%H%M)}"
ldflags="-s -w -X github.com/LuMa-Medien/polder/client/internal/version.Version=${version}"
if [ "${UNIVERSAL:-0}" = 1 ]; then platform=darwin/universal; arches="arm64 amd64"; else platform="darwin/${arch}"; arches="$arch"; fi

step "$(msg "Building the app" "Oberfläche bauen") (${platform})"
(cd "$client/desktop" && wails build -clean -skipbindings -platform "$platform" -trimpath -ldflags "$ldflags")
app="$client/desktop/build/bin/Polder.app"
lipo -info "$app/Contents/MacOS/Polder"

step "$(msg "Building the service" "Dienst bauen") (polder-agent)"
mkdir -p "$client/dist"
parts=()
for a in $arches; do
  (cd "$client" && CGO_ENABLED=0 GOOS=darwin GOARCH="$a" go build -trimpath -ldflags "$ldflags" -o "dist/polder-agent-$a" ./cmd/polder-agent)
  parts+=("$client/dist/polder-agent-$a")
done
lipo -create -output "$client/dist/polder-agent" "${parts[@]}"
lipo -info "$client/dist/polder-agent"

step "restic ${RESTIC_VERSION} $(msg "download and verify" "laden und prüfen")"
"$client/desktop/scripts/fetch-restic.sh" "$RESTIC_VERSION" "$client/dist"

# Lizenz und Hinweise zu Drittkomponenten in die App (vor dem Signieren)
cp "$client/../LICENSE" "$app/Contents/Resources/LICENSE.txt"
cp "$client/notices/macos.txt" "$app/Contents/Resources/THIRD_PARTY_NOTICES.txt"

step "$(msg "Ad-hoc signing" "Ad-hoc signieren")"
codesign --force --sign - "$client/dist/polder-agent" "$client/dist/restic"
codesign --force --deep --sign - "$app"
codesign --verify --deep --strict "$app"

step "$(msg "Building the package" "Paket bauen")"
"$here/build-pkg.sh" --app "$app" --agent "$client/dist/polder-agent" --restic "$client/dist/restic" \
  --version "$version" --license "$client/../LICENSE" --out "$client/dist/Polder.pkg"

if [ "${NO_INSTALL:-0}" = 1 ]; then
  echo "Package: $client/dist/Polder.pkg"
  exit 0
fi
step "$(msg "Installing (asks for the Mac password)" "Installieren (fragt nach dem Mac-Passwort)")"
sudo installer -pkg "$client/dist/Polder.pkg" -target /
echo
msg 'Done. "Polder" opens and shows the pairing code.' 'Fertig. „Polder“ öffnet sich und zeigt den Kopplungscode.'; echo
msg 'Once: System Settings -> Privacy & Security -> Full Disk Access -> "+" ->' 'Einmalig: Systemeinstellungen → Datenschutz & Sicherheit → Festplattenvollzugriff → „+“ →'; echo
msg '  add /Library/Application Support/Polder Agent/polder-agent and turn it on.' '  /Library/Application Support/Polder Agent/polder-agent hinzufügen und einschalten.'; echo
