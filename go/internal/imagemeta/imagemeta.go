// Package imagemeta removes what an image says beside its picture, without encoding the picture again.
package imagemeta

import (
	"bytes"
	"slices"
)

var contentTypes = []string{"image/jpeg", "image/png", "image/webp"}

func Reads(contentType string) bool {
	return slices.Contains(contentTypes, contentType)
}

// Strip removes EXIF, GPS, XMP, comments and thumbnails. A file that it can't read comes back as it is.
func Strip(image []byte) []byte {
	var clean []byte
	switch {
	case bytes.HasPrefix(image, []byte("\xFF\xD8\xFF")):
		clean = stripJPEG(image)
	case bytes.HasPrefix(image, []byte(pngSignature)):
		clean = stripPNG(image)
	case len(image) >= webpHeader && string(image[:4]) == "RIFF" && string(image[8:webpHeader]) == "WEBP":
		clean = stripWebP(image)
	}
	if clean == nil {
		return image
	}

	return clean
}
