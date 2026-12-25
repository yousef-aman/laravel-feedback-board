package imagemeta

import (
	"encoding/binary"
	"slices"
)

const (
	pngSignature = "\x89PNG\r\n\x1A\n"
	// pngFrame is the length, the name and the checksum around the data of a chunk.
	pngFrame = 12
)

var pngChunks = []string{
	"tRNS", "gAMA", "cHRM", "sRGB", "iCCP", "sBIT", "cICP", "mDCV", "cLLI", "bKGD", "pHYs", "sPLT", "hIST", "acTL", "fcTL", "fdAT",
}

// stripPNG returns nil for a file that ends too early.
func stripPNG(image []byte) []byte {
	clean := append(make([]byte, 0, len(image)), pngSignature...)
	rest := image[len(pngSignature):]
	for len(rest) >= pngFrame {
		size := int64(binary.BigEndian.Uint32(rest)) + pngFrame
		if size > int64(len(rest)) {
			return nil
		}
		name := string(rest[4:8])
		// An uppercase first letter marks a chunk that the picture can't be read without.
		if needed := name[0] >= 'A' && name[0] <= 'Z'; needed || slices.Contains(pngChunks, name) {
			clean = append(clean, rest[:size]...)
		}
		if name == "IEND" {
			return clean
		}
		rest = rest[size:]
	}

	return nil
}
