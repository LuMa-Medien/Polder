//go:build windows

package autostart

import (
	"errors"
	"fmt"

	"golang.org/x/sys/windows/registry"
)

const (
	runKey      = `Software\Microsoft\Windows\CurrentVersion\Run`
	approvedKey = `Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\Run`
)

type winManager struct{ exe string }

// New liefert den Autostart für die Programmdatei exe. Der Installer legt einen Eintrag unter
// HKLM\…\Run an (gilt für alle Benutzer); die Oberfläche schaltet ihn je Benutzer über
// StartupApproved ein/aus – genau wie der Task-Manager. Gibt es keinen HKLM-Eintrag (portable Nutzung),
// legt sie einen HKCU-Eintrag an.
func New(exe string) Manager { return winManager{exe: exe} }

func (m winManager) command() string { return `"` + m.exe + `" ` + MinimizedFlag }

func readRun(root registry.Key) (string, bool) {
	k, err := registry.OpenKey(root, runKey, registry.QUERY_VALUE|registry.WOW64_64KEY)
	if err != nil {
		return "", false
	}
	defer k.Close()
	v, _, err := k.GetStringValue(WindowsValue)
	return v, err == nil
}

func (m winManager) Enabled() (bool, error) {
	_, inUser := readRun(registry.CURRENT_USER)
	_, inMachine := readRun(registry.LOCAL_MACHINE)
	if !inUser && !inMachine {
		return false, nil
	}
	k, err := registry.OpenKey(registry.CURRENT_USER, approvedKey, registry.QUERY_VALUE)
	if err != nil {
		return true, nil // kein Eintrag = nicht deaktiviert
	}
	defer k.Close()
	b, _, err := k.GetBinaryValue(WindowsValue)
	if err != nil {
		return true, nil
	}
	return !ApprovedDisabled(b), nil
}

func (m winManager) Set(enabled bool) error {
	if enabled {
		if _, inMachine := readRun(registry.LOCAL_MACHINE); !inMachine {
			k, _, err := registry.CreateKey(registry.CURRENT_USER, runKey, registry.SET_VALUE)
			if err != nil {
				return fmt.Errorf("Autostart: %w", err)
			}
			defer k.Close()
			if err := k.SetStringValue(WindowsValue, m.command()); err != nil {
				return fmt.Errorf("Autostart: %w", err)
			}
		}
		return setApproved(false)
	}
	// Ausschalten: Markierung setzen (wirkt auch auf den HKLM-Eintrag) und einen eigenen HKCU-Eintrag entfernen.
	if err := setApproved(true); err != nil {
		return err
	}
	if k, err := registry.OpenKey(registry.CURRENT_USER, runKey, registry.SET_VALUE); err == nil {
		defer k.Close()
		if err := k.DeleteValue(WindowsValue); err != nil && !errors.Is(err, registry.ErrNotExist) {
			return fmt.Errorf("Autostart: %w", err)
		}
	}
	return nil
}

func setApproved(disabled bool) error {
	k, _, err := registry.CreateKey(registry.CURRENT_USER, approvedKey, registry.SET_VALUE)
	if err != nil {
		return fmt.Errorf("Autostart: %w", err)
	}
	defer k.Close()
	if err := k.SetBinaryValue(WindowsValue, ApprovedValue(disabled)); err != nil {
		return fmt.Errorf("Autostart: %w", err)
	}
	return nil
}
