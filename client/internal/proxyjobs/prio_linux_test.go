package proxyjobs

import (
	"bytes"
	"os/exec"
	"strings"
	"testing"

	"golang.org/x/sys/unix"
)

// Kindprozesse laufen mit nice 19, der Agent selbst bleibt unverändert.
func TestStartLowPriority(t *testing.T) {
	before, err := unix.Getpriority(unix.PRIO_PROCESS, 0)
	if err != nil {
		t.Fatal(err)
	}
	cmd := exec.Command("cat", "/proc/self/stat")
	var out bytes.Buffer
	cmd.Stdout = &out
	if err := startLowPriority(cmd); err != nil {
		t.Skip("cat nicht startbar:", err)
	}
	if err := cmd.Wait(); err != nil {
		t.Fatal(err)
	}
	// Felder nach dem Programmnamen „(cat)“: 3 = Zustand … 19 = nice
	s := out.String()
	rest := strings.Fields(s[strings.LastIndex(s, ")")+1:])
	if len(rest) < 17 || rest[16] != "19" {
		t.Fatalf("nice des Kindprozesses: %v", rest)
	}
	if after, _ := unix.Getpriority(unix.PRIO_PROCESS, 0); after != before {
		t.Fatalf("Priorität des Agents verändert: %d → %d", before, after)
	}
}
