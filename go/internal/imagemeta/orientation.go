package imagemeta

import "encoding/binary"

const (
	exifHeader = "Exif\x00\x00"

	upright        uint16 = 1
	orientationTag        = 0x0112
	entryLength           = 12
)

// readOrientation looks only in the first directory, which is about the picture itself.
func readOrientation(tiff []byte) uint16 {
	if len(tiff) < 8 {
		return upright
	}
	var order binary.ByteOrder
	switch string(tiff[:2]) {
	case "MM":
		order = binary.BigEndian
	case "II":
		order = binary.LittleEndian
	default:
		return upright
	}

	start := int64(order.Uint32(tiff[4:]))
	if start+2 > int64(len(tiff)) {
		return upright
	}
	entries := tiff[start+2:]
	for range order.Uint16(tiff[start:]) {
		if len(entries) < entryLength {
			break
		}
		if order.Uint16(entries) == orientationTag {
			if value := order.Uint16(entries[8:]); value >= 1 && value <= 8 {
				return value
			}
			break
		}
		entries = entries[entryLength:]
	}

	return upright
}

// orientationSegment holds the orientation alone, so that a phone's photo still shows upright.
func orientationSegment(orientation uint16) []byte {
	if orientation == upright {
		return nil
	}
	segment := []byte("\xFF\xE1\x00\x22" + exifHeader + "MM\x00\x2A\x00\x00\x00\x08" + "\x00\x01" + "\x01\x12\x00\x03\x00\x00\x00\x01")
	segment = binary.BigEndian.AppendUint16(segment, orientation)

	return append(segment, 0, 0, 0, 0, 0, 0)
}
