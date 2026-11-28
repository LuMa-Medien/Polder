package databases

import "os"

// fileUID: Datenbanken werden nur unter Linux erkannt.
func fileUID(os.FileInfo) (uint32, bool) { return 0, false }
