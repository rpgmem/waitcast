//go:build windows

// Package system is the operating system's side of the bridge.
package system

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"unsafe"

	"github.com/rpgmem/waitcast/bridge/internal/app"
	"github.com/rpgmem/waitcast/bridge/internal/escpos"
	"github.com/rpgmem/waitcast/bridge/internal/printers"
	"github.com/rpgmem/waitcast/bridge/internal/server"
)

var (
	winspool          = syscall.NewLazyDLL("winspool.drv")
	procEnumPrinters  = winspool.NewProc("EnumPrintersW")
	procOpenPrinter   = winspool.NewProc("OpenPrinterW")
	procClosePrinter  = winspool.NewProc("ClosePrinter")
	procStartDoc      = winspool.NewProc("StartDocPrinterW")
	procEndDoc        = winspool.NewProc("EndDocPrinter")
	procStartPage     = winspool.NewProc("StartPagePrinter")
	procEndPage       = winspool.NewProc("EndPagePrinter")
	procWritePrinter  = winspool.NewProc("WritePrinter")
	user32            = syscall.NewLazyDLL("user32.dll")
	procMessageBox    = user32.NewProc("MessageBoxW")
	kernel32          = syscall.NewLazyDLL("kernel32.dll")
	procAttachConsole = kernel32.NewProc("AttachConsole")
)

const (
	enumLocal       = 0x2
	enumConnections = 0x4

	statusError        = 0x2
	statusPaperOut     = 0x10
	statusOffline      = 0x80
	statusNotAvailable = 0x1000
	attrWorkOffline    = 0x400

	runKey   = `HKCU\Software\Microsoft\Windows\CurrentVersion\Run`
	runValue = "WaitCast Bridge"

	detachedProcess       = 0x00000008
	createNewProcessGroup = 0x00000200
	createNoWindow        = 0x08000000
)

// printerInfo2 is PRINTER_INFO_2W.
type printerInfo2 struct {
	ServerName, PrinterName, ShareName, PortName, DriverName, Comment, Location *uint16
	DevMode, SepFile, PrintProcessor, Datatype, Parameters, SecurityDescriptor  *uint16
	Attributes, Priority, DefaultPriority, StartTime, UntilTime, Status         uint32
	Jobs, AveragePPM                                                            uint32
}

// docInfo1 is DOC_INFO_1W.
type docInfo1 struct {
	DocName, OutputFile, Datatype *uint16
}

// Paths places everything in %LOCALAPPDATA%\WaitCast Bridge, for this user
// only, so nothing needs an administrator.
func Paths() (app.Paths, error) {
	base := os.Getenv("LOCALAPPDATA")
	if base == "" {
		return app.Paths{}, errors.New("LOCALAPPDATA is not set")
	}
	dir := filepath.Join(base, "WaitCast Bridge")
	return app.Paths{
		Dir:    dir,
		Exe:    filepath.Join(dir, "waitcast-bridge.exe"),
		Config: filepath.Join(dir, "config.json"),
		Token:  filepath.Join(dir, "control.token"),
	}, nil
}

// Console attaches the terminal the program was started from, if any: the
// program is built without a console window of its own, so `version` and
// `status` would print nowhere otherwise.
func Console() {
	const attachParent = ^uintptr(0)
	if r, _, _ := procAttachConsole.Call(attachParent); r == 0 {
		return
	}
	if f, err := os.OpenFile("CONOUT$", os.O_WRONLY, 0); err == nil {
		os.Stdout = f
		os.Stderr = f
	}
}

func utf16(p *uint16) string {
	if p == nil {
		return ""
	}
	n := 0
	for *(*uint16)(unsafe.Add(unsafe.Pointer(p), n*2)) != 0 {
		n++
	}
	return syscall.UTF16ToString(unsafe.Slice(p, n))
}

// Spooler lists and prints through the Windows print spooler, so the
// vendor's driver stays installed and the bytes go out RAW.
type Spooler struct{}

// Backend returns the Windows backend.
func Backend() server.Backend { return Spooler{} }

func enum() ([]printerInfo2, error) {
	var needed, returned uint32
	flags := uintptr(enumLocal | enumConnections)
	procEnumPrinters.Call(flags, 0, 2, 0, 0, uintptr(unsafe.Pointer(&needed)), uintptr(unsafe.Pointer(&returned)))
	if needed == 0 {
		return nil, nil
	}
	buf := make([]byte, needed)
	r, _, err := procEnumPrinters.Call(flags, 0, 2, uintptr(unsafe.Pointer(&buf[0])), uintptr(needed),
		uintptr(unsafe.Pointer(&needed)), uintptr(unsafe.Pointer(&returned)))
	if r == 0 {
		return nil, err
	}
	if returned == 0 {
		return nil, nil
	}
	infos := unsafe.Slice((*printerInfo2)(unsafe.Pointer(&buf[0])), returned)
	// The strings point into buf, and those pointers keep it alive.
	out := make([]printerInfo2, len(infos))
	copy(out, infos)
	return out, nil
}

// List returns every queue with its port's kind.
func (Spooler) List() ([]printers.Printer, error) {
	infos, err := enum()
	if err != nil {
		return nil, err
	}
	list := make([]printers.Printer, 0, len(infos))
	for _, in := range infos {
		list = append(list, printers.New(utf16(in.PrinterName), printers.WindowsPortKind(utf16(in.PortName)), utf16(in.DriverName)))
	}
	return list, nil
}

// Status reads what the driver tells the spooler: offline and out of paper.
// A driver that says nothing leaves both unknown.
func (Spooler) Status(name string) (server.Status, error) {
	infos, err := enum()
	if err != nil {
		return server.Status{}, err
	}
	for _, in := range infos {
		if utf16(in.PrinterName) != name {
			continue
		}
		st := server.Status{Paper: escpos.PaperUnknown}
		if in.Status&(statusOffline|statusNotAvailable|statusError) != 0 || in.Attributes&attrWorkOffline != 0 {
			off := false
			st.Connected = &off
		}
		if in.Status&statusPaperOut != 0 {
			st.Paper = escpos.PaperOut
		}
		return st, nil
	}
	return server.Status{}, errors.New("printer not found")
}

// Print sends the bytes as one RAW document.
func (Spooler) Print(name string, data []byte) error {
	pname, err := syscall.UTF16PtrFromString(name)
	if err != nil {
		return err
	}
	var h syscall.Handle
	if r, _, err := procOpenPrinter.Call(uintptr(unsafe.Pointer(pname)), uintptr(unsafe.Pointer(&h)), 0); r == 0 {
		return fmt.Errorf("open printer: %w", err)
	}
	defer procClosePrinter.Call(uintptr(h))

	doc := docInfo1{
		DocName:  syscall.StringToUTF16Ptr("WaitCast ticket"),
		Datatype: syscall.StringToUTF16Ptr("RAW"),
	}
	if r, _, err := procStartDoc.Call(uintptr(h), 1, uintptr(unsafe.Pointer(&doc))); r == 0 {
		return fmt.Errorf("start document: %w", err)
	}
	defer procEndDoc.Call(uintptr(h))
	if r, _, err := procStartPage.Call(uintptr(h)); r == 0 {
		return fmt.Errorf("start page: %w", err)
	}
	defer procEndPage.Call(uintptr(h))

	for len(data) > 0 {
		var written uint32
		r, _, err := procWritePrinter.Call(uintptr(h), uintptr(unsafe.Pointer(&data[0])), uintptr(len(data)), uintptr(unsafe.Pointer(&written)))
		if r == 0 {
			return fmt.Errorf("write: %w", err)
		}
		if written == 0 {
			return errors.New("write: the printer took nothing")
		}
		data = data[written:]
	}
	return nil
}

// Windows installs the bridge for the current user: a value under the Run
// key starts it at login, with no administrator and no service.
type Windows struct{}

// Platform returns the Windows platform.
func Platform() app.Platform { return Windows{} }

func hidden(name string, args ...string) error {
	cmd := exec.Command(name, args...)
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true, CreationFlags: createNoWindow}
	if out, err := cmd.CombinedOutput(); err != nil {
		return fmt.Errorf("%s: %v: %s", name, err, strings.TrimSpace(string(out)))
	}
	return nil
}

// Register adds the Run value.
func (Windows) Register(p app.Paths) error {
	return hidden("reg", "add", runKey, "/v", runValue, "/t", "REG_SZ", "/d", `"`+p.Exe+`" run`, "/f")
}

// Unregister removes the Run value; a missing one is already removed.
func (Windows) Unregister(app.Paths) error {
	if hidden("reg", "query", runKey, "/v", runValue) != nil {
		return nil
	}
	return hidden("reg", "delete", runKey, "/v", runValue, "/f")
}

// Launch starts the installed program detached, with no window.
func (Windows) Launch(p app.Paths) error {
	cmd := exec.Command(p.Exe, "run")
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true, CreationFlags: detachedProcess | createNewProcessGroup}
	if err := cmd.Start(); err != nil {
		return err
	}
	return cmd.Process.Release()
}

// Remove deletes the folder. A program cannot delete itself while it runs,
// so when the one running is the installed copy a hidden command deletes
// the folder a moment after it exits.
func (Windows) Remove(p app.Paths) error {
	self, _ := os.Executable()
	if !strings.EqualFold(filepath.Clean(self), filepath.Clean(p.Exe)) {
		return os.RemoveAll(p.Dir)
	}
	cmd := exec.Command("cmd", "/c", "ping -n 3 127.0.0.1 >nul & rmdir /s /q \""+p.Dir+"\"")
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true, CreationFlags: createNoWindow | detachedProcess}
	if err := cmd.Start(); err != nil {
		return err
	}
	return cmd.Process.Release()
}

// Tell shows a message box: a double-clicked program has no terminal.
func (Windows) Tell(title, text string) {
	t, _ := syscall.UTF16PtrFromString(title)
	m, _ := syscall.UTF16PtrFromString(text)
	const okInformation = 0x40
	procMessageBox.Call(0, uintptr(unsafe.Pointer(m)), uintptr(unsafe.Pointer(t)), okInformation)
}
