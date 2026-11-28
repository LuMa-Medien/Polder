package service

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"strings"
)

// Install schreibt die systemd-Unit, aktiviert und startet (bzw. startet neu) den Dienst.
func Install(exe string) error {
	if os.Geteuid() != 0 {
		return errors.New("Bitte als root ausführen (sudo)")
	}
	if _, err := exec.LookPath("systemctl"); err != nil {
		return errors.New("systemd (systemctl) nicht gefunden")
	}
	unit := SystemdUnit(exe)
	old, _ := os.ReadFile(SystemdUnitPath)
	changed := string(old) != unit
	if changed {
		tmp := SystemdUnitPath + ".new"
		if err := os.WriteFile(tmp, []byte(unit), 0o644); err != nil {
			return err
		}
		if err := os.Rename(tmp, SystemdUnitPath); err != nil {
			return err
		}
	}
	if err := run("systemctl", "daemon-reload"); err != nil {
		return err
	}
	if err := run("systemctl", "enable", "polder-agent.service"); err != nil {
		return err
	}
	// Neustart übernimmt eine neue Programmdatei (Update = Installer erneut ausführen)
	return run("systemctl", "restart", "polder-agent.service")
}

// Uninstall stoppt und entfernt den Dienst (Konfiguration und Daten bleiben).
func Uninstall() error {
	if os.Geteuid() != 0 {
		return errors.New("Bitte als root ausführen (sudo)")
	}
	_ = run("systemctl", "disable", "--now", "polder-agent.service")
	if err := os.Remove(SystemdUnitPath); err != nil && !os.IsNotExist(err) {
		return err
	}
	return run("systemctl", "daemon-reload")
}

// Running meldet, ob der Dienst läuft.
func Running() bool {
	return exec.Command("systemctl", "is-active", "--quiet", "polder-agent.service").Run() == nil
}

func run(name string, args ...string) error {
	out, err := exec.Command(name, args...).CombinedOutput()
	if err != nil {
		return fmt.Errorf("%s %s: %v: %s", name, strings.Join(args, " "), err, strings.TrimSpace(string(out)))
	}
	return nil
}

// IsWindowsService ist auf Linux immer falsch.
func IsWindowsService() bool { return false }

// RunWindowsService gibt es nur auf Windows.
func RunWindowsService(func(stop <-chan struct{}) error) error {
	return errors.New("nur unter Windows")
}
