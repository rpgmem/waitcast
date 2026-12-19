// Package printers names the printers a computer offers and decides which of
// them a receipt could come out of.
package printers

import (
	"net"
	"regexp"
	"sort"
	"strings"
)

// Port kinds. A virtual printer (PDF, XPS, fax, a file, an add-in) has no
// paper, so it is never offered unless the person asks for every printer.
const (
	KindUSB      = "usb"
	KindParallel = "parallel"
	KindSerial   = "serial"
	KindNetwork  = "network"
	KindVirtual  = "virtual"
	KindOther    = "other"
)

// Printer is one entry of GET /v1/printers.
type Printer struct {
	Name     string `json:"name"`
	PortKind string `json:"port_kind"`
	Receipt  bool   `json:"receipt"`
	Physical bool   `json:"physical"`
}

// receiptLike matches the names and drivers receipt printers carry. `pos` is
// a whole word, so PostScript does not match.
var receiptLike = regexp.MustCompile(`(?i)receipt|\btm-|\bpos\b|thermal|generic / text only`)

// New builds an entry from a name, the kind of its port and its driver.
func New(name, kind, driver string) Printer {
	return Printer{
		Name:     name,
		PortKind: kind,
		Receipt:  receiptLike.MatchString(name) || receiptLike.MatchString(driver),
		Physical: kind != KindVirtual && kind != KindOther,
	}
}

// WindowsPortKind reads the port name of a Windows print queue. Only ports
// that end at a device are physical: USB, LPT, COM, a TCP/IP port (`IP_…`
// or a bare address), WSD, and Epson's own USB and status ports.
func WindowsPortKind(port string) string {
	p := strings.ToUpper(strings.TrimSpace(port))
	switch {
	case strings.HasPrefix(p, "USB"), strings.HasPrefix(p, "TMUSB"), strings.HasPrefix(p, "ESDPRT"):
		return KindUSB
	case strings.HasPrefix(p, "LPT"):
		return KindParallel
	case strings.HasPrefix(p, "COM"):
		return KindSerial
	case strings.HasPrefix(p, "IP_"), strings.HasPrefix(p, "WSD-"), net.ParseIP(p) != nil:
		return KindNetwork
	case p == "" || strings.HasSuffix(p, ":") || strings.HasPrefix(p, "XPS") ||
		strings.Contains(p, "PDF") || strings.Contains(p, "FAX") || strings.Contains(p, "ONENOTE") ||
		strings.Contains(p, "NUL") || strings.Contains(p, "PORTPROMPT"):
		// FILE:, PORTPROMPT:, nul:, SHRFAX:, XPSPort:, OneNote and PDF ports.
		return KindVirtual
	}
	return KindOther
}

// CupsPortKind reads a CUPS device URI.
func CupsPortKind(uri string) string {
	u := strings.ToLower(strings.TrimSpace(uri))
	switch {
	case strings.HasPrefix(u, "usb:"):
		return KindUSB
	case strings.HasPrefix(u, "parallel:"):
		return KindParallel
	case strings.HasPrefix(u, "serial:"):
		return KindSerial
	case strings.HasPrefix(u, "socket:"):
		return KindNetwork
	case strings.HasPrefix(u, "cups-pdf:"), strings.HasPrefix(u, "file:"):
		return KindVirtual
	}
	// ipp, dnssd, lpd and the rest go through a driver that renders pages,
	// which a raw ESC/POS job would not survive.
	return KindOther
}

// ParseLpstat reads `lpstat -v` run in the C locale: one
// "device for NAME: URI" line per queue.
func ParseLpstat(out string) []Printer {
	var list []Printer
	for _, line := range strings.Split(out, "\n") {
		rest, ok := strings.CutPrefix(strings.TrimSpace(line), "device for ")
		if !ok {
			continue
		}
		name, uri, ok := strings.Cut(rest, ": ")
		if !ok || name == "" {
			continue
		}
		list = append(list, New(name, CupsPortKind(uri), ""))
	}
	return list
}

// Offer returns what the issuer's panel lists: the physical printers only,
// unless all is set, with receipt printers first, then physical ones, then
// by name.
func Offer(list []Printer, all bool) []Printer {
	out := make([]Printer, 0, len(list))
	for _, p := range list {
		if all || p.Physical {
			out = append(out, p)
		}
	}
	sort.SliceStable(out, func(i, j int) bool {
		a, b := out[i], out[j]
		if a.Receipt != b.Receipt {
			return a.Receipt
		}
		if a.Physical != b.Physical {
			return a.Physical
		}
		return strings.ToLower(a.Name) < strings.ToLower(b.Name)
	})
	return out
}

// Find returns the entry named name.
func Find(list []Printer, name string) (Printer, bool) {
	for _, p := range list {
		if p.Name == name {
			return p, true
		}
	}
	return Printer{}, false
}
