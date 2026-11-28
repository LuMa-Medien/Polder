package pairing

import (
	"strings"
	"testing"
)

func TestBrowserURLWithoutCode(t *testing.T) {
	raw := "https://polder.example.org/#/geraet-koppeln?code=ABCD-2345"
	for _, goos := range []string{"linux", "darwin"} {
		got := browserURL(goos, raw)
		if strings.Contains(got, "ABCD") || !strings.HasPrefix(got, "https://polder.example.org/#/geraet-koppeln") {
			t.Errorf("%s: %s", goos, got)
		}
	}
	if got := browserURL("linux", "https://x.example/koppeln?code=ABCD-2345&a=1"); strings.Contains(got, "ABCD") || !strings.Contains(got, "a=1") {
		t.Errorf("Query: %s", got)
	}
	if got := browserURL("windows", raw); got != raw {
		t.Errorf("windows: %s", got)
	}
}
