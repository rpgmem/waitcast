// Package app is what each command of the bridge does, written against a
// Platform so the same steps run on Windows and Linux and under test.
package app

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"time"

	"github.com/rpgmem/waitcast/bridge/internal/config"
	"github.com/rpgmem/waitcast/bridge/internal/server"
)

// Paths are where the bridge keeps itself and what it learns.
type Paths struct {
	// Dir holds the installed program.
	Dir string
	// Exe is the installed program.
	Exe string
	// Config is config.json.
	Config string
	// Token is the file with the control token of the running copy.
	Token string
}

// Platform is the operating system's part of installing and running.
type Platform interface {
	// Register starts the installed program at login, for this user only.
	Register(p Paths) error
	// Unregister undoes Register.
	Unregister(p Paths) error
	// Launch starts the installed program now, in the background.
	Launch(p Paths) error
	// Tell shows a message: a message box on Windows, the terminal on Linux.
	Tell(title, text string)
	// Remove deletes what the bridge installed, even the running program.
	Remove(p Paths) error
}

// App runs the commands.
type App struct {
	Version  string
	Port     int
	Paths    Paths
	Platform Platform
	// Self is the path of the program being run.
	Self string
	Out  io.Writer
	// Wait bounds how long a command waits for a copy to stop or start.
	Wait time.Duration
}

func (a *App) base() string {
	return "http://127.0.0.1:" + strconv.Itoa(a.Port)
}

// Running reads the running copy's version, or an error when none answers.
func (a *App) Running() (api, version string, err error) {
	client := http.Client{Timeout: 2 * time.Second}
	resp, err := client.Get(a.base() + "/v1/version")
	if err != nil {
		return "", "", err
	}
	defer resp.Body.Close()
	var body struct {
		API     string `json:"api"`
		Version string `json:"version"`
	}
	if resp.StatusCode != http.StatusOK {
		return "", "", fmt.Errorf("the bridge answered %d", resp.StatusCode)
	}
	if err := json.NewDecoder(resp.Body).Decode(&body); err != nil {
		return "", "", err
	}
	return body.API, body.Version, nil
}

// stop asks a running copy to stop and waits until its port is free.
func (a *App) stop() error {
	token, err := os.ReadFile(a.Paths.Token)
	if err != nil {
		// No token, no running copy of ours.
		return nil
	}
	req, err := http.NewRequest(http.MethodPost, a.base()+"/control/stop", nil)
	if err != nil {
		return err
	}
	req.Header.Set("X-WaitCast-Control", strings.TrimSpace(string(token)))
	client := http.Client{Timeout: 2 * time.Second}
	resp, err := client.Do(req)
	if err != nil {
		// Nothing listens: a token left by a copy that did not exit cleanly.
		return nil
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusNoContent {
		return fmt.Errorf("the running bridge refused to stop (%d)", resp.StatusCode)
	}
	return a.until(func() bool { _, _, err := a.Running(); return err != nil })
}

func (a *App) until(done func() bool) error {
	deadline := time.Now().Add(a.Wait)
	for !done() {
		if time.Now().After(deadline) {
			return errors.New("timed out")
		}
		time.Sleep(100 * time.Millisecond)
	}
	return nil
}

// Install copies the program into place, forgets the trusted origin (a
// double click is how a site that changed its address is let in), starts
// it at login and now, and says so.
func (a *App) Install() error {
	err := a.install()
	if err != nil {
		a.Platform.Tell("WaitCast Bridge", "The bridge could not be installed: "+err.Error())
		return err
	}
	a.Platform.Tell("WaitCast Bridge", fmt.Sprintf(
		"The bridge is running (version %s).\n\nOpen the WaitCast issuer on this computer and choose the printer in its printer panel.", a.Version))
	return nil
}

func (a *App) install() error {
	if err := a.stop(); err != nil {
		return err
	}
	if err := os.MkdirAll(a.Paths.Dir, 0o755); err != nil {
		return err
	}
	if !samePath(a.Self, a.Paths.Exe) {
		if err := copyFile(a.Self, a.Paths.Exe); err != nil {
			return err
		}
	}
	cfg, err := config.Load(a.Paths.Config)
	if err != nil {
		// A broken file only held an origin and a printer: start over.
		cfg = config.Config{}
	}
	cfg.Origin = ""
	if err := config.Save(a.Paths.Config, cfg); err != nil {
		return err
	}
	if err := a.Platform.Register(a.Paths); err != nil {
		return err
	}
	if err := a.Platform.Launch(a.Paths); err != nil {
		return err
	}
	if err := a.until(func() bool { _, _, err := a.Running(); return err == nil }); err != nil {
		return errors.New("it did not start")
	}
	return nil
}

// Uninstall stops the bridge, removes it from login and deletes it.
func (a *App) Uninstall() error {
	err := a.stop()
	if err == nil {
		err = a.Platform.Unregister(a.Paths)
	}
	if err == nil {
		err = a.Platform.Remove(a.Paths)
	}
	if err != nil {
		a.Platform.Tell("WaitCast Bridge", "The bridge could not be removed: "+err.Error())
		return err
	}
	a.Platform.Tell("WaitCast Bridge", "The bridge was removed from this computer.")
	return nil
}

// Status prints whether a copy runs and what the bridge remembers.
func (a *App) Status() error {
	if api, version, err := a.Running(); err != nil {
		fmt.Fprintln(a.Out, "Bridge: not running")
	} else {
		fmt.Fprintf(a.Out, "Bridge: running, version %s, API %s, on 127.0.0.1:%d\n", version, api, a.Port)
	}
	cfg, err := config.Load(a.Paths.Config)
	if err != nil {
		return err
	}
	fmt.Fprintf(a.Out, "Site: %s\nPrinter: %s\nProgram: %s\nConfiguration: %s\n",
		orNone(cfg.Origin), orNone(cfg.Printer), a.Paths.Exe, a.Paths.Config)
	return nil
}

// Run serves the local API until ctx ends or a copy being installed asks it
// to stop.
func (a *App) Run(ctx context.Context, backend server.Backend) error {
	ln, err := net.Listen("tcp", net.JoinHostPort("127.0.0.1", strconv.Itoa(a.Port)))
	if err != nil {
		return fmt.Errorf("port %d is taken; is the bridge already running? %w", a.Port, err)
	}
	s, err := server.New(a.Version, a.Port, backend, a.Paths.Config)
	if err != nil {
		ln.Close()
		return err
	}
	token, err := newToken()
	if err != nil {
		ln.Close()
		return err
	}
	if err := os.MkdirAll(filepath.Dir(a.Paths.Token), 0o700); err != nil {
		ln.Close()
		return err
	}
	if err := os.WriteFile(a.Paths.Token, []byte(token), 0o600); err != nil {
		ln.Close()
		return err
	}
	defer os.Remove(a.Paths.Token)

	srv := &http.Server{
		Handler:           s,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      60 * time.Second,
	}
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	s.ControlToken = token
	s.Stop = cancel
	go func() {
		<-ctx.Done()
		shutdown, done := context.WithTimeout(context.Background(), 5*time.Second)
		defer done()
		_ = srv.Shutdown(shutdown)
	}()
	if err := srv.Serve(ln); !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}

func newToken() (string, error) {
	b := make([]byte, 32)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

func orNone(s string) string {
	if s == "" {
		return "(none yet)"
	}
	return s
}

func samePath(a, b string) bool {
	ea, err1 := filepath.EvalSymlinks(a)
	eb, err2 := filepath.EvalSymlinks(b)
	if err1 != nil || err2 != nil {
		return filepath.Clean(a) == filepath.Clean(b)
	}
	if runtime.GOOS == "windows" {
		return strings.EqualFold(filepath.Clean(ea), filepath.Clean(eb))
	}
	return filepath.Clean(ea) == filepath.Clean(eb)
}

func copyFile(from, to string) error {
	in, err := os.Open(from)
	if err != nil {
		return err
	}
	defer in.Close()
	tmp := to + ".new"
	out, err := os.OpenFile(tmp, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o755)
	if err != nil {
		return err
	}
	if _, err := io.Copy(out, in); err != nil {
		out.Close()
		os.Remove(tmp)
		return err
	}
	if err := out.Close(); err != nil {
		os.Remove(tmp)
		return err
	}
	return os.Rename(tmp, to)
}
