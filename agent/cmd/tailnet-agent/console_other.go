//go:build !windows

package main

// pauseIfLaunchedByExplorer does nothing outside Windows.
//
// Elsewhere a command-line tool is run from a shell that stays open, so there
// is no vanishing window to guard against.
func pauseIfLaunchedByExplorer() {}
