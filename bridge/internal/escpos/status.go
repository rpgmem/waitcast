// Package escpos reads a receipt printer's answer to DLE EOT 4, the
// real-time request for the paper roll sensor.
package escpos

// PaperRequest is DLE EOT 4: transmit the roll paper sensor status.
var PaperRequest = []byte{0x10, 0x04, 0x04}

// Paper states the bridge reports.
const (
	PaperOK      = "ok"
	PaperNearEnd = "near_end"
	PaperOut     = "out"
	PaperUnknown = "unknown"
)

// Paper reads the status byte. Bits 5 and 6 say the paper ran out, bits 2
// and 3 that it is near its end; bits 1 and 4 are always set and bit 7 is
// always clear, so a byte without that frame is not an answer to the request.
func Paper(b byte) string {
	if b&0x93 != 0x12 {
		return PaperUnknown
	}
	if b&0x60 != 0 {
		return PaperOut
	}
	if b&0x0C != 0 {
		return PaperNearEnd
	}
	return PaperOK
}
