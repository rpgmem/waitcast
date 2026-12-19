//go:build linux

package system

import (
	"bytes"
	"errors"
	"io"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/rpgmem/waitcast/bridge/internal/app"
	"github.com/rpgmem/waitcast/bridge/internal/escpos"
	"github.com/rpgmem/waitcast/bridge/internal/printers"
)

// devices makes a fake /dev/usb with lp0 (an Epson with its IEEE 1284 id)
// and lp1 (no id).
func devices(t *testing.T) (*Linux, string) {
	t.Helper()
	root := t.TempDir()
	dev := filepath.Join(root, "dev", "usb")
	if err := os.MkdirAll(dev, 0o755); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"lp0", "lp1"} {
		if err := os.WriteFile(filepath.Join(dev, name), nil, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	id := filepath.Join(root, "sys", "class", "usbmisc", "lp0", "device")
	if err := os.MkdirAll(id, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(id, "ieee1284_id"), []byte("MFG:EPSON;CMD:ESC/POS;MDL:TM-T20X;CLS:PRINTER;"), 0o600); err != nil {
		t.Fatal(err)
	}
	return &Linux{
		Devices: filepath.Join(dev, "lp*"),
		Sysfs:   filepath.Join(root, "sys"),
		Lpstat:  func() (string, error) { return "device for Office: ipp://office.local/ipp\n", nil },
		Lp:      func(string, []byte) error { return nil },
		Timeout: 200 * time.Millisecond,
	}, dev
}

func TestListDevicesThenQueues(t *testing.T) {
	l, dev := devices(t)
	got, err := l.List()
	if err != nil {
		t.Fatal(err)
	}
	want := []printers.Printer{
		printers.New(filepath.Join(dev, "lp0"), printers.KindUSB, "TM-T20X receipt"),
		printers.New(filepath.Join(dev, "lp1"), printers.KindUSB, ""),
		printers.New("Office", printers.KindOther, ""),
	}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("List = %+v, want %+v", got, want)
	}
	if !got[0].Receipt || got[1].Receipt {
		t.Fatal("the IEEE 1284 id did not mark the receipt printer")
	}
}

func TestListWithoutCups(t *testing.T) {
	l, _ := devices(t)
	l.Lpstat = func() (string, error) { return "", errors.New("lpstat: not found") }
	got, err := l.List()
	if err != nil || len(got) != 2 {
		t.Fatalf("List = %+v, %v", got, err)
	}
}

func TestIeee1284Model(t *testing.T) {
	cases := map[string]string{
		"MFG:EPSON;CMD:ESC/POS;MDL:TM-T20X;":              "receipt TM-T20X",
		"MANUFACTURER:HP;COMMAND SET:PCL;MODEL:LaserJet;": "LaserJet",
		"":        "",
		"garbage": "",
	}
	for id, want := range cases {
		if got := ieee1284Model(id); got != want {
			t.Errorf("ieee1284Model(%q) = %q, want %q", id, got, want)
		}
	}
}

func TestPrintToADevice(t *testing.T) {
	l, dev := devices(t)
	if err := l.Print(filepath.Join(dev, "lp0"), []byte("\x1b@A012")); err != nil {
		t.Fatal(err)
	}
	if got, _ := os.ReadFile(filepath.Join(dev, "lp0")); string(got) != "\x1b@A012" {
		t.Fatalf("device holds %q", got)
	}
}

func TestPrintRefusesAnyOtherFile(t *testing.T) {
	l, _ := devices(t)
	other := filepath.Join(t.TempDir(), "sda")
	if err := os.WriteFile(other, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := l.Print(other, []byte("x")); err == nil {
		t.Fatal("printed to a file that is not a printer device")
	}
	if got, _ := os.ReadFile(other); len(got) != 0 {
		t.Fatal("the file was written")
	}
}

func TestPrintToAMissingDevice(t *testing.T) {
	l, dev := devices(t)
	if err := l.Print(filepath.Join(dev, "lp9"), []byte("x")); err == nil {
		t.Fatal("printed to a device that is gone")
	}
}

func TestPrintToACupsQueue(t *testing.T) {
	l, _ := devices(t)
	var queue string
	var data []byte
	l.Lp = func(q string, d []byte) error { queue, data = q, d; return nil }
	if err := l.Print("TM_T20X", []byte("x")); err != nil || queue != "TM_T20X" || string(data) != "x" {
		t.Fatalf("lp got %q %q %v", queue, data, err)
	}
}

func TestStatusOfAQueueIsUnknown(t *testing.T) {
	l, _ := devices(t)
	st, err := l.Status("Office")
	if err != nil || st.Connected != nil || st.Paper != escpos.PaperUnknown {
		t.Fatalf("status = %+v %v", st, err)
	}
}

func TestStatusOfASilentDevice(t *testing.T) {
	l, dev := devices(t)
	st, err := l.Status(filepath.Join(dev, "lp1"))
	if err != nil || st.Connected == nil || !*st.Connected || st.Paper != escpos.PaperUnknown {
		t.Fatalf("status = %+v %v", st, err)
	}
	if got, _ := os.ReadFile(filepath.Join(dev, "lp1")); !bytes.Equal(got, escpos.PaperRequest) {
		t.Fatalf("request sent %x", got)
	}
}

func TestStatusOfAMissingDevice(t *testing.T) {
	l, dev := devices(t)
	if _, err := l.Status(filepath.Join(dev, "lp9")); err == nil {
		t.Fatal("a missing device has a status")
	}
}

// port answers DLE EOT 4 after a number of EAGAINs.
type port struct {
	wrote    []byte
	waits    int
	answer   []byte
	readErr  error
	writeErr error
	deadline bool
}

func (p *port) Write(b []byte) (int, error) {
	if p.writeErr != nil {
		return 0, p.writeErr
	}
	p.wrote = append(p.wrote, b...)
	return len(b), nil
}

func (p *port) Read(b []byte) (int, error) {
	if p.waits > 0 {
		p.waits--
		return 0, syscall.EAGAIN
	}
	if p.readErr != nil {
		return 0, p.readErr
	}
	if len(p.answer) == 0 {
		return 0, io.EOF
	}
	return copy(b, p.answer), nil
}

type polledPort struct{ port }

func (p *polledPort) SetReadDeadline(time.Time) error { p.deadline = true; return nil }

func TestProbeReadsTheAnswer(t *testing.T) {
	p := &port{waits: 2, answer: []byte{0x72}}
	got, err := probe(p, time.Now().Add(time.Second))
	if err != nil || got != escpos.PaperOut || !bytes.Equal(p.wrote, escpos.PaperRequest) {
		t.Fatalf("probe = %s %v, wrote %x", got, err, p.wrote)
	}
}

func TestProbeGivesUpAtTheDeadline(t *testing.T) {
	p := &port{waits: 1 << 30}
	start := time.Now()
	got, err := probe(p, start.Add(150*time.Millisecond))
	if err != nil || got != escpos.PaperUnknown {
		t.Fatalf("probe = %s %v", got, err)
	}
	if time.Since(start) > 2*time.Second {
		t.Fatal("probe did not stop at the deadline")
	}
}

func TestProbeOnAPolledPortReadsOnce(t *testing.T) {
	p := &polledPort{port{readErr: os.ErrDeadlineExceeded}}
	got, err := probe(p, time.Now().Add(time.Second))
	if err != nil || got != escpos.PaperUnknown || !p.deadline {
		t.Fatalf("probe = %s %v deadline %v", got, err, p.deadline)
	}
	p = &polledPort{port{answer: []byte{0x12}}}
	if got, _ := probe(p, time.Now().Add(time.Second)); got != escpos.PaperOK {
		t.Fatalf("probe = %s", got)
	}
}

func TestProbeReportsAFailedWrite(t *testing.T) {
	if _, err := probe(&port{writeErr: errors.New("gone")}, time.Now()); err == nil {
		t.Fatal("a failed write was not reported")
	}
}

func TestStatusReportsAFailedWrite(t *testing.T) {
	l, dev := devices(t)
	name := filepath.Join(dev, "lp1")
	if err := os.Chmod(name, 0o400); err != nil {
		t.Fatal(err)
	}
	if os.Geteuid() == 0 {
		t.Skip("root writes to a read-only file")
	}
	if _, err := l.Status(name); err == nil {
		t.Fatal("a read-only device has a status")
	}
}

func systemd(t *testing.T) (*Systemd, *[]string, *bytes.Buffer) {
	t.Helper()
	var ran []string
	out := &bytes.Buffer{}
	s := &Systemd{
		UnitDir: filepath.Join(t.TempDir(), "systemd", "user"),
		Run: func(name string, args ...string) error {
			ran = append(ran, name+" "+strings.Join(args, " "))
			return nil
		},
		Out:     out,
		Devices: filepath.Join(t.TempDir(), "lp*"),
	}
	return s, &ran, out
}

func TestRegisterWritesAndEnablesTheUnit(t *testing.T) {
	s, ran, _ := systemd(t)
	p := app.Paths{Exe: "/home/ana/.local/share/waitcast-bridge/waitcast-bridge"}
	if err := s.Register(p); err != nil {
		t.Fatal(err)
	}
	unit, err := os.ReadFile(s.unit())
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"ExecStart=" + p.Exe + " run\n", "Restart=on-failure", "WantedBy=default.target"} {
		if !strings.Contains(string(unit), want) {
			t.Fatalf("unit lacks %q:\n%s", want, unit)
		}
	}
	want := []string{"systemctl --user daemon-reload", "systemctl --user enable " + Unit}
	if !reflect.DeepEqual(*ran, want) {
		t.Fatalf("ran %q", *ran)
	}
	if err := s.Launch(p); err != nil || (*ran)[2] != "systemctl --user restart "+Unit {
		t.Fatalf("launch ran %q %v", *ran, err)
	}
}

func TestRegisterQuotesAPathWithSpaces(t *testing.T) {
	s, _, _ := systemd(t)
	if err := s.Register(app.Paths{Exe: `/home/ana maria/bridge`}); err != nil {
		t.Fatal(err)
	}
	unit, _ := os.ReadFile(s.unit())
	if !strings.Contains(string(unit), `ExecStart="/home/ana maria/bridge" run`) {
		t.Fatalf("unit:\n%s", unit)
	}
	if quote(`a"b\c`) != `"a\"b\\c"` {
		t.Fatalf("quote = %s", quote(`a"b\c`))
	}
}

func TestRegisterReportsFailures(t *testing.T) {
	s, _, _ := systemd(t)
	fail := 0
	s.Run = func(string, ...string) error {
		fail++
		if fail == 1 {
			return errors.New("no user bus")
		}
		return nil
	}
	if err := s.Register(app.Paths{Exe: "/x"}); err == nil {
		t.Fatal("daemon-reload failure was not reported")
	}

	s, _, _ = systemd(t)
	blocker := filepath.Join(t.TempDir(), "file")
	if err := os.WriteFile(blocker, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	s.UnitDir = filepath.Join(blocker, "user")
	if err := s.Register(app.Paths{Exe: "/x"}); err == nil {
		t.Fatal("a unit under a file was written")
	}

	s, _, _ = systemd(t)
	if err := os.MkdirAll(s.unit(), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := s.Register(app.Paths{Exe: "/x"}); err == nil {
		t.Fatal("a unit over a directory was written")
	}
}

func TestUnregister(t *testing.T) {
	s, ran, _ := systemd(t)
	if err := s.Unregister(app.Paths{}); err != nil || len(*ran) != 0 {
		t.Fatalf("without a unit: %q %v", *ran, err)
	}
	if err := s.Register(app.Paths{Exe: "/x"}); err != nil {
		t.Fatal(err)
	}
	*ran = nil
	if err := s.Unregister(app.Paths{}); err != nil {
		t.Fatal(err)
	}
	want := []string{"systemctl --user disable --now " + Unit, "systemctl --user daemon-reload"}
	if !reflect.DeepEqual(*ran, want) {
		t.Fatalf("ran %q", *ran)
	}
	if _, err := os.Stat(s.unit()); !os.IsNotExist(err) {
		t.Fatal("the unit is still there")
	}

	if err := s.Register(app.Paths{Exe: "/x"}); err != nil {
		t.Fatal(err)
	}
	s.Run = func(string, ...string) error { return errors.New("bus") }
	if err := s.Unregister(app.Paths{}); err == nil {
		t.Fatal("a failed disable was not reported")
	}
}

func TestRemoveDeletesProgramAndConfiguration(t *testing.T) {
	s, _, _ := systemd(t)
	root := t.TempDir()
	p := app.Paths{Dir: filepath.Join(root, "share"), Config: filepath.Join(root, "conf", "config.json")}
	for _, d := range []string{p.Dir, filepath.Dir(p.Config)} {
		if err := os.MkdirAll(d, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := s.Remove(p); err != nil {
		t.Fatal(err)
	}
	for _, d := range []string{p.Dir, filepath.Dir(p.Config)} {
		if _, err := os.Stat(d); !os.IsNotExist(err) {
			t.Fatalf("%s is still there", d)
		}
	}
}

func TestTellAddsTheGroupHintOnlyWhenADeviceIsNotWritable(t *testing.T) {
	s, _, out := systemd(t)
	s.Tell("WaitCast Bridge", "Running.")
	if got := out.String(); got != "WaitCast Bridge\n\nRunning.\n" {
		t.Fatalf("told %q", got)
	}
	dir := filepath.Dir(s.Devices)
	if err := os.WriteFile(filepath.Join(dir, "lp0"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	out.Reset()
	s.Tell("WaitCast Bridge", "Running.")
	if strings.Contains(out.String(), "usermod") {
		t.Fatal("a writable device got the hint")
	}
	if os.Geteuid() == 0 {
		t.Skip("root writes to a read-only file")
	}
	if err := os.Chmod(filepath.Join(dir, "lp0"), 0o400); err != nil {
		t.Fatal(err)
	}
	out.Reset()
	s.Tell("WaitCast Bridge", "Running.")
	if !strings.Contains(out.String(), "usermod -aG lp") {
		t.Fatalf("no hint: %q", out.String())
	}
}

func TestPathsAreUnderTheUsersHome(t *testing.T) {
	t.Setenv("HOME", "/home/ana")
	t.Setenv("XDG_CONFIG_HOME", "")
	p, err := Paths()
	if err != nil {
		t.Fatal(err)
	}
	want := app.Paths{
		Dir:    "/home/ana/.local/share/waitcast-bridge",
		Exe:    "/home/ana/.local/share/waitcast-bridge/waitcast-bridge",
		Config: "/home/ana/.config/waitcast-bridge/config.json",
		Token:  "/home/ana/.config/waitcast-bridge/control.token",
	}
	if p != want {
		t.Fatalf("Paths = %+v", p)
	}
}

func TestConstructors(t *testing.T) {
	Console()
	l := Backend().(*Linux)
	if l.Devices != "/dev/usb/lp*" || l.Timeout <= 0 {
		t.Fatalf("backend %+v", l)
	}
	// Neither command is installed in a test container, and both report it.
	if _, err := l.Lpstat(); err == nil {
		t.Log("lpstat is installed here")
	}
	if err := l.Lp("none", []byte("x")); err == nil {
		t.Fatal("lp to a missing queue succeeded")
	}
	p := Platform().(*Systemd)
	if !strings.HasSuffix(p.UnitDir, filepath.Join("systemd", "user")) {
		t.Fatalf("unit dir %s", p.UnitDir)
	}
	if err := p.Run("false"); err == nil || !strings.Contains(err.Error(), "false") {
		t.Fatalf("a failed command: %v", err)
	}
	if err := p.Run("true"); err != nil {
		t.Fatal(err)
	}
}
