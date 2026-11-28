package service

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"strings"
)

// Install schreibt den launchd-Daemon und lädt ihn (neu).
func Install(exe string) error {
	if os.Geteuid() != 0 {
		return errors.New("Bitte als root ausführen (sudo)")
	}
	if err := os.MkdirAll("/Library/Logs/Polder Agent", 0o750); err != nil {
		return err
	}
	tmp := LaunchdPlist + ".new"
	if err := os.WriteFile(tmp, []byte(LaunchdPlistContent(exe)), 0o644); err != nil {
		return err
	}
	if err := os.Chown(tmp, 0, 0); err != nil {
		return err
	}
	if err := os.Rename(tmp, LaunchdPlist); err != nil {
		return err
	}
	_ = run("launchctl", "bootout", "system/"+LaunchdLabel) // läuft ggf. schon
	if err := run("launchctl", "bootstrap", "system", LaunchdPlist); err != nil {
		return err
	}
	_ = run("launchctl", "enable", "system/"+LaunchdLabel)
	return run("launchctl", "kickstart", "-k", "system/"+LaunchdLabel)
}

// Uninstall entlädt und entfernt den Daemon.
func Uninstall() error {
	if os.Geteuid() != 0 {
		return errors.New("Bitte als root ausführen (sudo)")
	}
	_ = run("launchctl", "bootout", "system/"+LaunchdLabel)
	if err := os.Remove(LaunchdPlist); err != nil && !os.IsNotExist(err) {
		return err
	}
	return nil
}

// Running meldet, ob der Daemon geladen ist.
func Running() bool {
	return exec.Command("launchctl", "print", "system/"+LaunchdLabel).Run() == nil
}

func run(name string, args ...string) error {
	out, err := exec.Command(name, args...).CombinedOutput()
	if err != nil {
		return fmt.Errorf("%s %s: %v: %s", name, strings.Join(args, " "), err, strings.TrimSpace(string(out)))
	}
	return nil
}

// IsWindowsService ist auf macOS immer falsch.
func IsWindowsService() bool { return false }

// RunWindowsService gibt es nur auf Windows.
func RunWindowsService(func(stop <-chan struct{}) error) error {
	return errors.New("nur unter Windows")
}
