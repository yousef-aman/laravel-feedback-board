package imagemeta

import (
	"bytes"
	"encoding/binary"
)

const (
	startOfScan = 0xDA
	endOfImage  = 0xD9
	app0        = 0xE0
	app1        = 0xE1
	app2        = 0xE2
	app14       = 0xEE
	app15       = 0xEF
	comment     = 0xFE
)

// stripJPEG returns nil when there is no picture.
func stripJPEG(image []byte) []byte {
	body := make([]byte, 0, len(image))
	var jfif []byte
	orientation := upright
	scanned, ended := false, false

	rest := image[2:]
	for {
		marker, after, ok := nextMarker(rest)
		if !ok {
			break
		}
		// What follows the end is not this picture: the video of a motion photo, or a second image.
		if marker == endOfImage {
			ended = true
			break
		}
		segment, ok := nextSegment(after)
		if !ok {
			break
		}
		rest = after[len(segment):]
		payload := segment[2:]

		switch {
		case marker == app0:
			if bytes.HasPrefix(payload, []byte("JFIF\x00")) && len(payload) >= 14 {
				jfif = withoutThumbnail(payload)
			}
		case marker == app1 && bytes.HasPrefix(payload, []byte(exifHeader)):
			if orientation == upright {
				orientation = readOrientation(payload[len(exifHeader):])
			}
		case keepsSegment(marker, payload):
			body = append(append(body, 0xFF, marker), segment...)
		}
		if marker == startOfScan {
			scanned = true
			length := scanLength(rest)
			body = append(body, rest[:length]...)
			rest = rest[length:]
		}
	}
	if !scanned {
		return nil
	}
	if ended {
		body = append(body, 0xFF, endOfImage)
	}

	return bytes.Join([][]byte{{0xFF, 0xD8}, jfif, orientationSegment(orientation), body}, nil)
}

// nextMarker skips 0xFF bytes, as any number of them may come before a marker.
func nextMarker(data []byte) (marker byte, after []byte, ok bool) {
	at := 0
	for at < len(data) && data[at] == 0xFF {
		at++
	}
	if at == 0 || at == len(data) {
		return 0, nil, false
	}

	return data[at], data[at+1:], true
}

// nextSegment keeps the two bytes of the length, which counts them too.
func nextSegment(data []byte) ([]byte, bool) {
	if len(data) < 2 {
		return nil, false
	}
	size := int(binary.BigEndian.Uint16(data))
	if size < 2 || size > len(data) {
		return nil, false
	}

	return data[:size], true
}

func keepsSegment(marker byte, payload []byte) bool {
	switch {
	case marker == app2:
		return bytes.HasPrefix(payload, []byte("ICC_PROFILE\x00"))
	case marker == app14:
		// It says how the colours are stored, and they come out wrong without it.
		return bytes.HasPrefix(payload, []byte("Adobe"))
	case marker >= app0 && marker <= app15:
		return false
	default:
		return marker != comment
	}
}

func withoutThumbnail(jfif []byte) []byte {
	segment := []byte{0xFF, app0, 0, 16}

	return append(append(segment, jfif[:12]...), 0, 0)
}

// scanLength goes on until a marker that is not a part of the scan.
func scanLength(data []byte) int {
	for i := 0; i+1 < len(data); i++ {
		if data[i] != 0xFF {
			continue
		}
		next := data[i+1]
		if restart := next >= 0xD0 && next <= 0xD7; next != 0x00 && next != 0xFF && !restart {
			return i
		}
	}

	return len(data)
}
