//go:build windows

package main

import (
	"bufio"
	"fmt"
	"os"
	"syscall"
	"unsafe"
)

// pauseIfLaunchedByExplorer keeps the console open when someone double-clicks
// the executable.
//
// This is a command-line tool, but a downloaded .exe invites a double-click.
// Windows then opens a console, runs the program with no arguments, and closes
// the window the instant it exits — so the usage message flashes past unread
// and the tool looks broken rather than misused.
func pauseIfLaunchedByExplorer() {
	if !ownsItsConsoleAlone() {
		return
	}

	fmt.Fprint(os.Stderr, "\n"+
		"This is a command-line tool, not an installer. Run it from PowerShell\n"+
		"as Administrator, or use scripts\\install.ps1 to set it up for you.\n"+
		"\n"+
		"Press Enter to close this window.")

	bufio.NewReader(os.Stdin).ReadString('\n')
}

// ownsItsConsoleAlone reports whether this process is the only one attached to
// its console.
//
// Launched from an existing PowerShell or cmd session, the shell is attached
// too and the count is at least two. Launched from Explorer, the console was
// created for this process alone — which is exactly the case where the window
// disappears on exit.
func ownsItsConsoleAlone() bool {
	proc := syscall.NewLazyDLL("kernel32.dll").NewProc("GetConsoleProcessList")

	if err := proc.Find(); err != nil {
		// Without the call there is no way to tell, and pausing a scripted run
		// would hang it. Staying quiet is the safer failure.
		return false
	}

	pids := make([]uint32, 2)

	count, _, _ := proc.Call(
		uintptr(unsafe.Pointer(&pids[0])),
		uintptr(len(pids)),
	)

	return count == 1
}
