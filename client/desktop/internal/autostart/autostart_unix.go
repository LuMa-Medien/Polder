//go:build !windows

package autostart

import (
	"os"
	"path/filepath"
)

// New liefert den Autostart für die Programmdatei exe.
func New(exe string) Manager {
	return newForHome(exe, userHome(), os.Getenv("XDG_CONFIG_HOME"), isDarwin)
}

func userHome() string {
	h, err := os.UserHomeDir()
	if err != nil {
		return ""
	}
	return h
}

// newForHome ist von New getrennt, damit beide Plattformvarianten auf jedem System testbar sind.
func newForHome(exe, home, xdgConfig string, darwin bool) Manager {
	if darwin {
		return FileManager{
			Path:    filepath.Join(home, "Library", "LaunchAgents", MacLabel+".plist"),
			Content: func() string { return MacPlist(exe) },
		}
	}
	cfg := xdgConfig
	if cfg == "" || !filepath.IsAbs(cfg) {
		cfg = filepath.Join(home, ".config")
	}
	return FileManager{
		Path:    filepath.Join(cfg, "autostart", LinuxFile),
		Content: func() string { return DesktopEntry(exe) },
	}
}
