package browse

import "io/fs"

// deviceID: unter Windows nicht nötig (Laufwerke sind eigene Wurzeln).
func deviceID(fs.FileInfo) (uint64, bool) { return 0, false }
