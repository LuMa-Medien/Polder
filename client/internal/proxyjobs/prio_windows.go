package proxyjobs

import (
	"os/exec"
	"syscall"

	"golang.org/x/sys/windows"
)

// Windows: ffmpeg in der Prioritätsklasse IDLE starten (rechnet nur, wenn sonst nichts zu tun ist), ohne Fenster.
func startLowPriority(cmd *exec.Cmd) error {
	hideWindow(cmd)
	cmd.SysProcAttr.CreationFlags |= windows.IDLE_PRIORITY_CLASS
	return cmd.Start()
}

func hideWindow(cmd *exec.Cmd) {
	if cmd.SysProcAttr == nil {
		cmd.SysProcAttr = &syscall.SysProcAttr{}
	}
	cmd.SysProcAttr.HideWindow = true
	cmd.SysProcAttr.CreationFlags |= windows.CREATE_NO_WINDOW
}
