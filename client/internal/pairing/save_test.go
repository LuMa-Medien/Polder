package pairing

import (
	"path/filepath"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/platform"
)

// Erneutes Koppeln desselben Geräts behält die Freigaben der Sync-Ordner; ein anderes Gerät (bzw. ein anderer
// Server) beginnt leer.
func TestSaveResetsApprovalsOnlyForOtherDevice(t *testing.T) {
	d := t.TempDir()
	st := config.NewStore(platform.Dirs{Config: filepath.Join(d, "c"), Data: filepath.Join(d, "d"), Log: filepath.Join(d, "l")})
	if _, err := st.EnsureSaved(); err != nil {
		t.Fatal(err)
	}
	const dev = "11111111-1111-4111-8111-111111111111"
	res := &api.PairPoll{State: "approved", Token: "lmc_eins", DeviceID: dev}
	if err := Save(st, "https://cloud.example.org", "PC", config.KindServer, res); err != nil {
		t.Fatal(err)
	}
	approve := func() {
		t.Helper()
		if _, err := st.UpdateSyncApprovals(func(ap *config.SyncApprovals, _ bool) error {
			ap.Pairs = append(ap.Pairs, config.SyncApproval{ID: "p", LocalPath: d, RemoteFolderID: "r", ApprovedAt: time.Now(), Source: "local", Confirmed: true})
			return nil
		}); err != nil {
			t.Fatal(err)
		}
	}
	pairs := func() int {
		t.Helper()
		ap, _, err := st.LoadSyncApprovals()
		if err != nil {
			t.Fatal(err)
		}
		return len(ap.Pairs)
	}
	approve()
	// dasselbe Gerät neu gekoppelt (z. B. „polder-agent pair --force --kind desktop“)
	if err := Save(st, "https://cloud.example.org", "PC", config.KindDesktop, &api.PairPoll{State: "approved", Token: "lmc_zwei", DeviceID: dev}); err != nil {
		t.Fatal(err)
	}
	if pairs() != 1 {
		t.Fatal("Freigaben beim erneuten Koppeln desselben Geräts verloren")
	}
	if c, _ := st.Load(); c.DeviceKind != config.KindDesktop {
		t.Fatal(c.DeviceKind)
	}
	// anderer Server, gleiche Geräte-ID → neu
	if err := Save(st, "https://andere.example.org", "PC", config.KindDesktop, &api.PairPoll{State: "approved", Token: "lmc_drei", DeviceID: dev}); err != nil {
		t.Fatal(err)
	}
	if pairs() != 0 {
		t.Fatal("Freigaben für anderen Server übernommen")
	}
	// anderes Gerät → neu
	approve()
	if err := Save(st, "https://andere.example.org", "PC", config.KindDesktop, &api.PairPoll{State: "approved", Token: "lmc_vier", DeviceID: "22222222-2222-4222-8222-222222222222"}); err != nil {
		t.Fatal(err)
	}
	if pairs() != 0 {
		t.Fatal("Freigaben für anderes Gerät übernommen")
	}
}
