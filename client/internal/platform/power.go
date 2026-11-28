package platform

import (
	"os"
	"path/filepath"
	"strings"
)

// OnACPower meldet, ob der Rechner am Netzteil hängt. Rechner ohne Akku gelten immer als
// „am Netzteil“. Lässt sich der Zustand nicht ermitteln, wird ebenfalls true geliefert
// (lieber sichern als nie sichern).
func OnACPower() bool {
	return onACPower()
}

// linuxOnAC wertet /sys/class/power_supply aus (Verzeichnis als Parameter für Tests).
// Regeln: irgendeine Stromquelle (Mains/USB/…) mit online=1 → Netzteil; sonst ein Akku,
// der sich entlädt → Akku; sonst Netzteil.
func linuxOnAC(root string) bool {
	entries, err := os.ReadDir(root)
	if err != nil {
		return true
	}
	read := func(dir, name string) string {
		b, err := os.ReadFile(filepath.Join(root, dir, name))
		if err != nil {
			return ""
		}
		return strings.TrimSpace(string(b))
	}
	discharging := false
	for _, e := range entries {
		typ := read(e.Name(), "type")
		switch typ {
		case "Battery":
			// Akkus von Mäusen/Tastaturen melden scope=Device und zählen nicht.
			if read(e.Name(), "scope") == "Device" {
				continue
			}
			if read(e.Name(), "status") == "Discharging" {
				discharging = true
			}
		case "":
			continue
		default: // Mains, USB, USB_C, Wireless …
			if read(e.Name(), "online") == "1" {
				return true
			}
		}
	}
	return !discharging
}

// darwinOnAC wertet die Ausgabe von „pmset -g batt“ aus.
func darwinOnAC(out string) bool {
	first, _, _ := strings.Cut(out, "\n")
	return !strings.Contains(first, "Battery Power")
}
