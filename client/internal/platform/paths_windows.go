package platform

import (
	"os"
	"path/filepath"
)

func systemDirs() Dirs {
	pd := os.Getenv("ProgramData")
	if pd == "" {
		pd = `C:\ProgramData`
	}
	base := filepath.Join(pd, "Polder Agent")
	return Dirs{
		Config: base,
		Data:   filepath.Join(base, "Daten"),
		Log:    filepath.Join(base, "Logs"),
	}
}
