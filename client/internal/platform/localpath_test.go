package platform

import "testing"

func TestIsLocalAbs(t *testing.T) {
	cases := []struct {
		goos, p string
		want    bool
	}{
		{"windows", `C:\Users\Max`, true},
		{"windows", `d:/Daten`, true},
		{"windows", `C:\`, true},
		{"windows", `\\evil.example.org\share`, false},
		{"windows", `\\?\C:\Windows`, false},
		{"windows", `\\.\PhysicalDrive0`, false},
		{"windows", `//evil/share`, false},
		{"windows", `C:\a.txt:stream`, false},
		{"windows", `C:relativ`, false},
		{"windows", `1:\x`, false},
		{"windows", "C:\\a\x00b", false},
		{"linux", "/home/max", true},
		{"linux", "relativ/pfad", false},
		{"linux", "", false},
		{"darwin", "/Users/max", true},
	}
	for _, c := range cases {
		if got := IsLocalAbs(c.goos, c.p); got != c.want {
			t.Errorf("%s %q: %v, erwartet %v", c.goos, c.p, got, c.want)
		}
	}
}
