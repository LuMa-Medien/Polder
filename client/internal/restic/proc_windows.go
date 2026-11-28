package restic

import (
	"os"
	"os/exec"
	"syscall"

	"golang.org/x/sys/windows"
)

// prepareCmd: kein Konsolenfenster, eigene Prozessgruppe (für CTRL_BREAK), niedrige Priorität (auch wenn
// der Agent selbst ausnahmsweise mit normaler Priorität läuft). RunAs gibt es nur unter Unix.
func prepareCmd(cmd *exec.Cmd, _ *RunAs) {
	cmd.SysProcAttr = &syscall.SysProcAttr{
		CreationFlags: windows.CREATE_NEW_PROCESS_GROUP | windows.CREATE_NO_WINDOW | windows.BELOW_NORMAL_PRIORITY_CLASS,
	}
}

// interrupt schickt CTRL_BREAK an die Prozessgruppe (restic beendet sich dann geordnet);
// klappt das nicht (keine Konsole, z. B. als Dienst), wird der Prozess beendet. Verwaiste
// Locks entfernt der nächste Lauf mit „restic unlock“.
func interrupt(p *os.Process) error {
	if p == nil {
		return nil
	}
	if err := windows.GenerateConsoleCtrlEvent(windows.CTRL_BREAK_EVENT, uint32(p.Pid)); err == nil {
		return nil
	}
	return p.Kill()
}
