package printers

import (
	"reflect"
	"testing"
)

func TestWindowsPortKind(t *testing.T) {
	cases := map[string]string{
		"USB001":              KindUSB,
		"usb002":              KindUSB,
		"TMUSB001":            KindUSB,
		"ESDPRT001":           KindUSB,
		"LPT1:":               KindParallel,
		"COM3:":               KindSerial,
		"IP_192.168.0.20":     KindNetwork,
		"192.168.0.20":        KindNetwork,
		"WSD-1234-abcd":       KindNetwork,
		"PORTPROMPT:":         KindVirtual,
		"FILE:":               KindVirtual,
		"nul:":                KindVirtual,
		"SHRFAX:":             KindVirtual,
		"XPSPort:":            KindVirtual,
		"Microsoft.PDF":       KindVirtual,
		"OneNote Port":        KindVirtual,
		"":                    KindVirtual,
		"\\\\server\\printer": KindOther,
	}
	for port, want := range cases {
		if got := WindowsPortKind(port); got != want {
			t.Errorf("WindowsPortKind(%q) = %s, want %s", port, got, want)
		}
	}
}

func TestCupsPortKind(t *testing.T) {
	cases := map[string]string{
		"usb://EPSON/TM-T20X?serial=1": KindUSB,
		"parallel:/dev/lp0":            KindParallel,
		"serial:/dev/ttyS0":            KindSerial,
		"socket://192.168.0.20:9100":   KindNetwork,
		"cups-pdf:/":                   KindVirtual,
		"file:///tmp/out":              KindVirtual,
		"ipp://printer.local/ipp":      KindOther,
		"dnssd://Office._ipp._tcp/":    KindOther,
	}
	for uri, want := range cases {
		if got := CupsPortKind(uri); got != want {
			t.Errorf("CupsPortKind(%q) = %s, want %s", uri, got, want)
		}
	}
}

func TestReceiptByNameOrDriver(t *testing.T) {
	receipt := []Printer{
		New("EPSON TM-T20X Receipt", KindUSB, ""),
		New("Caixa", KindUSB, "EPSON TM-T20X"),
		New("POS-80", KindUSB, ""),
		New("Balcão", KindUSB, "Generic / Text Only"),
		New("Elgin i9", KindUSB, "Thermal Printer"),
	}
	for _, p := range receipt {
		if !p.Receipt {
			t.Errorf("%+v is not seen as a receipt printer", p)
		}
	}
	plain := []Printer{
		New("HP LaserJet", KindNetwork, "HP Universal PostScript"),
		New("Office", KindUSB, "Brother HL-L2350DW"),
		New("Atm-01", KindUSB, ""),
	}
	for _, p := range plain {
		if p.Receipt {
			t.Errorf("%+v is seen as a receipt printer", p)
		}
	}
}

func TestPhysicalByKind(t *testing.T) {
	for _, kind := range []string{KindUSB, KindParallel, KindSerial, KindNetwork} {
		if !New("x", kind, "").Physical {
			t.Errorf("%s is not physical", kind)
		}
	}
	for _, kind := range []string{KindVirtual, KindOther} {
		if New("x", kind, "").Physical {
			t.Errorf("%s is physical", kind)
		}
	}
}

func TestParseLpstat(t *testing.T) {
	out := "device for TM_T20X: usb://EPSON/TM-T20X?serial=1\n" +
		"device for PDF: cups-pdf:/\n" +
		"garbage line\n" +
		"device for : usb://nameless\n" +
		"device for Broken\n" +
		"  device for Office: ipp://office.local/ipp\n"
	want := []Printer{
		New("TM_T20X", KindUSB, ""),
		New("PDF", KindVirtual, ""),
		New("Office", KindOther, ""),
	}
	if got := ParseLpstat(out); !reflect.DeepEqual(got, want) {
		t.Fatalf("ParseLpstat = %+v, want %+v", got, want)
	}
}

func TestOfferFiltersAndSorts(t *testing.T) {
	list := []Printer{
		New("Microsoft Print to PDF", KindVirtual, ""),
		New("zebra office", KindUSB, ""),
		New("Office", KindOther, ""),
		New("EPSON TM-T20X", KindUSB, ""),
		New("Brother", KindNetwork, ""),
		New("Receipt fax", KindVirtual, ""),
	}
	names := func(ps []Printer) []string {
		var n []string
		for _, p := range ps {
			n = append(n, p.Name)
		}
		return n
	}
	if got, want := names(Offer(list, false)), []string{"EPSON TM-T20X", "Brother", "zebra office"}; !reflect.DeepEqual(got, want) {
		t.Errorf("Offer(false) = %v, want %v", got, want)
	}
	want := []string{"EPSON TM-T20X", "Receipt fax", "Brother", "zebra office", "Microsoft Print to PDF", "Office"}
	if got := names(Offer(list, true)); !reflect.DeepEqual(got, want) {
		t.Errorf("Offer(true) = %v, want %v", got, want)
	}
}

func TestFind(t *testing.T) {
	list := []Printer{New("A", KindUSB, ""), New("B", KindUSB, "")}
	if p, ok := Find(list, "B"); !ok || p.Name != "B" {
		t.Errorf("Find(B) = %+v, %v", p, ok)
	}
	if _, ok := Find(list, "C"); ok {
		t.Error("Find(C) found something")
	}
}
