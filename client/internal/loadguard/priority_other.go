//go:build !linux && !windows

package loadguard

import "golang.org/x/sys/unix"

// targetNice wie im launchd-Daemon (Nice 10, ProcessType Background, LowPriorityIO).
const targetNice = 10

// LowerPriority senkt die CPU-Priorität des Agents (BSD: für den ganzen Prozess); Kindprozesse erben sie.
// Ein schon niedrigerer Wert bleibt.
func LowerPriority() error {
	if p, err := unix.Getpriority(unix.PRIO_PROCESS, 0); err == nil && p >= targetNice {
		return nil
	}
	return unix.Setpriority(unix.PRIO_PROCESS, 0, targetNice)
}
