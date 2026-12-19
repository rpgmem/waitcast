// Package config keeps what the bridge learns by use: the origin it trusts
// and the printer chosen on the issuer. Nothing in it is ever asked of the
// person at the computer.
package config

import (
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
)

// Config is the content of config.json.
type Config struct {
	// Origin is the one HTTPS origin the bridge answers, kept from the first
	// page that reached it. Empty until then.
	Origin string `json:"origin"`
	// Printer is the queue or device the issuer chose. Empty until then.
	Printer string `json:"printer"`
}

// Load reads the file at path. A missing file is an empty configuration,
// because a bridge that has never been used has nothing to remember.
func Load(path string) (Config, error) {
	var c Config
	raw, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return c, nil
	}
	if err != nil {
		return c, err
	}
	if err := json.Unmarshal(raw, &c); err != nil {
		return Config{}, err
	}
	return c, nil
}

// Save writes the configuration through a temporary file and a rename, so a
// crash mid-write never leaves half a file that would forget the origin.
func Save(path string, c Config) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	raw, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, append(raw, '\n'), 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}
