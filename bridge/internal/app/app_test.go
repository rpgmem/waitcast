package app

import (
	"bytes"
	"context"
	"errors"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/rpgmem/waitcast/bridge/internal/config"
	"github.com/rpgmem/waitcast/bridge/internal/printers"
	"github.com/rpgmem/waitcast/bridge/internal/server"
)

type backend struct{}

func (backend) List() ([]printers.Printer, error)    { return nil, nil }
func (backend) Print(string, []byte) error           { return nil }
func (backend) Status(string) (server.Status, error) { return server.Status{Paper: "ok"}, nil }

// platform runs the "installed" copy as a goroutine of the test.
type platform struct {
	t          *testing.T
	app        *App
	mu         sync.Mutex
	registered bool
	removed    bool
	launches   int
	told       []string
	failOn     string
	noStart    bool
	runs       sync.WaitGroup
}

func (p *platform) fail(step string) error {
	if p.failOn == step {
		return errors.New(step + " failed")
	}
	return nil
}

func (p *platform) Register(Paths) error {
	p.registered = true
	return p.fail("register")
}

func (p *platform) Unregister(Paths) error {
	p.registered = false
	return p.fail("unregister")
}

func (p *platform) Launch(Paths) error {
	if err := p.fail("launch"); err != nil {
		return err
	}
	p.launches++
	if p.noStart {
		return nil
	}
	p.runs.Add(1)
	go func() {
		defer p.runs.Done()
		if err := p.app.Run(context.Background(), backend{}); err != nil {
			p.t.Errorf("run: %v", err)
		}
	}()
	return nil
}

func (p *platform) Tell(_, text string) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.told = append(p.told, text)
}

func (p *platform) Remove(paths Paths) error {
	p.removed = true
	if err := p.fail("remove"); err != nil {
		return err
	}
	return os.RemoveAll(paths.Dir)
}

func freePort(t *testing.T) int {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	return ln.Addr().(*net.TCPAddr).Port
}

func newApp(t *testing.T) (*App, *platform, *bytes.Buffer) {
	t.Helper()
	dir := t.TempDir()
	self := filepath.Join(dir, "download", "waitcast-bridge")
	if err := os.MkdirAll(filepath.Dir(self), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(self, []byte("program"), 0o755); err != nil {
		t.Fatal(err)
	}
	inst := filepath.Join(dir, "installed")
	out := &bytes.Buffer{}
	a := &App{
		Version: "1.2.3",
		Port:    freePort(t),
		Paths: Paths{
			Dir:    inst,
			Exe:    filepath.Join(inst, "waitcast-bridge"),
			Config: filepath.Join(inst, "config.json"),
			Token:  filepath.Join(inst, "control.token"),
		},
		Self: self,
		Out:  out,
		Wait: 3 * time.Second,
	}
	p := &platform{t: t, app: a}
	a.Platform = p
	t.Cleanup(func() {
		_ = a.stop()
		p.runs.Wait()
	})
	return a, p, out
}

func TestInstallCopiesForgetsTheOriginAndStarts(t *testing.T) {
	a, p, _ := newApp(t)
	if err := os.MkdirAll(a.Paths.Dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := config.Save(a.Paths.Config, config.Config{Origin: "https://old.example", Printer: "TM"}); err != nil {
		t.Fatal(err)
	}
	if err := a.Install(); err != nil {
		t.Fatalf("install: %v", err)
	}
	if got, _ := os.ReadFile(a.Paths.Exe); string(got) != "program" {
		t.Fatalf("installed program = %q", got)
	}
	cfg, _ := config.Load(a.Paths.Config)
	if cfg.Origin != "" || cfg.Printer != "TM" {
		t.Fatalf("after install the configuration is %+v", cfg)
	}
	if !p.registered || p.launches != 1 {
		t.Fatalf("registered %v, launches %d", p.registered, p.launches)
	}
	if api, version, err := a.Running(); err != nil || api != "v1" || version != "1.2.3" {
		t.Fatalf("running: %s %s %v", api, version, err)
	}
	if len(p.told) != 1 || !strings.Contains(p.told[0], "running (version 1.2.3)") {
		t.Fatalf("told %q", p.told)
	}
}

func TestInstallAgainReplacesTheRunningCopy(t *testing.T) {
	a, p, _ := newApp(t)
	if err := a.Install(); err != nil {
		t.Fatal(err)
	}
	if err := a.Install(); err != nil {
		t.Fatalf("second install: %v", err)
	}
	if p.launches != 2 {
		t.Fatalf("launches %d", p.launches)
	}
	if _, _, err := a.Running(); err != nil {
		t.Fatalf("not running after the second install: %v", err)
	}
}

func TestInstallFromTheInstalledCopyDoesNotCopyOverItself(t *testing.T) {
	a, _, _ := newApp(t)
	if err := os.MkdirAll(a.Paths.Dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(a.Paths.Exe, []byte("installed"), 0o755); err != nil {
		t.Fatal(err)
	}
	a.Self = a.Paths.Exe
	if err := a.Install(); err != nil {
		t.Fatal(err)
	}
	if got, _ := os.ReadFile(a.Paths.Exe); string(got) != "installed" {
		t.Fatalf("program = %q", got)
	}
}

func TestInstallStartsOverFromABrokenConfiguration(t *testing.T) {
	a, _, _ := newApp(t)
	if err := os.MkdirAll(a.Paths.Dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(a.Paths.Config, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := a.Install(); err != nil {
		t.Fatal(err)
	}
	if cfg, err := config.Load(a.Paths.Config); err != nil || cfg != (config.Config{}) {
		t.Fatalf("configuration %+v %v", cfg, err)
	}
}

func TestInstallReportsEachFailure(t *testing.T) {
	for _, step := range []string{"register", "launch"} {
		a, p, _ := newApp(t)
		p.failOn = step
		if err := a.Install(); err == nil {
			t.Fatalf("%s: no error", step)
		}
		if len(p.told) != 1 || !strings.Contains(p.told[0], "could not be installed") {
			t.Fatalf("%s: told %q", step, p.told)
		}
	}

	a, p, _ := newApp(t)
	p.noStart = true
	a.Wait = 300 * time.Millisecond
	if err := a.Install(); err == nil || !strings.Contains(err.Error(), "did not start") {
		t.Fatalf("a copy that never answers: %v", err)
	}

	a, _, _ = newApp(t)
	a.Self = filepath.Join(t.TempDir(), "missing")
	if err := a.Install(); err == nil {
		t.Fatal("installed a missing program")
	}

	a, _, _ = newApp(t)
	if err := os.WriteFile(filepath.Dir(a.Paths.Dir)+"/installed", nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := a.Install(); err == nil {
		t.Fatal("installed into a file")
	}
}

func TestInstallFailsWhenTheConfigurationCannotBeSaved(t *testing.T) {
	a, _, _ := newApp(t)
	blocker := filepath.Join(t.TempDir(), "file")
	if err := os.WriteFile(blocker, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	a.Paths.Config = filepath.Join(blocker, "config.json")
	if err := a.Install(); err == nil {
		t.Fatal("installed without a configuration")
	}
}

func TestUninstallStopsAndRemoves(t *testing.T) {
	a, p, _ := newApp(t)
	if err := a.Install(); err != nil {
		t.Fatal(err)
	}
	if err := a.Uninstall(); err != nil {
		t.Fatalf("uninstall: %v", err)
	}
	if p.registered || !p.removed {
		t.Fatalf("registered %v, removed %v", p.registered, p.removed)
	}
	if _, _, err := a.Running(); err == nil {
		t.Fatal("still running")
	}
	if _, err := os.Stat(a.Paths.Dir); !os.IsNotExist(err) {
		t.Fatal("the directory is still there")
	}
	if last := p.told[len(p.told)-1]; !strings.Contains(last, "removed") {
		t.Fatalf("told %q", p.told)
	}
}

func TestUninstallReportsFailure(t *testing.T) {
	for _, step := range []string{"unregister", "remove"} {
		a, p, _ := newApp(t)
		p.failOn = step
		if err := a.Uninstall(); err == nil {
			t.Fatalf("%s: no error", step)
		}
		if !strings.Contains(p.told[len(p.told)-1], "could not be removed") {
			t.Fatalf("%s: told %q", step, p.told)
		}
	}
}

func TestStopToleratesAStaleTokenAndReportsARefusal(t *testing.T) {
	a, _, _ := newApp(t)
	if err := os.MkdirAll(a.Paths.Dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(a.Paths.Token, []byte("fake-stale"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := a.stop(); err != nil {
		t.Fatalf("stale token: %v", err)
	}

	// Something else on the port that refuses the stop.
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusForbidden)
	})}
	go srv.Serve(ln)
	defer srv.Close()
	a.Port = ln.Addr().(*net.TCPAddr).Port
	if err := a.stop(); err == nil {
		t.Fatal("a refused stop was not reported")
	}
	if _, _, err := a.Running(); err == nil {
		t.Fatal("a 403 read as a running bridge")
	}
}

func TestRunningRejectsAnAnswerThatIsNotTheBridge(t *testing.T) {
	a, _, _ := newApp(t)
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Write([]byte("<html>"))
	})}
	go srv.Serve(ln)
	defer srv.Close()
	a.Port = ln.Addr().(*net.TCPAddr).Port
	if _, _, err := a.Running(); err == nil {
		t.Fatal("an HTML page read as the bridge")
	}
}

func TestStatusSaysWhatItKnows(t *testing.T) {
	a, _, out := newApp(t)
	if err := a.Status(); err != nil {
		t.Fatal(err)
	}
	if s := out.String(); !strings.Contains(s, "not running") || !strings.Contains(s, "Site: (none yet)") {
		t.Fatalf("status before install:\n%s", s)
	}
	if err := a.Install(); err != nil {
		t.Fatal(err)
	}
	if err := config.Save(a.Paths.Config, config.Config{Origin: "https://school.example", Printer: "TM"}); err != nil {
		t.Fatal(err)
	}
	out.Reset()
	if err := a.Status(); err != nil {
		t.Fatal(err)
	}
	if s := out.String(); !strings.Contains(s, "running, version 1.2.3, API v1") ||
		!strings.Contains(s, "Site: https://school.example") || !strings.Contains(s, "Printer: TM") {
		t.Fatalf("status after install:\n%s", s)
	}

	if err := os.WriteFile(a.Paths.Config, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := a.Status(); err == nil {
		t.Fatal("a broken configuration was not reported")
	}
}

func TestRunRefusesATakenPortAndABrokenConfiguration(t *testing.T) {
	a, _, _ := newApp(t)
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	a.Port = ln.Addr().(*net.TCPAddr).Port
	if err := a.Run(context.Background(), backend{}); err == nil || !strings.Contains(err.Error(), "already running") {
		t.Fatalf("taken port: %v", err)
	}

	a, _, _ = newApp(t)
	if err := os.MkdirAll(a.Paths.Dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(a.Paths.Config, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := a.Run(context.Background(), backend{}); err == nil {
		t.Fatal("ran with a broken configuration")
	}

	a, _, _ = newApp(t)
	blocker := filepath.Join(t.TempDir(), "file")
	if err := os.WriteFile(blocker, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	a.Paths.Token = filepath.Join(blocker, "control.token")
	if err := a.Run(context.Background(), backend{}); err == nil {
		t.Fatal("ran without a token file")
	}
}

func TestRunStopsWithItsContextAndRemovesTheToken(t *testing.T) {
	a, _, _ := newApp(t)
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx, backend{}) }()
	if err := a.until(func() bool { _, _, err := a.Running(); return err == nil }); err != nil {
		t.Fatal(err)
	}
	if info, err := os.Stat(a.Paths.Token); err != nil || info.Mode().Perm() != 0o600 {
		t.Fatalf("token file: %v %v", info, err)
	}
	cancel()
	select {
	case err := <-done:
		if err != nil {
			t.Fatal(err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("Run did not return")
	}
	if _, err := os.Stat(a.Paths.Token); !os.IsNotExist(err) {
		t.Fatal("the token file was left behind")
	}
}

func TestSamePath(t *testing.T) {
	dir := t.TempDir()
	f := filepath.Join(dir, "a")
	if err := os.WriteFile(f, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(dir, "link")
	if err := os.Symlink(f, link); err != nil {
		t.Fatal(err)
	}
	if !samePath(f, link) || samePath(f, filepath.Join(dir, "b")) || !samePath(filepath.Join(dir, "x"), filepath.Join(dir, ".", "x")) {
		t.Fatal("samePath")
	}
}
