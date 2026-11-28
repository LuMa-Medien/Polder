package databases

import "testing"

func TestParsePluginsAndExtensions(t *testing.T) {
	p := parsePlugins([][]string{
		{"InnoDB", "11.8", "STORAGE ENGINE"},
		{"unix_socket", "1.0", "AUTHENTICATION"},
		{"server_audit", mysqlNullMarker, "AUDIT"},
		{"bad;name", "1", "X"},
		{"short"},
	})
	if len(p) != 3 || p[0] != (Plugin{"InnoDB", "11.8", "STORAGE ENGINE"}) || p[2].Version != "" {
		t.Fatalf("%+v", p)
	}
	e := parseExtensions("shop", [][]string{{"plpgsql", "1.0"}, {"postgis", "3.5.0"}, {"x'y", "1"}, {"a"}})
	if len(e) != 2 || e[1] != (Extension{"shop", "postgis", "3.5.0"}) {
		t.Fatalf("%+v", e)
	}
}
