package imagemeta_test

import (
	"bytes"
	"encoding/base64"
	"encoding/binary"
	"hash/crc32"
	"image"
	"image/color"
	"image/draw"
	"image/jpeg"
	"image/png"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/imagemeta"
)

const secret = "GPS 24.7136N 46.6753E"

func picture() image.Image {
	picture := image.NewRGBA(image.Rect(0, 0, 40, 24))
	draw.Draw(picture, picture.Bounds(), image.White, image.Point{}, draw.Src)
	draw.Draw(picture, image.Rect(5, 5, 30, 18), image.NewUniform(color.RGBA{200, 30, 90, 255}), image.Point{}, draw.Src)

	return picture
}

func plainJPEG(t testing.TB) []byte {
	t.Helper()
	var file bytes.Buffer
	if err := jpeg.Encode(&file, picture(), nil); err != nil {
		t.Fatal(err)
	}

	return file.Bytes()
}

func plainPNG(t testing.TB) []byte {
	t.Helper()
	var file bytes.Buffer
	if err := png.Encode(&file, picture()); err != nil {
		t.Fatal(err)
	}

	return file.Bytes()
}

// tinyWebP is the only chunk of a picture with one pixel.
func tinyWebP(t testing.TB) string {
	t.Helper()
	file, err := base64.StdEncoding.DecodeString("UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA")
	if err != nil {
		t.Fatal(err)
	}

	return string(file[12:])
}

func segment(marker byte, payload string) string {
	size := binary.BigEndian.AppendUint16([]byte{0xFF, marker}, uint16(len(payload)+2))

	return string(size) + payload
}

// withSegments puts segments where a camera does, before everything else.
func withSegments(jpeg []byte, segments ...string) []byte {
	return []byte("\xFF\xD8" + strings.Join(segments, "") + string(jpeg[2:]))
}

// exif is an orientation, then free bytes that stand for the location.
func exif(order binary.AppendByteOrder, orientation uint16) string {
	data := []byte("Exif\x00\x00MM")
	if order == binary.LittleEndian {
		data = []byte("Exif\x00\x00II")
	}
	data = order.AppendUint16(data, 42)
	data = order.AppendUint32(data, 8)
	data = order.AppendUint16(data, 1)
	data = order.AppendUint16(data, 0x0112)
	data = order.AppendUint16(data, 3)
	data = order.AppendUint32(data, 1)
	data = order.AppendUint16(data, orientation)
	data = append(data, 0, 0, 0, 0, 0, 0)

	return string(data) + secret
}

func pngChunk(name, data string) string {
	chunk := binary.BigEndian.AppendUint32(nil, uint32(len(data)))
	chunk = append(append(chunk, name...), data...)

	return string(binary.BigEndian.AppendUint32(chunk, crc32.ChecksumIEEE([]byte(name+data))))
}

func webpChunk(name, data string) string {
	chunk := binary.LittleEndian.AppendUint32([]byte(name), uint32(len(data)))
	chunk = append(chunk, data...)

	return string(chunk) + strings.Repeat("\x00", len(data)%2)
}

func webp(chunks ...string) []byte {
	return []byte("RIFF" + webpChunk("", "WEBP"+strings.Join(chunks, "")))
}

func pixels(t *testing.T, file []byte) []byte {
	t.Helper()
	decoded, _, err := image.Decode(bytes.NewReader(file))
	if err != nil {
		t.Fatalf("the picture can't be read: %v", err)
	}
	flat := image.NewRGBA(decoded.Bounds())
	draw.Draw(flat, flat.Bounds(), decoded, decoded.Bounds().Min, draw.Src)

	return flat.Pix
}

func assertWithout(t *testing.T, file []byte, texts ...string) {
	t.Helper()
	for _, text := range texts {
		if bytes.Contains(file, []byte(text)) {
			t.Errorf("the image still holds %q", text)
		}
	}
}

func TestJPEGWithoutMetadata(t *testing.T) {
	progressive, err := os.ReadFile("testdata/progressive.jpg")
	if err != nil {
		t.Fatal(err)
	}

	for name, plain := range map[string][]byte{"baseline": plainJPEG(t), "progressive": progressive} {
		t.Run(name, func(t *testing.T) {
			clean := imagemeta.Strip(withSegments(plain,
				segment(0xE1, exif(binary.BigEndian, 1)),
				segment(0xE1, "http://ns.adobe.com/xap/1.0/\x00<x>"+secret+"</x>"),
				segment(0xE2, "MPF\x00"+secret),
				segment(0xED, "Photoshop 3.0\x00"+secret),
				segment(0xFE, secret),
			))

			assertWithout(t, clean, "GPS", "Exif")
			if !bytes.Equal(pixels(t, clean), pixels(t, plain)) {
				t.Error("the picture changed")
			}
		})
	}
}

func TestAJPEGStaysUpright(t *testing.T) {
	const turned = "\xFF\xE1\x00\x22Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00"

	for name, order := range map[string]binary.AppendByteOrder{"MM": binary.BigEndian, "II": binary.LittleEndian} {
		clean := imagemeta.Strip(withSegments(plainJPEG(t), segment(0xE1, exif(order, 6))))

		assertWithout(t, clean, "GPS")
		if !bytes.HasPrefix(clean, []byte("\xFF\xD8"+turned)) || bytes.Count(clean, []byte("Exif")) != 1 {
			t.Errorf("%s: the image doesn't start with its orientation alone: %q", name, clean[:60])
		}
	}
}

func TestAJPEGEndsWithItsPicture(t *testing.T) {
	plain := plainJPEG(t)

	// A motion photo has its video after the picture.
	if clean := imagemeta.Strip([]byte(string(plain) + "ftypmp42" + secret)); !bytes.Equal(clean, plain) {
		t.Errorf("the image has %d bytes, want %d", len(clean), len(plain))
	}
}

func TestAJPEGKeepsItsColours(t *testing.T) {
	profile := segment(0xE2, "ICC_PROFILE\x00\x01\x01profile")
	adobe := segment(0xEE, "Adobe\x00\x64\x00\x00\x00\x00\x01")
	thumbnail := segment(0xE0, "JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x01\x02TTTTTT")
	const jfif = "\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"

	clean := imagemeta.Strip(withSegments(plainJPEG(t), thumbnail, profile, adobe))

	if want := withSegments(plainJPEG(t), jfif, profile, adobe); !bytes.Equal(clean, want) {
		t.Errorf("got %q, want %q", clean[:90], want[:90])
	}
}

func TestPNGWithoutMetadata(t *testing.T) {
	const header = 33
	plain := plainPNG(t)
	density := pngChunk("pHYs", "\x00\x00\x0B\x13\x00\x00\x0B\x13\x01")
	dirty := string(plain[:header]) +
		pngChunk("eXIf", exif(binary.BigEndian, 6)[6:]) +
		pngChunk("tEXt", "Comment\x00"+secret) +
		pngChunk("iTXt", "XML:com.adobe.xmp\x00\x00\x00\x00\x00"+secret) +
		pngChunk("tIME", "\x07\xEA\x0C\x18\x00\x00\x00") +
		density + string(plain[header:]) + secret

	clean := imagemeta.Strip([]byte(dirty))

	if want := string(plain[:header]) + density + string(plain[header:]); string(clean) != want {
		t.Errorf("got %q, want %q", clean, want)
	}
	if !bytes.Equal(pixels(t, clean), pixels(t, plain)) {
		t.Error("the picture changed")
	}
}

func TestWebPWithoutMetadata(t *testing.T) {
	const size = "\x00\x00\x00\x00\x00\x00"
	picture := tinyWebP(t)
	profile := webpChunk("ICCP", "odd")

	clean := imagemeta.Strip(append(webp(
		webpChunk("VP8X", "\x2C\x00\x00\x00"+size), profile, picture, webpChunk("EXIF", secret), webpChunk("XMP ", secret),
	), secret...))

	if want := webp(webpChunk("VP8X", "\x20\x00\x00\x00"+size), profile, picture); !bytes.Equal(clean, want) {
		t.Errorf("got %q, want %q", clean, want)
	}
}

func TestWhatIsNoImageStaysAsItIs(t *testing.T) {
	for name, file := range map[string]string{
		"nothing":                "",
		"a text":                 "hello",
		"a GIF":                  "GIF89a\x01\x00\x01\x00\x00\x00\x00;",
		"a cut JPEG header":      "\xFF\xD8\xFF\xE1\x40\x00Exif",
		"a JPEG without picture": "\xFF\xD8\xFF\xD9",
		"a cut PNG":              "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR",
		"a cut WebP":             "RIFF\x10\x00\x00\x00WEBPVP8 \xFF\x00\x00\x00ab",
		"a WebP without picture": "RIFF\x04\x00\x00\x00WEBP",
	} {
		if clean := imagemeta.Strip([]byte(file)); string(clean) != file {
			t.Errorf("%s became %q", name, clean)
		}
	}
}

func TestAJPEGFullOfMarkersIsReadOnce(t *testing.T) {
	plain := plainJPEG(t)
	scan := bytes.Index(plain, []byte("\xFF\xDA"))
	file := append(bytes.Clone(plain[:scan+14]), bytes.Repeat([]byte{0xFF}, 4_000_000)...)

	start := time.Now()
	imagemeta.Strip(file)
	if took := time.Since(start); took > 2*time.Second {
		t.Errorf("it took %s", took)
	}
}

func FuzzStrip(f *testing.F) {
	f.Add(withSegments(plainJPEG(f), segment(0xE1, exif(binary.LittleEndian, 8)), segment(0xFE, secret)))
	f.Add([]byte(string(plainPNG(f)) + pngChunk("tEXt", secret)))
	f.Add(webp(webpChunk("VP8X", "\x0C\x00\x00\x00\x00\x00\x00\x00\x00\x00"), tinyWebP(f), webpChunk("EXIF", secret)))

	f.Fuzz(func(t *testing.T, file []byte) {
		clean := imagemeta.Strip(file)
		if again := imagemeta.Strip(clean); !bytes.Equal(again, clean) {
			t.Errorf("a clean image changed when it was cleaned again: %q, then %q", clean, again)
		}
	})
}
