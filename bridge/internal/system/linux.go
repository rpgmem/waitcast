//go:build linux

// Package system is the operating system's side of the bridge.
package system

import (
	"bytes"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/rpgmem/waitcast/bridge/internal/app"
	"github.com/rpgmem/waitcast/bridge/internal/escpos"
	"github.com/rpgmem/waitcast/bridge/internal/printers"
	"github.com/rpgmem/waitcast/bridge/internal/server"
)

// Unit is the systemd user unit's name.
const Unit = "waitcast-bridge.service"

// devicePattern is the only kind of device file the bridge writes to.
const devicePattern = "/dev/usb/lp*"

// Paths places the program under ~/.local/share and what it learns under
// ~/.config, for this user only.
func Paths() (app.Paths, error) {
	home, err := os.UserHomeDir()
	if err != nil {
		return app.Paths{}, err
	}
	conf, err := os.UserConfigDir()
	if err != nil {
		return app.Paths{}, err
	}
	dir := filepath.Join(home, ".local", "share", "waitcast-bridge")
	cdir := filepath.Join(conf, "waitcast-bridge")
	return app.Paths{
		Dir:    dir,
		Exe:    filepath.Join(dir, "waitcast-bridge"),
		Config: filepath.Join(cdir, "config.json"),
		Token:  filepath.Join(cdir, "control.token"),
	}, nil
}

// Console does nothing on Linux: the program always has its terminal.
func Console() {}

// Linux lists, prints to and reads the printers of a Linux computer: the
// USB printer devices themselves and the CUPS queues.
type Linux struct {
	// Devices is the glob of USB printer devices.
	Devices string
	// Sysfs is the root of /sys, where a device's IEEE 1284 id says its model.
	Sysfs string
	// Lpstat runs `lpstat -v` in the C locale.
	Lpstat func() (string, error)
	// Lp sends a raw job to a CUPS queue.
	Lp func(queue string, data []byte) error
	// Timeout bounds the wait for the paper sensor's answer.
	Timeout time.Duration
}

// Backend returns the Linux backend.
func Backend() server.Backend {
	return &Linux{
		Devices: devicePattern,
		Sysfs:   "/sys",
		Lpstat: func() (string, error) {
			cmd := exec.Command("lpstat", "-v")
			cmd.Env = append(os.Environ(), "LC_ALL=C", "LANG=C")
			out, err := cmd.Output()
			return string(out), err
		},
		Lp: func(queue string, data []byte) error {
			cmd := exec.Command("lp", "-s", "-d", queue, "-o", "raw")
			cmd.Stdin = bytes.NewReader(data)
			if out, err := cmd.CombinedOutput(); err != nil {
				return fmt.Errorf("%v: %s", err, strings.TrimSpace(string(out)))
			}
			return nil
		},
		Timeout: 1500 * time.Millisecond,
	}
}

func (l *Linux) isDevice(name string) bool {
	ok, _ := filepath.Match(l.Devices, name)
	return ok
}

// List returns the devices and the CUPS queues. A computer without CUPS
// still lists its devices.
func (l *Linux) List() ([]printers.Printer, error) {
	var list []printers.Printer
	devices, _ := filepath.Glob(l.Devices)
	for _, dev := range devices {
		id, _ := os.ReadFile(filepath.Join(l.Sysfs, "class", "usbmisc", filepath.Base(dev), "device", "ieee1284_id"))
		list = append(list, printers.New(dev, printers.KindUSB, ieee1284Model(string(id))))
	}
	if out, err := l.Lpstat(); err == nil {
		list = append(list, printers.ParseLpstat(out)...)
	}
	return list, nil
}

// ieee1284Model turns "MFG:EPSON;CMD:ESC/POS;MDL:TM-T20X;" into words the
// receipt filter reads; ESC/POS among the command sets is a receipt printer.
func ieee1284Model(id string) string {
	var model []string
	for _, field := range strings.Split(id, ";") {
		key, value, ok := strings.Cut(strings.TrimSpace(field), ":")
		if !ok {
			continue
		}
		switch strings.ToUpper(key) {
		case "MDL", "MODEL":
			model = append(model, value)
		case "CMD", "COMMAND SET":
			if strings.Contains(strings.ToUpper(value), "ESC/POS") {
				model = append(model, "receipt")
			}
		}
	}
	return strings.Join(model, " ")
}

// Print writes the bytes to the device, or sends them raw to the CUPS queue.
func (l *Linux) Print(name string, data []byte) error {
	if strings.HasPrefix(name, "/") {
		if !l.isDevice(name) {
			return errors.New("not a printer device")
		}
		f, err := os.OpenFile(name, os.O_WRONLY, 0)
		if err != nil {
			return err
		}
		_, err = f.Write(data)
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		return err
	}
	return l.Lp(name, data)
}

// Status asks a device for its paper sensor. A CUPS queue cannot be asked.
func (l *Linux) Status(name string) (server.Status, error) {
	if !l.isDevice(name) {
		return server.Status{Paper: escpos.PaperUnknown}, nil
	}
	// Non-blocking, so a printer that never answers cannot hold the request.
	f, err := os.OpenFile(name, os.O_RDWR|syscall.O_NONBLOCK, 0)
	if err != nil {
		return server.Status{}, err
	}
	defer f.Close()
	on := true
	paper, err := probe(f, time.Now().Add(l.Timeout))
	if err != nil {
		return server.Status{}, err
	}
	return server.Status{Connected: &on, Paper: paper}, nil
}

// deadliner is a file whose reads can time out (a pollable device).
type deadliner interface {
	SetReadDeadline(t time.Time) error
}

// probe sends DLE EOT 4 and reads the answer until the deadline. A device
// the poller takes gets a read deadline; any other is read again while it
// says it has nothing yet.
func probe(f io.ReadWriter, deadline time.Time) (string, error) {
	if _, err := f.Write(escpos.PaperRequest); err != nil {
		return "", err
	}
	polled := false
	if d, ok := f.(deadliner); ok {
		polled = d.SetReadDeadline(deadline) == nil
	}
	b := make([]byte, 1)
	for {
		n, err := f.Read(b)
		if n == 1 {
			return escpos.Paper(b[0]), nil
		}
		if polled || !errors.Is(err, syscall.EAGAIN) || time.Now().After(deadline) {
			// Silent, closed or timed out: the port cannot tell.
			return escpos.PaperUnknown, nil
		}
		time.Sleep(50 * time.Millisecond)
	}
}

// Systemd installs the bridge as a systemd user unit.
type Systemd struct {
	// UnitDir is ~/.config/systemd/user.
	UnitDir string
	// Run runs a command.
	Run func(name string, args ...string) error
	Out io.Writer
	// Devices is the glob of USB printer devices, for the permission hint.
	Devices string
}

// Platform returns the Linux platform.
func Platform() app.Platform {
	conf, err := os.UserConfigDir()
	if err != nil {
		conf = filepath.Join(os.Getenv("HOME"), ".config")
	}
	return &Systemd{
		UnitDir: filepath.Join(conf, "systemd", "user"),
		Run: func(name string, args ...string) error {
			out, err := exec.Command(name, args...).CombinedOutput()
			if err != nil {
				return fmt.Errorf("%s %s: %v: %s", name, strings.Join(args, " "), err, strings.TrimSpace(string(out)))
			}
			return nil
		},
		Out:     os.Stdout,
		Devices: devicePattern,
	}
}

func (s *Systemd) unit() string { return filepath.Join(s.UnitDir, Unit) }

// Register writes the unit and enables it at login.
func (s *Systemd) Register(p app.Paths) error {
	if err := os.MkdirAll(s.UnitDir, 0o755); err != nil {
		return err
	}
	unit := "[Unit]\nDescription=WaitCast Bridge (receipt printing for the WaitCast issuer)\n\n" +
		"[Service]\nExecStart=" + quote(p.Exe) + " run\nRestart=on-failure\nRestartSec=5\n\n" +
		"[Install]\nWantedBy=default.target\n"
	if err := os.WriteFile(s.unit(), []byte(unit), 0o644); err != nil {
		return err
	}
	if err := s.Run("systemctl", "--user", "daemon-reload"); err != nil {
		return err
	}
	return s.Run("systemctl", "--user", "enable", Unit)
}

// Launch (re)starts the unit, so a new program replaces the old one.
func (s *Systemd) Launch(app.Paths) error {
	return s.Run("systemctl", "--user", "restart", Unit)
}

// Unregister stops and disables the unit and deletes it.
func (s *Systemd) Unregister(app.Paths) error {
	if _, err := os.Stat(s.unit()); errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err := s.Run("systemctl", "--user", "disable", "--now", Unit); err != nil {
		return err
	}
	if err := os.Remove(s.unit()); err != nil {
		return err
	}
	return s.Run("systemctl", "--user", "daemon-reload")
}

// Remove deletes the program and what it learned.
func (s *Systemd) Remove(p app.Paths) error {
	if err := os.RemoveAll(p.Dir); err != nil {
		return err
	}
	return os.RemoveAll(filepath.Dir(p.Config))
}

// Tell writes to the terminal, adding how to reach a printer device this
// user may not write to: on most distributions, by joining the lp group.
func (s *Systemd) Tell(title, text string) {
	fmt.Fprintf(s.Out, "%s\n\n%s\n", title, text)
	devices, _ := filepath.Glob(s.Devices)
	for _, dev := range devices {
		f, err := os.OpenFile(dev, os.O_WRONLY, 0)
		if err == nil {
			f.Close()
			continue
		}
		fmt.Fprintf(s.Out, "\nThis user cannot write to %s. Add it to the printer's group (usually: sudo usermod -aG lp $USER) and sign in again.\n", dev)
		return
	}
}

func quote(path string) string {
	if strings.ContainsAny(path, " \t\"\\") {
		return `"` + strings.ReplaceAll(strings.ReplaceAll(path, `\`, `\\`), `"`, `\"`) + `"`
	}
	return path
}
