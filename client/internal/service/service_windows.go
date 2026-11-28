package service

import (
	"errors"
	"fmt"
	"time"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/svc"
	"golang.org/x/sys/windows/svc/mgr"
)

// Install legt den Windows-Dienst an (LocalSystem, Autostart, Wiederanlauf) bzw.
// aktualisiert ihn und startet ihn (neu).
func Install(exe string) error {
	if !windows.GetCurrentProcessToken().IsElevated() {
		return errors.New("Bitte als Administrator ausführen")
	}
	m, err := mgr.Connect()
	if err != nil {
		return err
	}
	defer m.Disconnect()
	cfg := mgr.Config{
		DisplayName:      WindowsDisplay,
		Description:      Description,
		StartType:        mgr.StartAutomatic,
		DelayedAutoStart: true,
		ServiceStartName: "LocalSystem",
		ErrorControl:     mgr.ErrorNormal,
	}
	s, err := m.OpenService(WindowsName)
	if err == nil {
		// vorhanden: anhalten, Pfad/Konfiguration aktualisieren
		_ = stopAndWait(s)
		cur, err := s.Config()
		if err == nil {
			cur.BinaryPathName = fmt.Sprintf(`"%s" run --service`, exe)
			cur.DisplayName, cur.Description = cfg.DisplayName, cfg.Description
			cur.StartType, cur.DelayedAutoStart, cur.ServiceStartName = cfg.StartType, true, "LocalSystem"
			if err := s.UpdateConfig(cur); err != nil {
				s.Close()
				return err
			}
		}
	} else {
		s, err = m.CreateService(WindowsName, exe, cfg, "run", "--service")
		if err != nil {
			return err
		}
	}
	defer s.Close()
	recovery := []mgr.RecoveryAction{
		{Type: mgr.ServiceRestart, Delay: 30 * time.Second},
		{Type: mgr.ServiceRestart, Delay: 60 * time.Second},
		{Type: mgr.ServiceRestart, Delay: 5 * time.Minute},
	}
	if err := s.SetRecoveryActions(recovery, 24*60*60); err != nil {
		return err
	}
	_ = s.SetRecoveryActionsOnNonCrashFailures(true)
	return s.Start()
}

func stopAndWait(s *mgr.Service) error {
	st, err := s.Control(svc.Stop)
	if err != nil {
		return err
	}
	deadline := time.Now().Add(60 * time.Second)
	for st.State != svc.Stopped && time.Now().Before(deadline) {
		time.Sleep(500 * time.Millisecond)
		if st, err = s.Query(); err != nil {
			return err
		}
	}
	return nil
}

// Uninstall stoppt und entfernt den Dienst.
func Uninstall() error {
	m, err := mgr.Connect()
	if err != nil {
		return err
	}
	defer m.Disconnect()
	s, err := m.OpenService(WindowsName)
	if err != nil {
		return nil // nicht installiert
	}
	defer s.Close()
	_ = stopAndWait(s)
	return s.Delete()
}

// Running meldet, ob der Dienst läuft.
func Running() bool {
	m, err := mgr.Connect()
	if err != nil {
		return false
	}
	defer m.Disconnect()
	s, err := m.OpenService(WindowsName)
	if err != nil {
		return false
	}
	defer s.Close()
	st, err := s.Query()
	return err == nil && st.State == svc.Running
}

// IsWindowsService meldet, ob der Prozess vom Dienst-Manager gestartet wurde.
func IsWindowsService() bool {
	ok, err := svc.IsWindowsService()
	return err == nil && ok
}

type handler struct {
	run func(stop <-chan struct{}) error
}

func (h *handler) Execute(_ []string, req <-chan svc.ChangeRequest, status chan<- svc.Status) (bool, uint32) {
	status <- svc.Status{State: svc.StartPending}
	stop := make(chan struct{})
	done := make(chan error, 1)
	go func() { done <- h.run(stop) }()
	status <- svc.Status{State: svc.Running, Accepts: svc.AcceptStop | svc.AcceptShutdown}
	for {
		select {
		case err := <-done:
			if err != nil {
				return true, 1
			}
			return false, 0
		case c := <-req:
			switch c.Cmd {
			case svc.Interrogate:
				status <- c.CurrentStatus
			case svc.Stop, svc.Shutdown:
				status <- svc.Status{State: svc.StopPending, WaitHint: 90000}
				close(stop)
				err := <-done
				if err != nil {
					return true, 1
				}
				return false, 0
			}
		}
	}
}

// RunWindowsService läuft unter dem Dienst-Manager; run endet, wenn stop geschlossen wird.
func RunWindowsService(run func(stop <-chan struct{}) error) error {
	return svc.Run(WindowsName, &handler{run: run})
}
