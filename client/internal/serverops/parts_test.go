package serverops

import (
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Software und Runtime gehen als eigene Teile der ops-Meldung hinaus: bei Änderung (Runtime frühestens nach 5 min),
// unverändert alle 24 h bzw. 30 min, und erst nach Bestätigung (Sent) gelten sie als gemeldet.
func TestReportParts(t *testing.T) {
	if !supported {
		t.Skip("nur Linux")
	}
	now := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	c := &Collector{now: func() time.Time { return now }}
	reboot := false
	c.reboot = &reboot
	c.software = &api.SoftwareInventory{Kernel: "6.1.0"}
	c.softwareKey = inventoryKey(c.software)
	c.runtime = &api.RuntimeDetails{}
	c.runtimeKey = runtimeKey(c.runtime)

	rep, key := c.Report()
	if rep == nil || rep.Software == nil || rep.Runtime == nil || rep.Details != nil {
		t.Fatalf("erste Meldung: %+v", rep)
	}
	// ohne Bestätigung erneut
	if rep, _ := c.Report(); rep == nil || rep.Software == nil {
		t.Fatal("unbestätigt nicht erneut gemeldet")
	}
	c.Sent(key)
	if rep, _ := c.Report(); rep != nil {
		t.Fatalf("unverändert erneut gemeldet: %+v", rep)
	}
	// Runtime ändert sich: frühestens 5 min nach der letzten Meldung; Software nur bei Änderung
	c.runtime = &api.RuntimeDetails{Containers: []api.ContainerInfo{{Name: "app", State: "running"}}}
	c.runtimeKey = runtimeKey(c.runtime)
	now = now.Add(2 * time.Minute)
	if rep, _ := c.Report(); rep != nil {
		t.Fatal("Runtime vor 5 min erneut gemeldet")
	}
	now = now.Add(3 * time.Minute)
	rep, key = c.Report()
	if rep == nil || rep.Runtime == nil || rep.Software != nil {
		t.Fatalf("Runtime-Änderung: %+v", rep)
	}
	c.Sent(key)
	c.software = &api.SoftwareInventory{Kernel: "6.1.1"}
	c.softwareKey = inventoryKey(c.software)
	rep, key = c.Report()
	if rep == nil || rep.Software == nil || rep.Software.Kernel != "6.1.1" || rep.Runtime != nil {
		t.Fatalf("Software-Änderung: %+v", rep)
	}
	c.Sent(key)
	// unverändert: Runtime nach 30 min, Software nach 24 h
	now = now.Add(31 * time.Minute)
	if rep, key = c.Report(); rep == nil || rep.Runtime == nil || rep.Software != nil {
		t.Fatalf("nach 30 min: %+v", rep)
	}
	c.Sent(key)
	now = now.Add(24 * time.Hour)
	if rep, _ = c.Report(); rep == nil || rep.Software == nil {
		t.Fatalf("nach 24 h: %+v", rep)
	}
}
