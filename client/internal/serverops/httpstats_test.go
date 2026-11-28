package serverops

import (
	"encoding/json"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

func TestStatusKey(t *testing.T) {
	cases := map[int]string{100: "2xx", 200: "2xx", 204: "2xx", 301: "3xx", 304: "3xx", 400: "4xx", 401: "401_403", 403: "401_403", 404: "404",
		405: "4xx", 408: "4xx", 429: "429", 499: "499", 500: "500", 501: "5xx", 502: "502", 503: "503", 504: "504", 520: "5xx"}
	for code, want := range cases {
		if got := statusKey(code); got != want {
			t.Errorf("%d → %q, erwartet %q", code, got, want)
		}
	}
	if len(api.HTTPStatusKeys) != len(statusCounts{}) {
		t.Fatal("Anzahl der Statusgruppen")
	}
}

func TestHTTPStatsFromLogLines(t *testing.T) {
	t0 := time.Date(2026, 11, 8, 10, 0, 30, 0, time.UTC)
	lines := []string{
		`shop.example:443 203.0.113.9 - bob [08/Nov/2026:10:00:01 +0000] "GET /index.php?session=geheim HTTP/1.1" 200 512 "https://ref.example/" "Mozilla/5.0"`,
		`shop.example:443 203.0.113.9 - - [08/Nov/2026:10:00:02 +0000] "GET /wp-login.php HTTP/1.1" 404 12 "-" "scanner"`,
		`shop.example:443 203.0.113.9 - - [08/Nov/2026:10:00:03 +0000] "POST /api/login?pw=x HTTP/1.1" 401 0 "-" "curl"`,
		`shop.example:443 203.0.113.9 - - [08/Nov/2026:10:00:04 +0000] "GET /api/x HTTP/1.1" 429 0 "-" "bot"`,
		`shop.example:443 203.0.113.9 - - [08/Nov/2026:10:00:05 +0000] "GET /slow HTTP/1.1" 499 0 "-" "-"`,
		`shop.example:443 203.0.113.9 - - [08/Nov/2026:10:00:06 +0000] "GET /api/y HTTP/1.1" 502 0 "-" "-"`,
		`203.0.113.9 - - [08/Nov/2026:10:00:07 +0000] "GET / HTTP/1.1" 301 0 "-" "-"`,
		`kaputte Zeile`,
	}
	s := newHTTPSample()
	countLog([]byte(strings.Join(lines, "\n")+"\n"), func(line []byte, code int) { s.line(line, code, "", t0) })
	// zweite Datei mit Host aus dem Dateinamen (Plesk)
	countLog([]byte(`198.51.100.4 - - [08/Nov/2026:10:00:08 +0000] "GET /x HTTP/2.0" 503 0 "-" "-"`+"\n"), func(line []byte, code int) { s.line(line, code, "files.example", t0) })
	h := &httpState{seen: true, source: "nginx"}
	h.add(s, t0)
	d := h.snapshot(t0)
	if d.Total != 8 || d.Source != "nginx" || d.WindowHours != 24 {
		t.Fatalf("Summe: %+v", d)
	}
	want := map[string]int{"2xx": 1, "3xx": 1, "404": 1, "401_403": 1, "429": 1, "499": 1, "4xx": 0, "500": 0, "502": 1, "503": 1, "504": 0, "5xx": 0}
	for k, v := range want {
		if d.Counts[k] != v {
			t.Errorf("%s: %d, erwartet %d", k, d.Counts[k], v)
		}
	}
	if len(d.Hosts) != 3 || d.Hosts[0].Host != "shop.example" || d.Hosts[0].Total != 6 || d.Hosts[0].Counts["502"] != 1 {
		t.Fatalf("Hosts: %+v", d.Hosts)
	}
	if len(d.Hourly) != 1 || d.Hourly[0].Total != 8 || d.Hourly[0].Err4xx != 4 || d.Hourly[0].Err5xx != 2 || !d.Hourly[0].Hour.Equal(t0.Truncate(time.Hour)) {
		t.Errorf("Stunden: %+v", d.Hourly)
	}
	// Top: 4xx einschließlich 404 und 499; Recent ohne 404
	if len(d.Top) != 4 {
		t.Fatalf("Top: %+v", d.Top)
	}
	var recent []string
	for _, r := range d.Recent {
		recent = append(recent, r.Path)
	}
	if strings.Join(recent, " ") != "/slow /api/x /api/login" {
		t.Errorf("Recent: %v", recent)
	}
	b, _ := json.Marshal(d)
	for _, bad := range []string{"203.0.113.9", "198.51.100.4", "geheim", "pw=", "bob", "Mozilla", "ref.example", "scanner"} {
		if strings.Contains(string(b), bad) {
			t.Errorf("%q gemeldet", bad)
		}
	}
	// nach 25 h ist alles verworfen
	if d := h.snapshot(t0.Add(25 * time.Hour)); d.Total != 0 || len(d.Top) != 0 || len(d.Recent) != 0 || len(d.Hosts) != 0 {
		t.Errorf("nicht verworfen: %+v", d)
	}
	if (&httpState{}).snapshot(t0) != nil {
		t.Error("ohne Protokolle gemeldet")
	}
}

func TestHTTPStatsBounded(t *testing.T) {
	t0 := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	s := newHTTPSample()
	line := []byte(`203.0.113.9 - - [08/Nov/2026:10:00:01 +0000] "GET /a HTTP/1.1" 404 0 "-" "-"`)
	for i := range httpMaxHosts + 50 {
		s.line(line, 404, "h"+strings.Repeat("x", i%7)+string(rune('a'+i%26))+".example"+string(rune('a'+(i/26)%26))+string(rune('a'+(i/676)%26)), t0)
	}
	if len(s.counts) > httpMaxHosts+1 || s.parsed > httpMaxParse {
		t.Fatalf("%d Hosts", len(s.counts))
	}
	h := &httpState{seen: true}
	h.add(s, t0)
	if d := h.snapshot(t0); len(d.Hosts) != httpHostsMax || d.Total != httpMaxHosts+50 {
		t.Fatalf("%d Hosts, %d Anfragen", len(d.Hosts), d.Total)
	}
}
