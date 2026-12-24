package files

import (
	"context"
	"errors"
	"fmt"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/storage"
)

var ErrNoDisk = errors.New("the app has no such disk")

// Remove deletes a file that no row needs any more. A failure is reported, as the change that led here is saved.
func Remove(ctx context.Context, disk, path string) {
	if err := remove(ctx, disk, path); err != nil {
		laravel.Report(ctx, fmt.Errorf("files: removing %s from the disk %s: %w", path, disk, err))
	}
}

func remove(ctx context.Context, disk, path string) error {
	if _, ok := config.From(ctx).Filesystems.Disks[disk]; !ok {
		return ErrNoDisk
	}

	return storage.From(ctx).Disk(disk).Delete(ctx, path)
}
