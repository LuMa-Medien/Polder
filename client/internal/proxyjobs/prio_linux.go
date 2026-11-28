package proxyjobs

import (
	"os/exec"
	"runtime"

	"golang.org/x/sys/unix"
)

// Linux: Priorität gilt je Thread und wird beim Start an den Kindprozess vererbt – also auf einem eigenen,
// danach verworfenen Thread nice 19 und I/O-Klasse „idle“ setzen und von dort starten. So erben auch alle
// Threads von ffmpeg die niedrige Priorität (ein nachträgliches setpriority träfe nur den Hauptthread).
const (
	ioprioWhoProcess = 1
	ioprioClassIdle  = 3
	ioprioClassShift = 13
)

func startLowPriority(cmd *exec.Cmd) error {
	done := make(chan error, 1)
	go func() {
		// Kein UnlockOSThread: Endet die Goroutine, wird der Thread mit der gesenkten Priorität beendet.
		runtime.LockOSThread()
		tid := unix.Gettid()
		_ = unix.Setpriority(unix.PRIO_PROCESS, tid, 19)
		_, _, _ = unix.Syscall(unix.SYS_IOPRIO_SET, ioprioWhoProcess, uintptr(tid), ioprioClassIdle<<ioprioClassShift)
		done <- cmd.Start()
	}()
	return <-done
}

func hideWindow(*exec.Cmd) {}
