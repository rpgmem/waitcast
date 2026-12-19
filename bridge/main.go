// Command waitcast-bridge carries a WaitCast issuer's receipt bytes from the
// browser to a printer the browser cannot reach: a USB printer whose driver
// Windows owns, or a Linux printer device or CUPS queue.
//
//	waitcast-bridge install    copy into place, start at login and now
//	waitcast-bridge uninstall  stop and remove
//	waitcast-bridge run        serve the local API (what login starts)
//	waitcast-bridge status     say whether it runs and what it remembers
//	waitcast-bridge version    print the version and the API
//
// On Windows a double click, which passes no command, installs.
package main

import (
	"context"
	"fmt"
	"io"
	"os"
	"os/signal"
	"runtime"
	"syscall"
	"time"

	"github.com/rpgmem/waitcast/bridge/internal/app"
	"github.com/rpgmem/waitcast/bridge/internal/server"
	"github.com/rpgmem/waitcast/bridge/internal/system"
)

// Port is where the local API listens, on 127.0.0.1 only. The plugin
// reaches the bridge here, so it never changes within API v1.
const Port = 17901

// version is set by the release build (-ldflags "-X main.version=X.Y.Z").
var version = "dev"

func main() {
	command := commandOf(os.Args[1:], runtime.GOOS)
	if command != "run" && command != "install" && command != "uninstall" {
		// Only these print to a terminal; install and uninstall answer in a
		// message box on Windows, and run prints nothing.
		system.Console()
	}
	os.Exit(run(command, os.Stdout, os.Stderr))
}

// commandOf reads the command; a Windows double click passes none.
func commandOf(args []string, goos string) string {
	if len(args) > 0 {
		return args[0]
	}
	if goos == "windows" {
		return "install"
	}
	return ""
}

func run(command string, out, errOut io.Writer) int {
	switch command {
	case "version":
		fmt.Fprintf(out, "waitcast-bridge %s (API %s)\n", version, server.API)
		return 0
	case "", "help", "-h", "--help":
		fmt.Fprintln(out, usage)
		if command == "" {
			return 2
		}
		return 0
	}

	paths, err := system.Paths()
	if err != nil {
		fmt.Fprintln(errOut, err)
		return 1
	}
	self, err := os.Executable()
	if err != nil {
		fmt.Fprintln(errOut, err)
		return 1
	}
	a := &app.App{
		Version:  version,
		Port:     Port,
		Paths:    paths,
		Platform: system.Platform(),
		Self:     self,
		Out:      out,
		Wait:     10 * time.Second,
	}

	switch command {
	case "install":
		err = a.Install()
	case "uninstall":
		err = a.Uninstall()
	case "status":
		err = a.Status()
	case "run":
		ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
		defer stop()
		err = a.Run(ctx, system.Backend())
	default:
		fmt.Fprintf(errOut, "unknown command %q\n\n%s\n", command, usage)
		return 2
	}
	if err != nil {
		fmt.Fprintln(errOut, err)
		return 1
	}
	return 0
}

const usage = `Usage: waitcast-bridge <command>

  install    copy into place, start at login and now
  uninstall  stop and remove
  run        serve the local API on 127.0.0.1
  status     say whether it runs and what it remembers
  version    print the version and the API`
