package main

import (
	"bytes"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestVersion(t *testing.T) {
	out := &bytes.Buffer{}
	version = "1.2.3"
	if code := run("version", out, out); code != 0 {
		t.Fatalf("exit %d", code)
	}
	if out.String() != "waitcast-bridge 1.2.3 (API v1)\n" {
		t.Fatalf("version printed %q", out.String())
	}
}

func TestUsage(t *testing.T) {
	out := &bytes.Buffer{}
	if code := run(commandOf(nil, "linux"), out, out); code != 2 || !strings.Contains(out.String(), "Usage:") {
		t.Fatalf("no command: %d %q", code, out.String())
	}
	out.Reset()
	if code := run("help", out, out); code != 0 || !strings.Contains(out.String(), "install") {
		t.Fatalf("help: %d %q", code, out.String())
	}
}

func TestUnknownCommand(t *testing.T) {
	if code := run("frobnicate", &bytes.Buffer{}, &bytes.Buffer{}); code != 2 {
		t.Fatalf("exit %d", code)
	}
}

func TestStatusReadsThePaths(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	t.Setenv("XDG_CONFIG_HOME", "")
	out := &bytes.Buffer{}
	if code := run("status", out, out); code != 0 {
		t.Fatalf("exit %d", code)
	}
	if !strings.Contains(out.String(), "Site: (none yet)") {
		t.Fatalf("status printed %q", out.String())
	}
}

func TestPathsFailure(t *testing.T) {
	t.Setenv("HOME", "")
	t.Setenv("XDG_CONFIG_HOME", "")
	if code := run("status", &bytes.Buffer{}, &bytes.Buffer{}); code != 1 {
		t.Fatalf("exit %d", code)
	}
}

func TestADoubleClickOnWindowsInstalls(t *testing.T) {
	if commandOf(nil, "windows") != "install" || commandOf(nil, "linux") != "" || commandOf([]string{"run"}, "windows") != "run" {
		t.Fatal("commandOf")
	}
}

func TestStatusOfABrokenConfiguration(t *testing.T) {
	home := t.TempDir()
	t.Setenv("HOME", home)
	t.Setenv("XDG_CONFIG_HOME", "")
	dir := filepath.Join(home, ".config", "waitcast-bridge")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "config.json"), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	errOut := &bytes.Buffer{}
	if code := run("status", &bytes.Buffer{}, errOut); code != 1 || errOut.Len() == 0 {
		t.Fatalf("exit %d, %q", code, errOut.String())
	}
}
