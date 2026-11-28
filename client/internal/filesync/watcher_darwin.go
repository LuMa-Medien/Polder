package filesync

import "log/slog"

// newWatcher: auf macOS gibt es keine Ereignisse über fsnotify, denn dessen kqueue-Backend
// öffnet für jede einzelne Datei einen Dateideskriptor (große Sync-Ordner sprengen das
// Limit). Stattdessen scannt der Manager auf macOS jede Minute (nur stat, keine Inhalte).
func newWatcher(string, *slog.Logger) (watcher, error) { return nil, nil }

func platformFullScanSeconds() int { return 60 }
