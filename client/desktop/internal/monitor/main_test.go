package monitor

import (
	"os"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

// Die vorhandenen Tests prüfen die deutschen Texte; die englischen stehen in i18n_test.go.
func TestMain(m *testing.M) {
	i18n.Set(i18n.DE)
	os.Exit(m.Run())
}
