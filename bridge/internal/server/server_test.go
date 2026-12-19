package server

import (
	"bytes"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/rpgmem/waitcast/bridge/internal/config"
	"github.com/rpgmem/waitcast/bridge/internal/printers"
)

const site = "https://school.example"

type fake struct {
	list      []printers.Printer
	listErr   error
	printed   map[string][]byte
	printErr  error
	status    Status
	statusErr error
}

func (f *fake) List() ([]printers.Printer, error) { return f.list, f.listErr }

func (f *fake) Print(name string, data []byte) error {
	if f.printErr != nil {
		return f.printErr
	}
	f.printed[name] = append(f.printed[name], data...)
	return nil
}

func (f *fake) Status(string) (Status, error) { return f.status, f.statusErr }

func newServer(t *testing.T, cfg config.Config) (*Server, *fake) {
	t.Helper()
	path := filepath.Join(t.TempDir(), "config.json")
	if cfg != (config.Config{}) {
		if err := config.Save(path, cfg); err != nil {
			t.Fatal(err)
		}
	}
	f := &fake{
		list: []printers.Printer{
			printers.New("EPSON TM-T20X", printers.KindUSB, ""),
			printers.New("Microsoft Print to PDF", printers.KindVirtual, ""),
		},
		printed: map[string][]byte{},
		status:  Status{Paper: "ok"},
	}
	s, err := New("1.2.3", 17901, f, path)
	if err != nil {
		t.Fatal(err)
	}
	return s, f
}

type req struct {
	method, path, origin, host string
	body                       string
	header                     map[string]string
}

func call(s *Server, r req) *httptest.ResponseRecorder {
	if r.host == "" {
		r.host = "127.0.0.1:17901"
	}
	hr := httptest.NewRequest(r.method, r.path, strings.NewReader(r.body))
	hr.Host = r.host
	if r.origin != "" {
		hr.Header.Set("Origin", r.origin)
	}
	for k, v := range r.header {
		hr.Header.Set(k, v)
	}
	w := httptest.NewRecorder()
	s.ServeHTTP(w, hr)
	return w
}

func decode(t *testing.T, w *httptest.ResponseRecorder) map[string]any {
	t.Helper()
	var out map[string]any
	if err := json.Unmarshal(w.Body.Bytes(), &out); err != nil {
		t.Fatalf("body %q: %v", w.Body.String(), err)
	}
	return out
}

func wantError(t *testing.T, w *httptest.ResponseRecorder, code int, reason string) {
	t.Helper()
	if w.Code != code {
		t.Fatalf("status %d, want %d (%s)", w.Code, code, w.Body.String())
	}
	if got := decode(t, w)["error"]; got != reason {
		t.Fatalf("error %v, want %s", got, reason)
	}
}

func TestFirstHttpsOriginIsKeptAndOthersRefused(t *testing.T) {
	s, _ := newServer(t, config.Config{})
	w := call(s, req{method: "GET", path: "/v1/version", origin: site})
	if w.Code != http.StatusOK || w.Header().Get("Access-Control-Allow-Origin") != site {
		t.Fatalf("first origin: %d %v", w.Code, w.Header())
	}
	saved, err := config.Load(s.ConfigPath)
	if err != nil || saved.Origin != site {
		t.Fatalf("origin not saved: %+v %v", saved, err)
	}
	w = call(s, req{method: "GET", path: "/v1/version", origin: "https://other.example"})
	wantError(t, w, http.StatusForbidden, "origin")
	if w.Header().Get("Access-Control-Allow-Origin") != "" {
		t.Fatal("a refused origin was allowed to read the answer")
	}
	if call(s, req{method: "GET", path: "/v1/version", origin: site}).Code != http.StatusOK {
		t.Fatal("the kept origin was refused later")
	}
}

func TestOnlyAPlainHttpsOriginCanBeKept(t *testing.T) {
	for _, origin := range []string{
		"http://school.example",
		"https://",
		"https://school.example/path",
		"https://user@school.example",
		"https://school.example?x=1",
		"null",
		"%zz",
	} {
		s, _ := newServer(t, config.Config{})
		wantError(t, call(s, req{method: "GET", path: "/v1/version", origin: origin}), http.StatusForbidden, "origin")
		if s.Config().Origin != "" {
			t.Fatalf("%q was kept", origin)
		}
	}
}

func TestAnOriginThatCannotBeSavedIsNotKept(t *testing.T) {
	s, _ := newServer(t, config.Config{})
	blocker := filepath.Join(t.TempDir(), "file")
	if err := os.WriteFile(blocker, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	s.ConfigPath = filepath.Join(blocker, "config.json")
	wantError(t, call(s, req{method: "GET", path: "/v1/version", origin: site}), http.StatusInternalServerError, "config")
	if s.Config().Origin != "" {
		t.Fatal("an unsaved origin was kept in memory")
	}
}

func TestForeignHostIsRefused(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site})
	for _, host := range []string{"evil.example:17901", "127.0.0.1:80", "127.0.0.1"} {
		wantError(t, call(s, req{method: "GET", path: "/v1/version", origin: site, host: host}), http.StatusForbidden, "host")
	}
	if call(s, req{method: "GET", path: "/v1/version", origin: site, host: "localhost:17901"}).Code != http.StatusOK {
		t.Fatal("localhost was refused")
	}
}

func TestNoOriginReadsOnlyTheVersion(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site, Printer: "EPSON TM-T20X"})
	w := call(s, req{method: "GET", path: "/v1/version"})
	if w.Code != http.StatusOK {
		t.Fatalf("version without origin: %d", w.Code)
	}
	if got := decode(t, w); got["api"] != "v1" || got["version"] != "1.2.3" {
		t.Fatalf("version = %v", got)
	}
	wantError(t, call(s, req{method: "GET", path: "/v1/printers"}), http.StatusForbidden, "origin")
	wantError(t, call(s, req{method: "POST", path: "/v1/print", body: "x"}), http.StatusForbidden, "origin")
}

func TestPreflightAllowsPrivateNetwork(t *testing.T) {
	s, _ := newServer(t, config.Config{})
	w := call(s, req{method: "OPTIONS", path: "/v1/print", origin: site})
	if w.Code != http.StatusNoContent {
		t.Fatalf("preflight %d", w.Code)
	}
	h := w.Header()
	if h.Get("Access-Control-Allow-Private-Network") != "true" || h.Get("Access-Control-Allow-Origin") != site ||
		!strings.Contains(h.Get("Access-Control-Allow-Methods"), "POST") || h.Get("Access-Control-Allow-Headers") != "Content-Type" {
		t.Fatalf("preflight headers %v", h)
	}
}

func TestPrintersOffersPhysicalUnlessAll(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site, Printer: "EPSON TM-T20X"})
	got := decode(t, call(s, req{method: "GET", path: "/v1/printers", origin: site}))
	if list := got["printers"].([]any); len(list) != 1 || got["selected"] != "EPSON TM-T20X" {
		t.Fatalf("printers = %v", got)
	}
	got = decode(t, call(s, req{method: "GET", path: "/v1/printers?all=1", origin: site}))
	if list := got["printers"].([]any); len(list) != 2 {
		t.Fatalf("all printers = %v", got)
	}
	entry := got["printers"].([]any)[0].(map[string]any)
	for _, key := range []string{"name", "port_kind", "receipt", "physical"} {
		if _, ok := entry[key]; !ok {
			t.Fatalf("entry lacks %s: %v", key, entry)
		}
	}
}

func TestListFailureIsReported(t *testing.T) {
	s, f := newServer(t, config.Config{Origin: site})
	f.listErr = errors.New("spooler stopped")
	wantError(t, call(s, req{method: "GET", path: "/v1/printers", origin: site}), http.StatusBadGateway, "list_failed")
	wantError(t, call(s, req{method: "POST", path: "/v1/printer", origin: site, body: `{"name":"x"}`}), http.StatusBadGateway, "list_failed")
}

func TestChoosingAPrinterIsKept(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site})
	w := call(s, req{method: "POST", path: "/v1/printer", origin: site, body: `{"name":"Microsoft Print to PDF"}`})
	if w.Code != http.StatusOK || decode(t, w)["name"] != "Microsoft Print to PDF" {
		t.Fatalf("choose: %d %s", w.Code, w.Body.String())
	}
	saved, _ := config.Load(s.ConfigPath)
	if saved.Printer != "Microsoft Print to PDF" || saved.Origin != site {
		t.Fatalf("saved %+v", saved)
	}
}

func TestChoosingRefusesUnknownOrMissingNames(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site})
	wantError(t, call(s, req{method: "POST", path: "/v1/printer", origin: site, body: `{"name":"Nope"}`}), http.StatusNotFound, "unknown_printer")
	wantError(t, call(s, req{method: "POST", path: "/v1/printer", origin: site, body: `{"name":""}`}), http.StatusBadRequest, "name")
	wantError(t, call(s, req{method: "POST", path: "/v1/printer", origin: site, body: `{`}), http.StatusBadRequest, "name")
	if s.Config().Printer != "" {
		t.Fatal("a refused name was kept")
	}
}

func TestChoiceThatCannotBeSavedIsNotKept(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site})
	blocker := filepath.Join(t.TempDir(), "file")
	if err := os.WriteFile(blocker, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	s.ConfigPath = filepath.Join(blocker, "config.json")
	wantError(t, call(s, req{method: "POST", path: "/v1/printer", origin: site, body: `{"name":"EPSON TM-T20X"}`}), http.StatusInternalServerError, "config")
	if s.Config().Printer != "" {
		t.Fatal("an unsaved choice was kept in memory")
	}
}

func TestPrintSendsTheBytesToTheChosenPrinter(t *testing.T) {
	s, f := newServer(t, config.Config{Origin: site, Printer: "EPSON TM-T20X"})
	w := call(s, req{method: "POST", path: "/v1/print", origin: site, body: "\x1b@A012\n"})
	if w.Code != http.StatusOK {
		t.Fatalf("print %d %s", w.Code, w.Body.String())
	}
	if !bytes.Equal(f.printed["EPSON TM-T20X"], []byte("\x1b@A012\n")) {
		t.Fatalf("printed %q", f.printed)
	}
}

func TestPrintRefusals(t *testing.T) {
	s, f := newServer(t, config.Config{Origin: site})
	wantError(t, call(s, req{method: "POST", path: "/v1/print", origin: site, body: "x"}), http.StatusConflict, "no_printer")

	s, _ = newServer(t, config.Config{Origin: site, Printer: "EPSON TM-T20X"})
	wantError(t, call(s, req{method: "POST", path: "/v1/print", origin: site}), http.StatusBadRequest, "empty")
	big := strings.Repeat("x", MaxJob+1)
	wantError(t, call(s, req{method: "POST", path: "/v1/print", origin: site, body: big}), http.StatusRequestEntityTooLarge, "too_large")
	if len(f.printed) != 0 {
		t.Fatal("a refused job was printed")
	}
}

type brokenBody struct{}

func (brokenBody) Read([]byte) (int, error) { return 0, errors.New("reset") }

func TestPrintWithABrokenBody(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site, Printer: "EPSON TM-T20X"})
	hr := httptest.NewRequest("POST", "/v1/print", brokenBody{})
	hr.Host = "127.0.0.1:17901"
	hr.Header.Set("Origin", site)
	w := httptest.NewRecorder()
	s.ServeHTTP(w, hr)
	wantError(t, w, http.StatusBadRequest, "body")
}

func TestPrintFailureCarriesItsReason(t *testing.T) {
	s, f := newServer(t, config.Config{Origin: site, Printer: "EPSON TM-T20X"})
	f.printErr = errors.New("device not ready")
	w := call(s, req{method: "POST", path: "/v1/print", origin: site, body: "x"})
	wantError(t, w, http.StatusBadGateway, "print_failed")
	if decode(t, w)["detail"] != "device not ready" {
		t.Fatalf("detail missing: %s", w.Body.String())
	}
}

func TestStatus(t *testing.T) {
	s, f := newServer(t, config.Config{Origin: site})
	got := decode(t, call(s, req{method: "GET", path: "/v1/status", origin: site}))
	if got["printer"] != "" || got["connected"] != nil || got["paper"] != "unknown" {
		t.Fatalf("status without a printer = %v", got)
	}

	s, f = newServer(t, config.Config{Origin: site, Printer: "EPSON TM-T20X"})
	on := true
	f.status = Status{Connected: &on, Paper: "out"}
	got = decode(t, call(s, req{method: "GET", path: "/v1/status", origin: site}))
	if got["printer"] != "EPSON TM-T20X" || got["connected"] != true || got["paper"] != "out" {
		t.Fatalf("status = %v", got)
	}

	f.statusErr = errors.New("gone")
	got = decode(t, call(s, req{method: "GET", path: "/v1/status", origin: site}))
	if got["connected"] != false || got["paper"] != "unknown" {
		t.Fatalf("status of a lost printer = %v", got)
	}
}

func TestUnknownRoute(t *testing.T) {
	s, _ := newServer(t, config.Config{Origin: site})
	wantError(t, call(s, req{method: "GET", path: "/v2/print", origin: site}), http.StatusNotFound, "not_found")
	wantError(t, call(s, req{method: "DELETE", path: "/v1/print", origin: site}), http.StatusNotFound, "not_found")
}

func TestControlStopNeedsTheTokenAndNoOrigin(t *testing.T) {
	s, _ := newServer(t, config.Config{})
	var stopped atomic.Int32
	done := make(chan struct{}, 1)
	s.Stop = func() { stopped.Add(1); done <- struct{}{} }

	wantError(t, call(s, req{method: "POST", path: "/control/stop"}), http.StatusForbidden, "control")
	s.ControlToken = "fake-control-token"
	wantError(t, call(s, req{method: "POST", path: "/control/stop", header: map[string]string{"X-WaitCast-Control": "wrong"}}), http.StatusForbidden, "control")
	wantError(t, call(s, req{method: "GET", path: "/control/stop", header: map[string]string{"X-WaitCast-Control": "fake-control-token"}}), http.StatusForbidden, "control")
	wantError(t, call(s, req{method: "POST", path: "/control/stop", origin: site, header: map[string]string{"X-WaitCast-Control": "fake-control-token"}}), http.StatusForbidden, "control")
	if stopped.Load() != 0 {
		t.Fatal("stopped without the token")
	}
	if w := call(s, req{method: "POST", path: "/control/stop", header: map[string]string{"X-WaitCast-Control": "fake-control-token"}}); w.Code != http.StatusNoContent {
		t.Fatalf("stop %d", w.Code)
	}
	select {
	case <-done:
	case <-time.After(time.Second):
		t.Fatal("Stop was not called")
	}
	// With no Stop set the answer is the same.
	s.Stop = nil
	if w := call(s, req{method: "POST", path: "/control/stop", header: map[string]string{"X-WaitCast-Control": "fake-control-token"}}); w.Code != http.StatusNoContent {
		t.Fatalf("stop without Stop %d", w.Code)
	}
}

func TestNewFailsOnABrokenConfiguration(t *testing.T) {
	path := filepath.Join(t.TempDir(), "config.json")
	if err := os.WriteFile(path, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := New("1", 1, &fake{}, path); err == nil {
		t.Fatal("a broken configuration was accepted")
	}
}
