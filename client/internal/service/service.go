// Package service richtet den Agent als Systemdienst ein: systemd (Linux), launchd-Daemon
// (macOS), Windows-Dienst (LocalSystem, Autostart, Wiederanlauf bei Fehler).
package service

import (
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
)

// Namen des Dienstes.
const (
	SystemdUnitPath = "/etc/systemd/system/polder-agent.service"
	LaunchdLabel    = "com.lumamedien.polder.agent"
	LaunchdPlist    = "/Library/LaunchDaemons/com.lumamedien.polder.agent.plist"
	WindowsName     = "PolderAgent"
	WindowsDisplay  = "Polder Agent"
	Description     = "Polder Agent – Backups und Datei-Sync für Polder"
)

// Executable liefert den absoluten Pfad der laufenden Programmdatei (Symlinks aufgelöst).
func Executable() (string, error) {
	exe, err := os.Executable()
	if err != nil {
		return "", err
	}
	if r, err := filepath.EvalSymlinks(exe); err == nil {
		exe = r
	}
	return filepath.Abs(exe)
}

// SystemdUnit liefert die Unit-Datei. Gehärtet, soweit das Backup es zulässt: Der Dienst
// muss alles lesen (Backup) und überall schreiben können (Wiederherstellung an den
// Originalort), deshalb kein ProtectSystem/ProtectHome/PrivateTmp. Eingeschränkt werden
// Kernel-Zugriffe, Capabilities, Namespaces und Systemaufrufe.
//
// Schonung (docs/BETRIEB.md 15.5): Der Server muss neben dem Backup alle Kundenanfragen zügig beantworten.
// Nice/IOSchedulingClass wirken nur innerhalb der Unit (cgroup v2, Autogroups) – zwischen den Diensten
// entscheiden CPUWeight/IOWeight; CPUQuota (die Hälfte aller Kerne) und die Speichergrenzen gelten immer.
// Alles erben restic, Dumps (pg_dump, mysqldump) und Kompression als Kindprozesse.
func SystemdUnit(exe string) string { return systemdUnit(exe, runtime.NumCPU()) }

// cpuQuota: die Hälfte der Rechenleistung (systemd zählt 100 % je Kern).
func cpuQuota(cpus int) int { return max(1, cpus) * 50 }

func systemdUnit(exe string, cpus int) string {
	return strings.NewReplacer("@EXE@", exe, "@CPUQUOTA@", strconv.Itoa(cpuQuota(cpus))).Replace(`[Unit]
Description=Polder Agent (Backups und Datei-Sync für Polder)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart="@EXE@" run --service
Restart=on-failure
RestartSec=30
TimeoutStopSec=90
KillMode=mixed
# Backups im Hintergrund: Kundendienste (Webserver, PHP-FPM, Datenbanken) haben Vorrang.
# Eigene Werte: systemctl edit polder-agent (Drop-in bleibt bei Updates erhalten).
Nice=15
CPUSchedulingPolicy=batch
IOSchedulingClass=idle
CPUWeight=20
IOWeight=20
CPUQuota=@CPUQUOTA@%
# Ab MemoryHigh wird der Agent gebremst (zuerst sein Seitencache), MemoryMax beendet restic statt
# Kundendienste; wird der Speicher systemweit knapp, trifft der OOM-Killer zuerst den Agent.
MemoryHigh=25%
MemoryMax=40%
OOMScoreAdjust=500
# Härtung
NoNewPrivileges=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
RestrictRealtime=yes
RestrictNamespaces=yes
LockPersonality=yes
MemoryDenyWriteExecute=yes
SystemCallArchitectures=native
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6 AF_NETLINK
CapabilityBoundingSet=CAP_DAC_READ_SEARCH CAP_DAC_OVERRIDE CAP_CHOWN CAP_FOWNER CAP_FSETID CAP_SETUID CAP_SETGID CAP_AUDIT_WRITE CAP_SYS_RESOURCE CAP_KILL CAP_MKNOD
UMask=0077

[Install]
WantedBy=multi-user.target
`)
}

// LaunchdPlistContent liefert den launchd-Daemon (läuft als root).
func LaunchdPlistContent(exe string) string {
	esc := func(s string) string {
		r := strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;")
		return r.Replace(s)
	}
	return fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>Label</key>
	<string>%s</string>
	<key>ProgramArguments</key>
	<array>
		<string>%s</string>
		<string>run</string>
		<string>--service</string>
	</array>
	<key>RunAtLoad</key>
	<true/>
	<key>KeepAlive</key>
	<dict>
		<key>SuccessfulExit</key>
		<false/>
	</dict>
	<key>ThrottleInterval</key>
	<integer>30</integer>
	<key>ProcessType</key>
	<string>Background</string>
	<key>LowPriorityIO</key>
	<true/>
	<key>Nice</key>
	<integer>10</integer>
	<key>StandardErrorPath</key>
	<string>/Library/Logs/Polder Agent/launchd.log</string>
</dict>
</plist>
`, LaunchdLabel, esc(exe))
}
