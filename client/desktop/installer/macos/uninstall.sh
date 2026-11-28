#!/bin/bash
# Remove Polder on macOS: service, app, autostart, programs (output in English or German by system language).
# Polder unter macOS entfernen: Dienst, App, Autostart, Programme. Als Administrator ausführen:
#
#   sudo "/Library/Application Support/Polder Agent/uninstall.sh"            # Konfiguration/Kopplung bleiben
#   sudo "/Library/Application Support/Polder Agent/uninstall.sh" --purge    # alles löschen (neu koppeln nötig)
set -u

SUPPORT="/Library/Application Support/Polder Agent"
# Sprache der Ausgaben: LC_ALL/LC_MESSAGES/LANG, sonst die erste bevorzugte Sprache des Benutzers (macOS); Standard Englisch
lang=en
case "${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}" in
  de*) lang=de ;;
  en* | C | POSIX | C.*) ;;
  *) /usr/bin/defaults read -g AppleLanguages 2>/dev/null | sed -n '2p' | grep -qi 'de' && lang=de ;;
esac
# msg "English" "Deutsch"
msg() { if [ "$lang" = de ]; then printf '%s' "$2"; else printf '%s' "$1"; fi; }
PURGE=0
[ "${1:-}" = "--purge" ] && PURGE=1

if [ "$(id -u)" -ne 0 ]; then
  { msg "Please run with sudo." "Bitte mit sudo ausführen."; echo; } >&2
  exit 1
fi

msg "Removing the service ..." "Dienst wird entfernt …"; echo
if [ -x "$SUPPORT/polder-agent" ]; then
  "$SUPPORT/polder-agent" uninstall-service || true
else
  /bin/launchctl bootout system/com.lumamedien.polder.agent >/dev/null 2>&1 || true
  rm -f /Library/LaunchDaemons/com.lumamedien.polder.agent.plist
fi

msg "Quitting and removing the app ..." "App wird beendet und entfernt …"; echo
/usr/bin/pkill -x "Polder" >/dev/null 2>&1 || true
rm -rf "/Applications/Polder.app"

# Autostart aller Benutzer
for home in /Users/*; do
  [ -d "$home" ] || continue
  rm -f "$home/Library/LaunchAgents/com.lumamedien.polder.plist"
done

msg "Removing the programs ..." "Programme werden entfernt …"; echo
rm -f "$SUPPORT/polder-agent" "$SUPPORT/restic"
if [ "$PURGE" -eq 1 ]; then
  msg "Deleting configuration, pairing, sync state and logs ..." "Konfiguration, Kopplung, Sync-Zustand und Protokolle werden gelöscht …"; echo
  rm -rf "$SUPPORT" "/Library/Logs/Polder Agent"
else
  # uninstall.sh selbst zuletzt; config.json, Token und Daten bleiben für eine spätere Neuinstallation
  rm -f "$SUPPORT/uninstall.sh"
  msg "Configuration and pairing are kept in '${SUPPORT}' (delete with --purge)." "Konfiguration und Kopplung bleiben in '${SUPPORT}' erhalten (mit --purge löschen)."; echo
fi

/usr/sbin/pkgutil --forget com.lumamedien.polder.pkg >/dev/null 2>&1 || true
msg "Polder was removed." "Polder wurde entfernt."; echo
