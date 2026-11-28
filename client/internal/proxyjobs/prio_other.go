//go:build !linux && !windows

package proxyjobs

import (
	"os/exec"

	"golang.org/x/sys/unix"
)

// macOS/BSD: setpriority gilt für den ganzen Prozess (alle Threads); der Agent selbst läuft schon mit nice 10
// (launchd), ffmpeg erbt das bis zur Absenkung auf 19 direkt nach dem Start.
func startLowPriority(cmd *exec.Cmd) error {
	if err := cmd.Start(); err != nil {
		return err
	}
	_ = unix.Setpriority(unix.PRIO_PROCESS, cmd.Process.Pid, 19)
	return nil
}

func hideWindow(*exec.Cmd) {}
