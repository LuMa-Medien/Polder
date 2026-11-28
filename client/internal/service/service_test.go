package service

import (
	"strings"
	"testing"
)

func TestSystemdUnit(t *testing.T) {
	u := SystemdUnit("/usr/local/bin/polder-agent")
	for _, want := range []string{
		`ExecStart="/usr/local/bin/polder-agent" run --service`,
		"Restart=on-failure", "WantedBy=multi-user.target", "NoNewPrivileges=yes", "CAP_DAC_READ_SEARCH",
		// Schonung des laufenden Betriebs
		"Nice=15", "IOSchedulingClass=idle", "CPUWeight=20", "IOWeight=20", "CPUQuota=", "MemoryHigh=25%",
		"MemoryMax=40%", "OOMScoreAdjust=500",
	} {
		if !strings.Contains(u, want) {
			t.Errorf("fehlt %q", want)
		}
	}
	// Diese Härtungen würden Backup bzw. Wiederherstellung verhindern
	for _, bad := range []string{"ProtectSystem=", "ProtectHome=", "PrivateTmp=", "ReadOnlyPaths="} {
		if strings.Contains(u, bad) {
			t.Errorf("%s verhindert Backup/Wiederherstellung", bad)
		}
	}
}

func TestSystemdUnitCPUQuota(t *testing.T) {
	// kleiner Server: 2 Kerne → höchstens einer; 1 Kern → die Hälfte; 8 Kerne → vier
	for cpus, want := range map[int]string{2: "CPUQuota=100%\n", 1: "CPUQuota=50%\n", 8: "CPUQuota=400%\n", 0: "CPUQuota=50%\n"} {
		if u := systemdUnit("/x", cpus); !strings.Contains(u, want) || strings.Contains(u, "@") {
			t.Errorf("%d Kerne: %s", cpus, u)
		}
	}
}

func TestLaunchdPlist(t *testing.T) {
	p := LaunchdPlistContent("/Applications/Polder.app/Contents/MacOS/polder-agent & co")
	if !strings.Contains(p, "<string>com.lumamedien.polder.agent</string>") || !strings.Contains(p, "&amp; co") || !strings.Contains(p, "<string>run</string>") {
		t.Fatal(p)
	}
}
