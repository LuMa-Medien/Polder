package loadguard

import "golang.org/x/sys/windows"

// LowerPriority setzt die Prioritätsklasse des Agents auf BELOW_NORMAL; Kindprozesse (restic) erben sie
// (Windows vererbt BELOW_NORMAL/IDLE an Kinder ohne eigene Angabe). Eine schon niedrigere Klasse bleibt.
// Der Hintergrundmodus (PROCESS_MODE_BACKGROUND_BEGIN) gilt nur für den eigenen Prozess und nicht für
// Kinder – er würde nur den Agent selbst (Oberfläche, Heartbeat) bremsen, nicht restic.
func LowerPriority() error {
	h := windows.CurrentProcess()
	cur, err := windows.GetPriorityClass(h)
	if err != nil {
		return err
	}
	if cur == windows.IDLE_PRIORITY_CLASS || cur == windows.BELOW_NORMAL_PRIORITY_CLASS {
		return nil
	}
	return windows.SetPriorityClass(h, windows.BELOW_NORMAL_PRIORITY_CLASS)
}
