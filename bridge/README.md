# WaitCast Bridge

A small local program that carries a WaitCast issuer's receipt bytes from the browser to a printer the browser cannot reach (#605): a USB printer whose driver Windows owns, or a Linux printer device or CUPS queue. Go, standard library only. Its programs are release assets of their own (`waitcast-bridge-X.Y.Z-windows-amd64.exe`, `…-linux-amd64` and `waitcast-bridge-X.Y.Z.sha256`), never part of the plugin zip.

## Commands

| Command | What it does |
| --- | --- |
| `install` | Copies the program into place, forgets the trusted site, starts it at login and now, and says so. On Windows a double click does this. |
| `uninstall` | Stops it, removes it from login and deletes it with what it learned. |
| `run` | Serves the local API (what login starts). |
| `status` | Says whether it runs, its version, the site it trusts and the printer chosen. |
| `version` | Prints the version and the API. |

| | Windows | Linux |
| --- | --- | --- |
| Program | `%LOCALAPPDATA%\WaitCast Bridge\waitcast-bridge.exe` | `~/.local/share/waitcast-bridge/waitcast-bridge` |
| What it learned | `config.json` beside it | `~/.config/waitcast-bridge/config.json` |
| At login | `HKCU\…\Run` value **WaitCast Bridge** | systemd user unit `waitcast-bridge.service` |
| Says so in | a message box | the terminal |

Nothing needs an administrator. `config.json` holds `origin` and `printer`, written by use, never asked.

## Local API v1

`http://127.0.0.1:17901`, on the loopback only. A request whose `Host` is not `127.0.0.1:17901` or `localhost:17901` is refused, so a page that rebinds its own name to 127.0.0.1 gets nothing. `v1` only gains fields; a change that breaks a caller is `v2`, and the plugin asks for the API, never for a release.

**Trust by origin, set on first use.** The first plain HTTPS origin (`https://host[:port]`, no path) that reaches the bridge is kept, and every other origin is refused with `403 {"error":"origin"}` and no CORS header. A browser page cannot forge its `Origin`; a local program could, but it could print without the bridge anyway. `install` (a double click) forgets the origin, which is how a site that changed its address is let in. Clearing the browser or re-pairing the issuer needs nothing on the computer. A request with no `Origin` may only read `GET /v1/version`.

Every answer is JSON with `Cache-Control: no-store`; a refusal is `{"error": "<reason>"}`. A preflight (`OPTIONS`) answers `204` with `Access-Control-Allow-Private-Network: true`, for Chrome's private network access.

| Route | Answer |
| --- | --- |
| `GET /v1/version` | `{"api":"v1","version":"X.Y.Z"}` |
| `GET /v1/printers` | `{"printers":[{"name","port_kind","receipt","physical"}…],"selected":"<name or empty>"}`. Physical printers only, receipt-looking first; `?all=1` lists every printer (**Show all printers**). |
| `POST /v1/printer` | Body `{"name":"…"}`, any printer the computer has. Keeps it and answers its entry; `404 unknown_printer`, `400 name`. |
| `GET /v1/status` | `{"printer":"…","connected":true\|false\|null,"paper":"ok"\|"near_end"\|"out"\|"unknown"}`. `null` and `unknown` mean the port cannot tell. |
| `POST /v1/print` | The ESC/POS bytes as the body (`application/octet-stream`, at most 1 MiB), sent to the kept printer. `{"printed":<bytes>}`; `409 no_printer`, `400 empty`, `413 too_large`, `502 print_failed` with `detail`. One job at a time. |

`port_kind` is `usb`, `parallel`, `serial`, `network`, `virtual` or `other`; `physical` is false for the last two. A port is physical only on the allow list: on Windows `USB…`, `TMUSB…`, `ESDPRT…`, `LPT…`, `COM…`, `IP_…`, a bare address or `WSD-…`; in CUPS `usb:`, `parallel:`, `serial:`, `socket:`. `receipt` reads the name and the driver (`Receipt`, `TM-`, `POS`, `Thermal`, `Generic / Text Only`), and on Linux the device's IEEE 1284 id (`ESC/POS` among its command sets).

**Output.** Windows sends the bytes as one RAW document through the spooler, so the vendor driver stays installed; the state is what the driver tells the spooler (offline, out of paper). Linux writes to `/dev/usb/lp*` (and only there), asking the paper sensor with DLE EOT 4, or sends a raw job to a CUPS queue with `lp -o raw`.

`POST /control/stop`, with the token from `control.token` in `X-WaitCast-Control` and no `Origin`, is how `install` and `uninstall` stop a running copy.

## Developing

```bash
cd bridge
go test -race ./...
GOOS=windows go vet ./...
../bin/build-bridge.sh 0.0.0-dev . ../build/bridge
```
