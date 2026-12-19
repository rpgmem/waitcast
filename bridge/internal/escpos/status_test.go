package escpos

import "testing"

func TestPaper(t *testing.T) {
	cases := map[byte]string{
		0x12: PaperOK,
		0x1E: PaperNearEnd, // bits 2 and 3
		0x16: PaperNearEnd, // bit 2 alone
		0x72: PaperOut,     // bits 5 and 6
		0x7E: PaperOut,     // out wins over near the end
		0x32: PaperOut,     // bit 5 alone
		0x00: PaperUnknown, // no fixed bits
		0x92: PaperUnknown, // bit 7 set
		0x10: PaperUnknown, // bit 1 clear
	}
	for b, want := range cases {
		if got := Paper(b); got != want {
			t.Errorf("Paper(%#x) = %s, want %s", b, got, want)
		}
	}
}

func TestPaperRequestIsDleEot4(t *testing.T) {
	if string(PaperRequest) != "\x10\x04\x04" {
		t.Fatalf("PaperRequest = %x", PaperRequest)
	}
}
