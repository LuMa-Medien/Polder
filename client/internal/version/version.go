// Package version enthält die Versionsangabe des Agents.
//
// Der Wert wird beim Bauen gesetzt:
//
//	go build -ldflags "-X github.com/LuMa-Medien/polder/client/internal/version.Version=$(git describe --tags --always)"
package version

import (
	"fmt"
	"runtime"
	"runtime/debug"
)

// Base ist die Produktversion (Datei VERSION im Repository); Builds ohne ldflags heißen „<Base>-dev…“.
const Base = "0.1.0"

// Version des Agents (per ldflags, z. B. aus git describe); ohne ldflags „dev“.
var Version = "dev"

// String liefert die Version, ggf. ergänzt um die VCS-Revision eines Entwicklungs-Builds.
func String() string {
	if Version != "dev" {
		return Version
	}
	if info, ok := debug.ReadBuildInfo(); ok {
		for _, s := range info.Settings {
			if s.Key == "vcs.revision" && len(s.Value) >= 7 {
				return Base + "-dev-" + s.Value[:7]
			}
		}
	}
	return Base + "-dev"
}

// UserAgent für HTTP-Anfragen an den Polder-Server.
func UserAgent() string {
	return fmt.Sprintf("polder-agent/%s (%s; %s)", String(), runtime.GOOS, runtime.GOARCH)
}
