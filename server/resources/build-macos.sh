#!/bin/bash
# Polder – macOS-App auf diesem Mac bauen und auf dem Polder-Server veröffentlichen, mit einem Befehl:
#
#   curl -fsSL @POLDER_SERVER_URL@/api/v1/clients/macos/build.sh | bash -s -- <Token>
#
# Das Token (2 Stunden gültig, einmal verwendbar) erzeugt ein Administrator unter Verwaltung → Einstellungen →
# Apps und Agent; dort steht auch die fertige Zeile zum Kopieren.
#
# Ablauf: Quellstand des Servers laden → Go, Wails-CLI und restic in einen temporären Ordner laden →
# Polder.pkg (Universal: Apple Silicon und Intel) bauen → in Teilen hochladen → temporären Ordner löschen.
# Nichts wird installiert oder dauerhaft abgelegt. Einzige Voraussetzung: die Xcode-Kommandozeilenwerkzeuge
# (fehlen sie, öffnet sich der Installationsdialog; danach den Befehl noch einmal ausführen).
set -euo pipefail

SERVER='@POLDER_SERVER_URL@'

# Sprache der Ausgaben: LC_ALL/LC_MESSAGES/LANG, sonst bevorzugte Sprache des Benutzers; Standard Englisch
lang=en
case "${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}" in
  de*) lang=de ;;
  en* | C | POSIX | C.*) ;;
  *) /usr/bin/defaults read -g AppleLanguages 2>/dev/null | sed -n '2p' | grep -qi 'de' && lang=de ;;
esac
msg() { if [ "$lang" = de ]; then printf '%s' "$2"; else printf '%s' "$1"; fi; }
step() { printf '\n==> %s\n' "$*"; }
die() { printf '%s\n' "$*" >&2; exit 1; }

# Alles steht in main: bash liest das Skript bei „curl … | bash“ vollständig ein, bevor etwas läuft
main() {
  local token="${1:-}"
  [ "$(uname -s)" = Darwin ] || die "$(msg "macOS only." "Nur auf macOS.")"
  [ -n "$token" ] || die "$(msg "Token missing. Copy the complete command from Administration → Settings → Apps and agent." \
    "Token fehlt. Den vollständigen Befehl aus Verwaltung → Einstellungen → Apps und Agent kopieren.")"
  if ! xcode-select -p >/dev/null 2>&1; then
    xcode-select --install </dev/null || true
    die "$(msg "Please finish installing the Xcode command line tools in the dialog, then run the command again." \
      "Bitte die Installation der Xcode-Kommandozeilenwerkzeuge im Dialog abschließen und den Befehl danach erneut ausführen.")"
  fi

  work="$(mktemp -d "${TMPDIR:-/tmp}/polder-macos-build.XXXXXX")"
  # Aufräumen in jedem Fall (Go legt seinen Modul-Cache schreibgeschützt ab)
  trap 'chmod -R u+w "$work" 2>/dev/null; rm -rf "$work"' EXIT

  step "$(msg "Loading the source of" "Quellstand laden von") $SERVER"
  local code
  code="$(curl -sS --proto '=https' --retry 3 -H "X-Polder-Build-Token: $token" -o "$work/src.tar.gz" -w '%{http_code}' \
    "$SERVER/api/v1/clients/macos/source" </dev/null)" || die "$(msg "Server not reachable." "Server nicht erreichbar.")"
  case "$code" in
    200) ;;
    403) die "$(msg "The token is invalid, already used or expired (2 hours). Create a new command in the administration." \
      "Das Token ist ungültig, schon verwendet oder abgelaufen (2 Stunden). In der Verwaltung einen neuen Befehl erzeugen.")" ;;
    404) die "$(msg "The server has not prepared the source yet. As root on the server: polder-build-clients" \
      "Der Server hat den Quellstand noch nicht bereitgestellt. Auf dem Server als root: polder-build-clients")" ;;
    *) die "$(msg "Download failed (HTTP $code)." "Download fehlgeschlagen (HTTP $code).")" ;;
  esac
  mkdir -p "$work/src"
  tar -xzf "$work/src.tar.gz" -C "$work/src"
  local version restic_version
  version="$(sed -n 's/^VERSION=//p' "$work/src/BUILD_INFO")"
  restic_version="$(sed -n 's/^RESTIC_VERSION=//p' "$work/src/BUILD_INFO")"
  printf '%s %s\n' "$(msg "Version:" "Version:")" "$version"

  # Bauen wie build-local.sh, aber alles im temporären Ordner und ohne Installation
  POLDER_BUILD_WORK="$work/tools" POLDER_VERSION="$version" RESTIC_VERSION="${restic_version:-0.18.1}" UNIVERSAL=1 NO_INSTALL=1 \
    bash "$work/src/client/desktop/installer/macos/build-local.sh" </dev/null
  local pkg="$work/src/client/dist/Polder.pkg"
  [ -f "$pkg" ] || die "$(msg "Build failed: Polder.pkg is missing." "Bau fehlgeschlagen: Polder.pkg fehlt.")"

  step "$(msg "Uploading to the server" "Auf den Server hochladen")"
  local sha n i f
  sha="$(shasum -a 256 "$pkg" | cut -d' ' -f1)"
  (cd "$work" && split -b 8m "$pkg" part.)
  n=0
  for f in "$work"/part.*; do n=$((n + 1)); done
  i=0
  for f in "$work"/part.*; do
    code="$(curl -sS --proto '=https' --retry 3 -X PUT -H "X-Polder-Build-Token: $token" -H "X-Polder-Sha256: $sha" \
      -H "X-Polder-Version: $version" -H 'Content-Type: application/octet-stream' --data-binary "@$f" \
      -o "$work/upload.json" -w '%{http_code}' "$SERVER/api/v1/clients/macos/upload?part=$i&parts=$n" </dev/null)" \
      || die "$(msg "Upload failed." "Upload fehlgeschlagen.")"
    case "$code" in
      200 | 202) ;;
      *) die "$(msg "Upload failed (HTTP $code):" "Upload fehlgeschlagen (HTTP $code):") $(cat "$work/upload.json" 2>/dev/null)" ;;
    esac
    i=$((i + 1))
    printf '  %s/%s\n' "$i" "$n"
  done

  step "$(msg "Done" "Fertig")"
  msg "Polder.pkg is now offered under Devices → Add device:" "Polder.pkg steht jetzt unter Geräte → Gerät hinzufügen bereit:"
  printf ' %s/api/v1/clients/macos/Polder.pkg\n' "$SERVER"
  msg "The temporary build folder is removed." "Der temporäre Bauordner wird gelöscht."
  echo
}

main "$@"
