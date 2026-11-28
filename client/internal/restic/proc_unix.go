//go:build !windows

package restic

import (
	"os"
	"os/exec"
	"syscall"
)

// prepareCmd startet restic in einer eigenen Prozessgruppe: Strg+C im Terminal trifft nur
// den Agent, der restic dann geordnet beendet.
// Mit as läuft restic unter diesem Benutzer (Arbeitsverzeichnis „/“).
func prepareCmd(cmd *exec.Cmd, as *RunAs) {
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	if as != nil {
		cmd.SysProcAttr.Credential = &syscall.Credential{Uid: as.UID, Gid: as.GID, Groups: append([]uint32{}, as.Groups...)}
		cmd.Dir = "/"
	}
}

// interrupt bittet restic um ein sauberes Ende (SIGINT: Locks werden entfernt).
func interrupt(p *os.Process) error {
	if p == nil {
		return nil
	}
	return p.Signal(os.Interrupt)
}
