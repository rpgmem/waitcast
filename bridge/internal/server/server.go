// Package server is the bridge's local API, version 1, on 127.0.0.1 only.
//
// Trust is by origin, set on first use: a browser page cannot forge its
// Origin header, so the first HTTPS origin that reaches the bridge is kept
// and every other one is refused. A local program could forge it, but it
// could print without the bridge anyway, so a token would add nothing.
package server

import (
	"crypto/subtle"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"sync"

	"github.com/rpgmem/waitcast/bridge/internal/config"
	"github.com/rpgmem/waitcast/bridge/internal/escpos"
	"github.com/rpgmem/waitcast/bridge/internal/printers"
)

// API is the version of this interface. The plugin asks for it, so a plugin
// and a bridge of different releases work together while it matches.
const API = "v1"

// MaxJob bounds a print job. A receipt with a logo is a few kilobytes.
const MaxJob = 1 << 20

// Status is a printer's state as far as its port can tell.
type Status struct {
	// Connected is nil when the port cannot tell.
	Connected *bool  `json:"connected"`
	Paper     string `json:"paper"`
}

// Backend is the operating system's side: listing, printing and reading a
// printer's state.
type Backend interface {
	List() ([]printers.Printer, error)
	Print(name string, data []byte) error
	Status(name string) (Status, error)
}

// Server answers the local API.
type Server struct {
	Version    string
	Port       int
	Backend    Backend
	ConfigPath string
	// ControlToken lets the bridge's own `install` and `uninstall` stop a
	// running copy. It lives in a file only the user can read.
	ControlToken string
	// Stop shuts the bridge down; called by /control/stop.
	Stop func()

	mu    sync.Mutex
	cfg   config.Config
	print sync.Mutex
}

// New loads the configuration and returns the server.
func New(version string, port int, backend Backend, configPath string) (*Server, error) {
	cfg, err := config.Load(configPath)
	if err != nil {
		return nil, err
	}
	return &Server{Version: version, Port: port, Backend: backend, ConfigPath: configPath, cfg: cfg}, nil
}

// Config returns a copy of what the bridge remembers.
func (s *Server) Config() config.Config {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.cfg
}

func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	// A page on another site could resolve its own name to 127.0.0.1 (DNS
	// rebinding); its requests carry that name in Host, never ours.
	port := ":" + strconv.Itoa(s.Port)
	if r.Host != "127.0.0.1"+port && r.Host != "localhost"+port {
		fail(w, http.StatusForbidden, "host")
		return
	}
	if r.URL.Path == "/control/stop" {
		s.control(w, r)
		return
	}

	origin := r.Header.Get("Origin")
	switch {
	case origin == "":
		// Only the bridge's own `status` command reads without an origin,
		// and it reads nothing but the version.
		if r.Method != http.MethodGet || r.URL.Path != "/v1/version" {
			fail(w, http.StatusForbidden, "origin")
			return
		}
	default:
		ok, err := s.trust(origin)
		if err != nil {
			fail(w, http.StatusInternalServerError, "config")
			return
		}
		if !ok {
			fail(w, http.StatusForbidden, "origin")
			return
		}
		h := w.Header()
		h.Set("Access-Control-Allow-Origin", origin)
		h.Add("Vary", "Origin")
	}

	if r.Method == http.MethodOptions {
		h := w.Header()
		h.Set("Access-Control-Allow-Methods", "GET, POST")
		h.Set("Access-Control-Allow-Headers", "Content-Type")
		// Chrome asks before a public page reaches a private address.
		h.Set("Access-Control-Allow-Private-Network", "true")
		h.Set("Access-Control-Max-Age", "600")
		w.WriteHeader(http.StatusNoContent)
		return
	}

	switch r.Method + " " + r.URL.Path {
	case "GET /v1/version":
		reply(w, http.StatusOK, map[string]string{"api": API, "version": s.Version})
	case "GET /v1/printers":
		s.printers(w, r)
	case "POST /v1/printer":
		s.choose(w, r)
	case "GET /v1/status":
		s.status(w)
	case "POST /v1/print":
		s.printJob(w, r)
	default:
		fail(w, http.StatusNotFound, "not_found")
	}
}

// trust keeps the first HTTPS origin and accepts only that one afterwards.
func (s *Server) trust(origin string) (bool, error) {
	u, err := url.Parse(origin)
	if err != nil || u.Scheme != "https" || u.Host == "" || u.Path != "" || u.User != nil || u.RawQuery != "" {
		return false, nil
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.cfg.Origin != "" {
		return s.cfg.Origin == origin, nil
	}
	next := s.cfg
	next.Origin = origin
	if err := config.Save(s.ConfigPath, next); err != nil {
		return false, err
	}
	s.cfg = next
	return true, nil
}

func (s *Server) control(w http.ResponseWriter, r *http.Request) {
	token := r.Header.Get("X-WaitCast-Control")
	if r.Method != http.MethodPost || r.Header.Get("Origin") != "" || s.ControlToken == "" ||
		subtle.ConstantTimeCompare([]byte(token), []byte(s.ControlToken)) != 1 {
		fail(w, http.StatusForbidden, "control")
		return
	}
	w.WriteHeader(http.StatusNoContent)
	if s.Stop != nil {
		go s.Stop()
	}
}

func (s *Server) printers(w http.ResponseWriter, r *http.Request) {
	list, err := s.Backend.List()
	if err != nil {
		fail(w, http.StatusBadGateway, "list_failed")
		return
	}
	reply(w, http.StatusOK, map[string]any{
		"printers": printers.Offer(list, r.URL.Query().Get("all") == "1"),
		"selected": s.Config().Printer,
	})
}

func (s *Server) choose(w http.ResponseWriter, r *http.Request) {
	var body struct {
		Name string `json:"name"`
	}
	if err := json.NewDecoder(io.LimitReader(r.Body, 4096)).Decode(&body); err != nil || body.Name == "" {
		fail(w, http.StatusBadRequest, "name")
		return
	}
	list, err := s.Backend.List()
	if err != nil {
		fail(w, http.StatusBadGateway, "list_failed")
		return
	}
	// Any printer the computer has, not only the offered ones: "Show all
	// printers" is the way out for a port the filter does not know.
	p, ok := printers.Find(list, body.Name)
	if !ok {
		fail(w, http.StatusNotFound, "unknown_printer")
		return
	}
	s.mu.Lock()
	next := s.cfg
	next.Printer = p.Name
	err = config.Save(s.ConfigPath, next)
	if err == nil {
		s.cfg = next
	}
	s.mu.Unlock()
	if err != nil {
		fail(w, http.StatusInternalServerError, "config")
		return
	}
	reply(w, http.StatusOK, p)
}

func (s *Server) status(w http.ResponseWriter) {
	name := s.Config().Printer
	out := map[string]any{"printer": name, "connected": nil, "paper": escpos.PaperUnknown}
	if name != "" {
		st, err := s.Backend.Status(name)
		if err != nil {
			off := false
			out["connected"] = &off
		} else {
			out["connected"] = st.Connected
			out["paper"] = st.Paper
		}
	}
	reply(w, http.StatusOK, out)
}

func (s *Server) printJob(w http.ResponseWriter, r *http.Request) {
	name := s.Config().Printer
	if name == "" {
		fail(w, http.StatusConflict, "no_printer")
		return
	}
	data, err := io.ReadAll(http.MaxBytesReader(w, r.Body, MaxJob))
	var tooLarge *http.MaxBytesError
	switch {
	case errors.As(err, &tooLarge):
		fail(w, http.StatusRequestEntityTooLarge, "too_large")
		return
	case err != nil:
		fail(w, http.StatusBadRequest, "body")
		return
	case len(data) == 0:
		fail(w, http.StatusBadRequest, "empty")
		return
	}
	// One job at a time, so two tickets never interleave on the paper.
	s.print.Lock()
	err = s.Backend.Print(name, data)
	s.print.Unlock()
	if err != nil {
		reply(w, http.StatusBadGateway, map[string]string{"error": "print_failed", "detail": err.Error()})
		return
	}
	reply(w, http.StatusOK, map[string]any{"printed": len(data)})
}

func reply(w http.ResponseWriter, code int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(body)
}

func fail(w http.ResponseWriter, code int, reason string) {
	reply(w, code, map[string]string{"error": reason})
}
