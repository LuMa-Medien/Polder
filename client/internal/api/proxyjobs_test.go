package api

import "testing"

func TestParseContentRangeAndETag(t *testing.T) {
	for in, want := range map[string][3]int64{"bytes 100-199/1000": {100, 1000, 1}, "bytes */1000": {0, 1000, 1}, "bytes 5-9/*": {5, -1, 1}, "x": {0, -1, 0}} {
		s, tot, ok := parseContentRange(in)
		if s != want[0] || tot != want[1] || ok != (want[2] == 1) {
			t.Errorf("%q: %d %d %v", in, s, tot, ok)
		}
	}
	if CleanETag(`W/"abc"`) != "abc" || CleanETag(`"abc"`) != "abc" {
		t.Fatal("ETag")
	}
	v := "v1"
	if p := (ProxyJob{Target: "file", ID: "a b", VersionID: &v}).OriginalPath(); p != "/files/nodes/a%20b/content?version=v1" {
		t.Fatal(p)
	}
	if p := (ProxyJob{Target: "media", ID: "m"}).OriginalPath(); p != "/media/m/original" {
		t.Fatal(p)
	}
	var nilSettings *ProxyJobSettings
	f := false
	if !nilSettings.OnlyOnACOrDefault() || !(&ProxyJobSettings{}).OnlyOnACOrDefault() || (&ProxyJobSettings{OnlyOnAC: &f}).OnlyOnACOrDefault() {
		t.Fatal("onlyOnAC-Standard")
	}
}
