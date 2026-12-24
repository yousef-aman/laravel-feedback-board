package imagemeta

import (
	"encoding/binary"
	"slices"
)

const (
	webpHeader = 12
	// webpMetadata are the flags that announce EXIF and XMP.
	webpMetadata = 0x0C
)

var webpChunks = []string{"VP8 ", "VP8L", "VP8X", "ANIM", "ANMF", "ALPH", "ICCP"}

// stripWebP returns nil for a file that ends too early.
func stripWebP(image []byte) []byte {
	end := min(int64(len(image)), 8+int64(binary.LittleEndian.Uint32(image[4:])))
	clean := append(make([]byte, 0, len(image)+1), image[:webpHeader]...)
	rest := image[webpHeader:max(end, webpHeader)]
	for len(rest) >= 8 {
		name := string(rest[:4])
		size := int64(binary.LittleEndian.Uint32(rest[4:]))
		if 8+size > int64(len(rest)) {
			return nil
		}
		padding := size % 2
		if slices.Contains(webpChunks, name) {
			start := len(clean)
			clean = append(clean, rest[:8+size]...)
			clean = append(clean, make([]byte, padding)...)
			if name == "VP8X" && size > 0 {
				clean[start+8] &^= webpMetadata
			}
		}
		rest = rest[min(8+size+padding, int64(len(rest))):]
	}
	if len(clean) == webpHeader {
		return nil
	}
	binary.LittleEndian.PutUint32(clean[4:], uint32(len(clean)-8))

	return clean
}
