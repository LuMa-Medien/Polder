package loadguard

import (
	"errors"
	"os"
	"strconv"

	"golang.org/x/sys/unix"
)

// Linux: nice 15 wie die systemd-Unit (Nice=15) und I/O-Klasse „idle“ (wirkt mit BFQ; mq-deadline/none
// kennen keine I/O-Klassen – dort begrenzen CPUQuota, Upload-Grenze und Gewichte der Unit).
const (
	targetNice       = 15
	ioprioWhoProcess = 1
	ioprioClassIdle  = 3
	ioprioClassShift = 13
)

// LowerPriority senkt CPU- (nice) und I/O-Priorität (idle) des Agents; Threads und Kindprozesse (restic,
// Dumps), die danach entstehen, erben sie. Unter Linux gelten beide je Thread – deshalb jeder Eintrag in
// /proc/self/task, in einer zweiten Runde auch die währenddessen entstandenen. Nie angehoben: ein schon
// niedrigerer Wert (z. B. von systemd) bleibt. Für Läufe ohne Dienst (polder-agent backup in der Konsole).
func LowerPriority() error {
	var errs []error
	for round := 0; round < 2; round++ {
		ents, err := os.ReadDir("/proc/self/task")
		if err != nil {
			return err
		}
		for _, e := range ents {
			tid, err := strconv.Atoi(e.Name())
			if err != nil {
				continue
			}
			errs = append(errs, lowerThread(tid))
		}
	}
	return errors.Join(errs...)
}

func lowerThread(tid int) error {
	// getpriority liefert 20 − nice (Kernel-Schnittstelle)
	if p, err := unix.Getpriority(unix.PRIO_PROCESS, tid); err == nil && 20-p < targetNice {
		if err := unix.Setpriority(unix.PRIO_PROCESS, tid, targetNice); err != nil && !errors.Is(err, unix.ESRCH) {
			return err
		}
	}
	_, _, e := unix.Syscall(unix.SYS_IOPRIO_SET, ioprioWhoProcess, uintptr(tid), ioprioClassIdle<<ioprioClassShift)
	if e != 0 && e != unix.ESRCH {
		return e
	}
	return nil
}
