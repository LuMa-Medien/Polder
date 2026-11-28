package restore

import (
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/restic"
)

func TestNormalizePath(t *testing.T) {
	for in, want := range map[string]string{"/C//Users/": "/C/Users", "/": "/", "/a b/[c]*": "/a b/[c]*"} {
		if got, ok := NormalizePath(in); !ok || got != want {
			t.Fatal(in, got, ok)
		}
	}
	for _, bad := range []string{"", "relativ", "/a/../b", "/a/./b", "/a\nb", "/" + strings.Repeat("x", 4096)} {
		if _, ok := NormalizePath(bad); ok {
			t.Fatal("angenommen:", bad)
		}
	}
}

func TestGroupVersions(t *testing.T) {
	id := func(c string) string { return strings.Repeat(c, 64) }
	day := func(d int) time.Time { return time.Date(2026, 10, d, 10, 0, 0, 0, time.UTC) }
	// absichtlich nicht sortiert (restic liefert aufsteigend, Service.Snapshots absteigend)
	snaps := []restic.Snapshot{{ID: id("e"), Time: day(6)}, {ID: id("a"), Time: day(1)}, {ID: id("c"), Time: day(3)}, {ID: id("b"), Time: day(2)}, {ID: id("d"), Time: day(4)}}
	old := time.Date(2026, 9, 30, 8, 0, 0, 0, time.UTC)
	changed := time.Date(2026, 10, 2, 12, 0, 0, 500, time.UTC)
	hits := map[string]restic.FileMatch{
		id("a"): {Size: 100, MTime: old},
		id("b"): {Size: 100, MTime: old.In(time.FixedZone("CEST", 7200))}, // gleicher Zeitpunkt, andere Zone
		id("c"): {Size: 200, MTime: changed},
		// d fehlt (gelöscht), e wieder da: eigene Version trotz gleichem Stand wie c
		id("e"): {Size: 200, MTime: changed},
	}
	v := GroupVersions("/C/a.txt", snaps, hits)
	if v.LatestSnapshotID != id("e") || v.SnapshotsSearched != 5 || v.DeletedInLatest || v.DeletedSince != nil || v.Truncated {
		t.Fatalf("%+v", v)
	}
	if len(v.Versions) != 3 {
		t.Fatalf("%+v", v.Versions)
	}
	if got := v.Versions[2]; got.SnapshotID != id("b") || got.FirstSnapshotID != id("a") || got.SnapshotCount != 2 ||
		!got.From.Equal(day(1)) || !got.Until.Equal(day(2)) || got.Size != 100 || got.Current {
		t.Fatalf("%+v", got)
	}
	if !v.Versions[0].Current || v.Versions[0].SnapshotID != id("e") || v.Versions[1].SnapshotID != id("c") {
		t.Fatalf("%+v", v.Versions)
	}
	if v.Versions[0].MTime.Nanosecond() != 0 || v.Versions[0].MTime.Location() != time.UTC {
		t.Fatal("Zeiten in UTC auf Sekunden", v.Versions[0].MTime)
	}

	// im neuesten Stand gelöscht
	v = GroupVersions("/C/a.txt", snaps, map[string]restic.FileMatch{id("a"): {Size: 1, MTime: old}})
	if !v.DeletedInLatest || v.DeletedSince == nil || !v.DeletedSince.Equal(day(2)) || len(v.Versions) != 1 {
		t.Fatalf("%+v", v)
	}
	// ohne Treffer: keine Versionen (Service meldet ErrNoVersions)
	if v = GroupVersions("/x", snaps, nil); len(v.Versions) != 0 || v.DeletedInLatest {
		t.Fatalf("%+v", v)
	}
}
