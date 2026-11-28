//go:build !windows

package main

// initTray: auf macOS und Linux gibt es kein Symbol im Infobereich (siehe tray.go).
func (a *App) initTray() bool { return false }
