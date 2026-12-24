package files_test

import (
	"slices"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestMegabytes(t *testing.T) {
	for kilobytes, want := range map[int]string{10240: "10", 1536: "1.5", 1024: "1", 512: "0.5", 5000: "4.9", 100: "0.1"} {
		if got := (files.Policy{MaxKB: kilobytes}).Megabytes(); got != want {
			t.Errorf("%d KB are %s MB, want %s", kilobytes, got, want)
		}
	}
}

func TestBodyLimitLeavesRoomForTheForm(t *testing.T) {
	const megabyte = 1 << 20
	for megabytes, want := range map[int]int64{1: 16 * megabyte, 10: 16 * megabyte, 50: 51 * megabyte} {
		if got := (files.Policy{MaxKB: megabytes * 1024}).BodyLimit(); got != want {
			t.Errorf("a file of %d MB may come in %d bytes, want %d", megabytes, got, want)
		}
	}
}

func TestImages(t *testing.T) {
	policy := files.Policy{MaxFiles: 3, MaxKB: 5, Extensions: []string{"pdf", "webp", "svg", "jpg"}}

	images := policy.Images()
	if !slices.Equal(images.Extensions, []string{"jpg", "webp"}) || images.MaxFiles != 3 || images.MaxKB != 5 {
		t.Errorf("got %+v", images)
	}
	if len(policy.Extensions) != 4 {
		t.Errorf("the policy itself changed to %+v", policy)
	}
}

func TestAnImageIsKnownByItsNameAndItsContent(t *testing.T) {
	for _, test := range []struct {
		name  string
		mime  *string
		image bool
	}{
		{"a.png", new("image/png"), true},
		{"A.JPG", new("IMAGE/JPEG"), true},
		{"a.jpeg", new("image/jpeg"), true},
		{"a.png", new("image/jpeg"), false},
		{"a.png", new("text/html"), false},
		{"a.svg", new("image/svg+xml"), false},
		{"a.pdf", new("application/pdf"), false},
		{"a", new("image/png"), false},
		{"a.png", nil, false},
	} {
		if got := files.IsImage(models.Attachment{OriginalName: test.name, MIME: test.mime}); got != test.image {
			t.Errorf("%s with the type %v: got %t, want %t", test.name, test.mime, got, test.image)
		}
	}
}
