---
paths:
  - "bridge/**"
  - "bin/build-bridge.sh"
---

# The local bridge

- **The bridge is `bridge/`, Go with the standard library only** (#605): no module dependency, so nothing outside the repository reaches a program that listens on the computer. Its API is `bridge/README.md`; a route `v1` has only gains fields, and the plugin asks for `server.API`, never for a release, so a WaitCast release that changed nothing in the bridge never reports it out of date.
- **Trust is the first HTTPS origin, kept in `config.json`** (`server.trust()`); `install` forgets it. Never add a token, a pairing step or a prompt: the origin is the decision of #605. `Host` is checked on every request, against DNS rebinding.
- **The OS sits behind two interfaces**: `server.Backend` (list, print, status) and `app.Platform` (register, launch, tell, remove). The steps of each command live in `internal/app` and are tested on Linux with a fake platform; `internal/system/windows.go` is only calls into the spooler, the registry, a message box and the console, vetted with `GOOS=windows go vet` and not measured.
- **Linux writes only to `/dev/usb/lp*`** (`Linux.isDevice()`), whatever `config.json` says, and reads the paper sensor without blocking (`probe()`).
- **CI is the `Bridge (Go)` job in `tests.yml`**: gofmt, vet for both systems, `go test -race`, the floor `BRIDGE_COVERAGE_FLOOR` and `bin/build-bridge.sh`. `release.yml` builds the tag's own `bridge/` with that script and attaches the two programs and their `.sha256`; a tag from before the bridge carries the zip alone.
