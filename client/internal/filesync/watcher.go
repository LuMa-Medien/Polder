//go:build !darwin

package filesync

import (
	"io/fs"
	"log/slog"
	"os"
	"path/filepath"
	"sync"

	"github.com/fsnotify/fsnotify"

	"github.com/LuMa-Medien/polder/client/internal/excludes"
)

// fsWatcher meldet Änderungen im Sync-Ordner (rekursiv: jeder Unterordner wird einzeln
// beobachtet, neue Ordner kommen automatisch dazu). Ein Signal genügt – die Engine liest
// danach den Ordner neu. Pufferüberlauf (Windows) oder ausgeschöpfte inotify-Grenzen fallen
// auf den regelmäßigen Vollscan zurück.
type fsWatcher struct {
	w      *fsnotify.Watcher
	events chan struct{}
	log    *slog.Logger
	once   sync.Once
	done   chan struct{}
}

func newWatcher(root string, log *slog.Logger) (watcher, error) {
	w, err := fsnotify.NewWatcher()
	if err != nil {
		return nil, err
	}
	fw := &fsWatcher{w: w, events: make(chan struct{}, 1), log: log, done: make(chan struct{})}
	fw.addTree(root)
	go fw.run()
	return fw, nil
}

func (f *fsWatcher) addTree(root string) {
	limitHit := false
	_ = filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			if d != nil && d.IsDir() {
				return fs.SkipDir
			}
			return nil
		}
		if !d.IsDir() {
			return nil
		}
		if p != root && excludes.SyncExcluded(d.Name()) {
			return fs.SkipDir
		}
		if err := f.w.Add(p); err != nil {
			if !limitHit {
				f.log.Warn("Ordner kann nicht beobachtet werden – Änderungen kommen mit dem nächsten Vollscan", "pfad", p, "err", err)
				limitHit = true
			}
			return fs.SkipDir
		}
		return nil
	})
}

func (f *fsWatcher) signal() {
	select {
	case f.events <- struct{}{}:
	default:
	}
}

func (f *fsWatcher) run() {
	for {
		select {
		case <-f.done:
			return
		case ev, ok := <-f.w.Events:
			if !ok {
				return
			}
			name := filepath.Base(ev.Name)
			if excludes.SyncExcluded(name) {
				continue
			}
			if ev.Has(fsnotify.Create) {
				if fi, err := os.Lstat(ev.Name); err == nil && fi.IsDir() {
					f.addTree(ev.Name)
				}
			}
			f.signal()
		case err, ok := <-f.w.Errors:
			if !ok {
				return
			}
			f.log.Debug("Dateisystem-Ereignisse übergelaufen", "err", err)
			f.signal()
		}
	}
}

func (f *fsWatcher) Events() <-chan struct{} { return f.events }

func (f *fsWatcher) Close() {
	f.once.Do(func() {
		close(f.done)
		_ = f.w.Close()
	})
}

// platformFullScanSeconds: ohne Ereignisse (Fehler beim Einrichten) jede Minute scannen.
func platformFullScanSeconds() int { return 60 }
