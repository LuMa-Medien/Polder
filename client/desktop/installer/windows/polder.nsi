; Polder – Windows-Installer (NSIS 3, Unicode, unsigniert)
;
; Installiert nach %ProgramFiles%\Polder\:
;   Polder.exe   Oberfläche (Wails)
;   polder-agent.exe   Dienst „Polder Agent“ (Backups, Wiederherstellung, Datei-Sync)
;   restic.exe       restic (feste Version, im Build gegen SHA256SUMS geprüft)
;   LICENSE.txt, THIRD_PARTY_NOTICES.txt   Lizenz von Polder und Hinweise zu Drittkomponenten (wenn beim Bau angegeben)
; richtet den Dienst ein (polder-agent install-service --gui-user <angemeldeter Benutzer>), legt
; Startmenü-Verknüpfung und Autostart der Oberfläche an. Update = Installer erneut ausführen
; (Dienst stoppen, Dateien ersetzen, Dienst neu einrichten und starten). Konfiguration, Kopplung und
; Sync-Zustand liegen in %ProgramData%\Polder Agent und bleiben dabei erhalten.
;
; Bauen (siehe client/desktop/README.md und .github/workflows/client.yml):
;   makensis -DVERSION=1.0.0 -DVIVERSION=1.0.0.0 -DGUI_EXE="…\Polder.exe" \
;            -DAGENT_EXE="…\polder-agent.exe" -DRESTIC_EXE="…\restic.exe" \
;            [-DLICENSE_TXT="…\LICENSE" -DNOTICES_TXT="…\client\notices\windows.txt"] \
;            -DOUTFILE="…\Polder-Setup.exe" polder.nsi
;
; Sprache: Englisch (Standard) oder Deutsch nach der Anzeigesprache von Windows (MUI2, Sprach-Rückfall = erste Sprache).
; Kommandozeile des Installers:  /S  (still, ohne Oberfläche)   /D=Pfad (Zielordner, muss zuletzt stehen)
; Kommandozeile des Deinstallers: /S  (still; Daten bleiben)   /PURGE  (still: auch Daten löschen)

Unicode true
ManifestDPIAware true
SetCompressor /SOLID lzma
RequestExecutionLevel admin
CRCCheck on

!ifndef VERSION
  !define VERSION "0.0.0"
!endif
!ifndef VIVERSION
  !define VIVERSION "0.0.0.0"
!endif
!ifndef OUTFILE
  !define OUTFILE "Polder-Setup.exe"
!endif
!ifndef GUI_EXE
  !error "GUI_EXE fehlt (-DGUI_EXE=...\Polder.exe)"
!endif
!ifndef AGENT_EXE
  !error "AGENT_EXE fehlt (-DAGENT_EXE=...\polder-agent.exe)"
!endif
!ifndef RESTIC_EXE
  !error "RESTIC_EXE fehlt (-DRESTIC_EXE=...\restic.exe)"
!endif

!define APPNAME "Polder"
!define COMPANY "LuMa Medien"
!define GUI_NAME "Polder.exe"
!define SERVICE_NAME "PolderAgent"
!define UNINST_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\Polder"
!define RUN_KEY "Software\Microsoft\Windows\CurrentVersion\Run"
!define WEBVIEW2_GUID "{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}"
; Systemprogramme immer mit vollem Pfad (der Installer läuft erhöht; ein gleichnamiges Programm im
; Arbeitsverzeichnis oder im PATH des Benutzers würde sonst mit Administratorrechten ausgeführt).
!define POWERSHELL '"$SYSDIR\WindowsPowerShell\v1.0\powershell.exe"'

Name "${APPNAME}"
OutFile "${OUTFILE}"
InstallDir "$PROGRAMFILES64\Polder"
InstallDirRegKey HKLM "Software\Polder" "InstallDir"
BrandingText "${APPNAME} ${VERSION}"

VIProductVersion "${VIVERSION}"
!macro VERSIONINFO LANGID DESC
  VIAddVersionKey /LANG=${LANGID} "ProductName" "${APPNAME}"
  VIAddVersionKey /LANG=${LANGID} "CompanyName" "${COMPANY}"
  VIAddVersionKey /LANG=${LANGID} "FileDescription" "${DESC}"
  VIAddVersionKey /LANG=${LANGID} "FileVersion" "${VERSION}"
  VIAddVersionKey /LANG=${LANGID} "ProductVersion" "${VERSION}"
  VIAddVersionKey /LANG=${LANGID} "LegalCopyright" "${COMPANY}"
!macroend
!insertmacro VERSIONINFO 1033 "${APPNAME} - Installer"
!insertmacro VERSIONINFO 1031 "${APPNAME} – Installer"

!include "MUI2.nsh"
!include "LogicLib.nsh"
!include "FileFunc.nsh"
!include "x64.nsh"

!insertmacro GetSize
!insertmacro un.GetParameters
!insertmacro un.GetOptions

!define MUI_ICON "..\..\build\windows\icon.ico"
!define MUI_UNICON "..\..\build\windows\icon.ico"
!define MUI_ABORTWARNING
!define MUI_WELCOMEPAGE_TITLE "$(STR_WELCOME_TITLE)"
!define MUI_WELCOMEPAGE_TEXT "$(STR_WELCOME_TEXT)"
!define MUI_FINISHPAGE_TITLE "$(STR_FINISH_TITLE)"
!define MUI_FINISHPAGE_TEXT "$(STR_FINISH_TEXT)"
!define MUI_FINISHPAGE_RUN
!define MUI_FINISHPAGE_RUN_TEXT "$(STR_FINISH_RUN)"
!define MUI_FINISHPAGE_RUN_FUNCTION LaunchGUI

!insertmacro MUI_PAGE_WELCOME
!insertmacro MUI_PAGE_INSTFILES
!insertmacro MUI_PAGE_FINISH

!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES

; Sprachen: Englisch ist Standard (erste Sprache); MUI wählt nach der Anzeigesprache des Benutzers, sonst Englisch.
!insertmacro MUI_LANGUAGE "English"
!insertmacro MUI_LANGUAGE "German"
LangString STR_WELCOME_TITLE ${LANG_ENGLISH} "Install ${APPNAME} ${VERSION}"
LangString STR_WELCOME_TITLE ${LANG_GERMAN} "${APPNAME} ${VERSION} installieren"
LangString STR_WELCOME_TEXT ${LANG_ENGLISH} "This wizard installs the $\"${APPNAME}$\" app and the background service $\"Polder Agent$\" for backups and file sync.$\r$\n$\r$\nAn existing installation is updated; configuration and pairing are kept. Running backups are briefly interrupted for this and resumed later.$\r$\n$\r$\nNote: This installer is not signed. Windows SmartScreen may therefore show a warning ($\"More info$\" -> $\"Run anyway$\")."
LangString STR_WELCOME_TEXT ${LANG_GERMAN} "Dieser Assistent installiert die Oberfläche „${APPNAME}“ und den Hintergrunddienst „Polder Agent“ für Backups und Datei-Sync.$\r$\n$\r$\nEine vorhandene Installation wird aktualisiert; Konfiguration und Kopplung bleiben erhalten. Laufende Sicherungen werden dafür kurz unterbrochen und später fortgesetzt.$\r$\n$\r$\nHinweis: Dieser Installer ist nicht signiert. Windows SmartScreen zeigt deshalb ggf. eine Warnung („Weitere Informationen“ → „Trotzdem ausführen“)."
LangString STR_FINISH_TITLE ${LANG_ENGLISH} "${APPNAME} is installed"
LangString STR_FINISH_TITLE ${LANG_GERMAN} "${APPNAME} ist installiert"
LangString STR_FINISH_TEXT ${LANG_ENGLISH} "The $\"Polder Agent$\" service is running. Open ${APPNAME}, pair the computer with your account and set the backup password in the web app."
LangString STR_FINISH_TEXT ${LANG_GERMAN} "Der Dienst „Polder Agent“ läuft. Öffnen Sie ${APPNAME}, koppeln Sie den Computer mit Ihrem Konto und legen Sie im Web das Backup-Passwort fest."
LangString STR_FINISH_RUN ${LANG_ENGLISH} "Open ${APPNAME} now"
LangString STR_FINISH_RUN ${LANG_GERMAN} "${APPNAME} jetzt öffnen"
LangString STR_FILEDESC ${LANG_ENGLISH} "${APPNAME} - Installer"
LangString STR_FILEDESC ${LANG_GERMAN} "${APPNAME} – Installer"
LangString STR_STOPPING_SERVICE ${LANG_ENGLISH} "Stopping the $\"Polder Agent$\" service ..."
LangString STR_STOPPING_SERVICE ${LANG_GERMAN} "Dienst „Polder Agent“ wird angehalten …"
LangString STR_WV2_PRESENT ${LANG_ENGLISH} "WebView2 runtime present ($0)"
LangString STR_WV2_PRESENT ${LANG_GERMAN} "WebView2-Laufzeit vorhanden ($0)"
LangString STR_WV2_DOWNLOAD ${LANG_ENGLISH} "Downloading and installing the WebView2 runtime from Microsoft ..."
LangString STR_WV2_DOWNLOAD ${LANG_GERMAN} "WebView2-Laufzeit wird von Microsoft geladen und installiert …"
LangString STR_WV2_DONE ${LANG_ENGLISH} "WebView2 installer finished (code $0)"
LangString STR_WV2_DONE ${LANG_GERMAN} "WebView2-Installer beendet (Code $0)"
LangString STR_WV2_FAILED ${LANG_ENGLISH} "WebView2 could not be downloaded or verified (code $0). The app offers to install it on first start."
LangString STR_WV2_FAILED ${LANG_GERMAN} "WebView2 konnte nicht geladen oder nicht geprüft werden (Code $0). Die Oberfläche bietet die Installation beim ersten Start an."
LangString STR_NEED_64 ${LANG_ENGLISH} "${APPNAME} requires 64-bit Windows."
LangString STR_NEED_64 ${LANG_GERMAN} "${APPNAME} benötigt ein 64-Bit-Windows."
LangString STR_ACL_FAILED ${LANG_ENGLISH} "The permissions of the program folder could not be set (code $0):$\r$\n$INSTDIR"
LangString STR_ACL_FAILED ${LANG_GERMAN} "Die Rechte des Programmordners konnten nicht gesetzt werden (Code $0):$\r$\n$INSTDIR"
LangString STR_GUI_USER ${LANG_ENGLISH} "Allowing the app for user $\"$R0$\""
LangString STR_GUI_USER ${LANG_GERMAN} "Oberfläche für Benutzer „$R0“ freigeben"
LangString STR_NO_USER ${LANG_ENGLISH} "Note: No signed-in user detected. Later run as administrator: polder-agent install-service --gui-user <user>"
LangString STR_NO_USER ${LANG_GERMAN} "Hinweis: Kein angemeldeter Benutzer erkannt. Später als Administrator ausführen: polder-agent install-service --gui-user <Benutzer>"
LangString STR_SVC_ERR_DETAIL ${LANG_ENGLISH} "Error setting up the service (code $0)"
LangString STR_SVC_ERR_DETAIL ${LANG_GERMAN} "Fehler beim Einrichten des Dienstes (Code $0)"
LangString STR_SVC_ERR_BOX ${LANG_ENGLISH} "The $\"Polder Agent$\" service could not be set up (code $0).$\r$\n$\r$\nDetails are in the installation log. Please run as administrator:$\r$\n$\"$INSTDIR\polder-agent.exe$\" install-service --gui-user <user>"
LangString STR_SVC_ERR_BOX ${LANG_GERMAN} "Der Dienst „Polder Agent“ konnte nicht eingerichtet werden (Code $0).$\r$\n$\r$\nDetails stehen im Installationsprotokoll. Bitte als Administrator ausführen:$\r$\n$\"$INSTDIR\polder-agent.exe$\" install-service --gui-user <Benutzer>"
LangString STR_DONE ${LANG_ENGLISH} "Done. The $\"Polder Agent$\" service is running."
LangString STR_DONE ${LANG_GERMAN} "Fertig. Dienst „Polder Agent“ läuft."
LangString STR_KEEP_SILENT ${LANG_ENGLISH} "Configuration and pairing are kept ($R1\Polder Agent)."
LangString STR_KEEP_SILENT ${LANG_GERMAN} "Konfiguration und Kopplung bleiben erhalten ($R1\Polder Agent)."
LangString STR_KEEP_ASK ${LANG_ENGLISH} "Do you want to keep the configuration, pairing and sync state of this computer?$\r$\n$\r$\n$R1\Polder Agent$\r$\n$\r$\nYes = keep (e.g. for a later reinstall)$\r$\nNo = delete everything (the device must be paired again afterwards)"
LangString STR_KEEP_ASK ${LANG_GERMAN} "Sollen Konfiguration, Kopplung und Sync-Zustand dieses Computers behalten werden?$\r$\n$\r$\n$R1\Polder Agent$\r$\n$\r$\nJa = behalten (z. B. für eine spätere Neuinstallation)$\r$\nNein = alles löschen (das Gerät muss danach neu gekoppelt werden)"


; --- Hilfsfunktionen ---------------------------------------------------------------------------------

; Oberfläche mit den Rechten des angemeldeten Benutzers starten (der Installer läuft erhöht; über
; explorer.exe wird die Oberfläche nicht als Administrator gestartet).
Function LaunchGUI
  Exec '"$WINDIR\explorer.exe" "$INSTDIR\${GUI_NAME}"'
FunctionEnd

; Ergebnis in $R0: „RECHNER\Benutzer“ des an der Konsole angemeldeten Benutzers, sonst „“.
; Der Installer läuft erhöht – bei „Als Administrator mit anderem Konto“ wäre der Benutzer des Installers
; der falsche. Deshalb wird der interaktive Benutzer erfragt; Ersatz ist der Benutzer des Installers.
Function GetInteractiveUser
  Push $0
  Push $1
  Push $2
  StrCpy $R0 ""
  nsExec::ExecToStack '${POWERSHELL} -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "(Get-CimInstance Win32_ComputerSystem).UserName"'
  Pop $0 ; Exitcode
  Pop $1 ; Ausgabe
  ${If} $0 == 0
    ; Zeilenumbrüche am Ende entfernen
    StrCpy $R0 $1
    ${Do}
      StrCpy $0 $R0 1 -1
      ${If} $0 == "$\r"
      ${OrIf} $0 == "$\n"
      ${OrIf} $0 == " "
        StrCpy $R0 $R0 -1
      ${Else}
        ${ExitDo}
      ${EndIf}
    ${Loop}
  ${EndIf}
  ${If} $R0 == ""
    ReadEnvStr $0 "USERDOMAIN"
    ReadEnvStr $1 "USERNAME"
    StrCpy $2 $1 1 -1 ; Computerkonten (SYSTEM, RECHNER$) sind kein Benutzer
    ${If} $1 != ""
    ${AndIf} $1 != "SYSTEM"
    ${AndIf} $2 != "$$"
      ${If} $0 != ""
        StrCpy $R0 "$0\$1"
      ${Else}
        StrCpy $R0 "$1"
      ${EndIf}
    ${EndIf}
  ${EndIf}
  Pop $2
  Pop $1
  Pop $0
FunctionEnd

; Dienst anhalten und warten (läuft er nicht oder gibt es ihn nicht, ist das in Ordnung).
Function StopService
  DetailPrint "$(STR_STOPPING_SERVICE)"
  nsExec::ExecToLog '"$SYSDIR\net.exe" stop ${SERVICE_NAME}'
  Pop $0
FunctionEnd

Function StopGUI
  nsExec::ExecToLog '"$SYSDIR\taskkill.exe" /F /IM "${GUI_NAME}"'
  Pop $0
  Sleep 500
FunctionEnd

; WebView2-Laufzeit (für die Oberfläche): vorhanden ab Windows 11 und neueren Windows-10-Ständen.
Function EnsureWebView2
  ClearErrors
  ReadRegStr $0 HKLM "SOFTWARE\WOW6432Node\Microsoft\EdgeUpdate\Clients\${WEBVIEW2_GUID}" "pv"
  ${If} $0 == ""
    ReadRegStr $0 HKCU "Software\Microsoft\EdgeUpdate\Clients\${WEBVIEW2_GUID}" "pv"
  ${EndIf}
  ${If} $0 != ""
  ${AndIf} $0 != "0.0.0.0"
    DetailPrint "$(STR_WV2_PRESENT)"
    Return
  ${EndIf}
  DetailPrint "$(STR_WV2_DOWNLOAD)"
  ; Nicht nach $TEMP: der Ordner gehört dem (nicht erhöhten) Benutzer, ein anderes Programm könnte die
  ; Datei zwischen Download und Start mit Administratorrechten austauschen. Der Ordner unter $INSTDIR ist
  ; nur für Administratoren beschreibbar; vor dem Start wird die Microsoft-Signatur geprüft.
  StrCpy $1 "$INSTDIR\webview2-setup"
  RMDir /r "$1"
  CreateDirectory "$1"
  nsExec::ExecToLog '${POWERSHELL} -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "$$ErrorActionPreference = \"Stop\"; [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12; $$f = \"$1\MicrosoftEdgeWebview2Setup.exe\"; Invoke-WebRequest -UseBasicParsing -Uri https://go.microsoft.com/fwlink/p/?LinkId=2124703 -OutFile $$f; $$s = Get-AuthenticodeSignature -FilePath $$f; if ($$s.Status -ne \"Valid\" -or $$s.SignerCertificate.Subject -notmatch \"O=Microsoft Corporation\") { Remove-Item -Force $$f; exit 5 }"'
  Pop $0
  ${If} $0 == 0
  ${AndIf} ${FileExists} "$1\MicrosoftEdgeWebview2Setup.exe"
    ExecWait '"$1\MicrosoftEdgeWebview2Setup.exe" /silent /install' $0
    DetailPrint "$(STR_WV2_DONE)"
  ${Else}
    DetailPrint "$(STR_WV2_FAILED)"
  ${EndIf}
  RMDir /r "$1"
FunctionEnd

Function .onInit
  ${IfNot} ${RunningX64}
    MessageBox MB_ICONSTOP|MB_OK "$(STR_NEED_64)"
    Abort
  ${EndIf}
  SetRegView 64
  ; $INSTDIR aus der vorhandenen Installation bzw. dem Standard (64-Bit-Programmordner)
  ReadRegStr $0 HKLM "Software\Polder" "InstallDir"
  ${If} $0 != ""
    StrCpy $INSTDIR $0
  ${EndIf}
FunctionEnd

; --- Installation -----------------------------------------------------------------------------------------

Section "Install"
  SetRegView 64
  SetShellVarContext all
  SetOutPath "$INSTDIR"

  ; Update: Dienst und Oberfläche beenden, damit die Dateien ersetzt werden können
  Call StopGUI
  Call StopService

  ; Programmordner nur für SYSTEM/Administratoren beschreibbar (Benutzer lesen und ausführen): polder-agent.exe
  ; und restic.exe laufen als SYSTEM. Außerhalb von „Programme“ (/D=C:\…) erbten neue Ordner sonst
  ; „Authentifizierte Benutzer: Ändern“ von der Laufwerkswurzel.
  nsExec::ExecToLog '"$SYSDIR\icacls.exe" "$INSTDIR" /setowner *S-1-5-32-544 /T /C /Q'
  Pop $0
  nsExec::ExecToLog '"$SYSDIR\icacls.exe" "$INSTDIR" /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F *S-1-5-32-545:(OI)(CI)RX /T /C /Q'
  Pop $0
  ${If} $0 != 0
    MessageBox MB_ICONSTOP|MB_OK "$(STR_ACL_FAILED)" /SD IDOK
    SetErrorLevel 4
    Abort
  ${EndIf}

  File "/oname=${GUI_NAME}" "${GUI_EXE}"
  File "/oname=polder-agent.exe" "${AGENT_EXE}"
  File "/oname=restic.exe" "${RESTIC_EXE}"
  !ifdef LICENSE_TXT
    File "/oname=LICENSE.txt" "${LICENSE_TXT}"
  !endif
  !ifdef NOTICES_TXT
    File "/oname=THIRD_PARTY_NOTICES.txt" "${NOTICES_TXT}"
  !endif

  WriteUninstaller "$INSTDIR\Uninstall.exe"

  Call EnsureWebView2

  ; Dienst einrichten: nur der angemeldete Benutzer darf die lokale Schnittstelle (Token) lesen
  Call GetInteractiveUser
  ${If} $R0 != ""
    DetailPrint "$(STR_GUI_USER)"
    nsExec::ExecToLog '"$INSTDIR\polder-agent.exe" install-service --gui-user "$R0"'
  ${Else}
    DetailPrint "$(STR_NO_USER)"
    nsExec::ExecToLog '"$INSTDIR\polder-agent.exe" install-service'
  ${EndIf}
  Pop $0
  ${If} $0 != 0
    DetailPrint "$(STR_SVC_ERR_DETAIL)"
    MessageBox MB_ICONSTOP|MB_OK "$(STR_SVC_ERR_BOX)" /SD IDOK
    SetErrorLevel 3
    Abort
  ${EndIf}

  ; Verknüpfungen
  CreateShortcut "$SMPROGRAMS\${APPNAME}.lnk" "$INSTDIR\${GUI_NAME}" "" "$INSTDIR\${GUI_NAME}" 0
  ; Oberfläche beim Anmelden minimiert starten (jeder Benutzer kann das in der Oberfläche oder im Task-Manager abschalten)
  WriteRegStr HKLM "${RUN_KEY}" "${APPNAME}" '"$INSTDIR\${GUI_NAME}" --minimized'

  ; Eintrag unter „Apps & Features“
  WriteRegStr HKLM "Software\Polder" "InstallDir" "$INSTDIR"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayName" "${APPNAME}"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKLM "${UNINST_KEY}" "Publisher" "${COMPANY}"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayIcon" "$INSTDIR\${GUI_NAME}"
  WriteRegStr HKLM "${UNINST_KEY}" "InstallLocation" "$INSTDIR"
  WriteRegStr HKLM "${UNINST_KEY}" "UninstallString" '"$INSTDIR\Uninstall.exe"'
  WriteRegStr HKLM "${UNINST_KEY}" "QuietUninstallString" '"$INSTDIR\Uninstall.exe" /S'
  WriteRegDWORD HKLM "${UNINST_KEY}" "NoModify" 1
  WriteRegDWORD HKLM "${UNINST_KEY}" "NoRepair" 1
  ${GetSize} "$INSTDIR" "/S=0K" $0 $1 $2
  IntFmt $0 "0x%08X" $0
  WriteRegDWORD HKLM "${UNINST_KEY}" "EstimatedSize" "$0"

  DetailPrint "$(STR_DONE)"
SectionEnd

; --- Deinstallation ------------------------------------------------------------------------------------------

Section "Uninstall"
  SetRegView 64
  SetShellVarContext all

  nsExec::ExecToLog '"$SYSDIR\taskkill.exe" /F /IM "${GUI_NAME}"'
  Pop $0
  ; Dienst anhalten und entfernen (Konfiguration und Kopplung bleiben dabei erhalten)
  ${If} ${FileExists} "$INSTDIR\polder-agent.exe"
    nsExec::ExecToLog '"$INSTDIR\polder-agent.exe" uninstall-service'
    Pop $0
  ${Else}
    nsExec::ExecToLog '"$SYSDIR\sc.exe" delete ${SERVICE_NAME}'
    Pop $0
  ${EndIf}
  Sleep 1000

  Delete "$INSTDIR\${GUI_NAME}"
  Delete "$INSTDIR\polder-agent.exe"
  Delete "$INSTDIR\restic.exe"
  Delete "$INSTDIR\LICENSE.txt"
  Delete "$INSTDIR\THIRD_PARTY_NOTICES.txt"
  Delete "$INSTDIR\Uninstall.exe"
  RMDir "$INSTDIR"

  Delete "$SMPROGRAMS\${APPNAME}.lnk"
  DeleteRegValue HKLM "${RUN_KEY}" "${APPNAME}"
  DeleteRegKey HKLM "${UNINST_KEY}"
  DeleteRegKey HKLM "Software\Polder"

  ; Konfiguration, Kopplung, Sync-Zustand und Protokolle: auf Wunsch behalten
  ReadEnvStr $R1 "ProgramData"
  ${If} $R1 == ""
    StrCpy $R1 "C:\ProgramData"
  ${EndIf}
  ${un.GetParameters} $R2
  ClearErrors
  ${un.GetOptions} $R2 "/PURGE" $R3
  ${If} ${Errors}
    ${If} ${Silent}
      DetailPrint "$(STR_KEEP_SILENT)"
    ${Else}
      MessageBox MB_YESNO|MB_ICONQUESTION "$(STR_KEEP_ASK)" IDYES keepData
      RMDir /r "$R1\Polder Agent"
      keepData:
    ${EndIf}
  ${Else}
    RMDir /r "$R1\Polder Agent"
  ${EndIf}
SectionEnd
