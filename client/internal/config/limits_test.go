package config

import (
	"encoding/json"
	"testing"
	"time"
)

func TestLimitsDefaults(t *testing.T) {
	l := LimitsOf(nil)
	if l.ResticProcs(2) != 1 || l.ResticProcs(1) != 1 || l.ResticProcs(8) != 4 {
		t.Fatal("GOMAXPROCS: Hälfte der Kerne, mindestens 1")
	}
	if l.UploadKBps(0, true) != DefaultServerUploadKBps || l.UploadKBps(0, false) != 0 || l.UploadKBps(4096, true) != 4096 {
		t.Fatal("Upload")
	}
	if l.MaxDefer() != 4*time.Hour {
		t.Fatal(l.MaxDefer())
	}
}

func TestLimitsFromConfig(t *testing.T) {
	var c Config
	if err := json.Unmarshal([]byte(`{"serverUrl":"https://x","limits":{"resticCpus":-1,"serverUploadKBps":-1,"maxDeferHours":-1}}`), &c); err != nil {
		t.Fatal(err)
	}
	l := LimitsOf(&c)
	if l.ResticProcs(8) != 0 || l.UploadKBps(0, true) != 0 || l.MaxDefer() != 0 {
		t.Fatalf("%+v", l)
	}
	c.Limits = &Limits{ResticCPUs: 3, ServerUploadKBps: 5000, MaxDeferHours: 1}
	l = LimitsOf(&c)
	if l.ResticProcs(8) != 3 || l.UploadKBps(0, true) != 5000 || l.UploadKBps(100, true) != 100 || l.MaxDefer() != time.Hour {
		t.Fatalf("%+v", l)
	}
	// ohne Angabe bleibt config.json unverändert (kein leeres „limits“)
	b, _ := json.Marshal(Config{ServerURL: "https://x"})
	if string(b) != `{"serverUrl":"https://x","installationId":"","localApi":{}}` {
		t.Fatal(string(b))
	}
}
