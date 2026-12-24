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

// Remove deletes a file that no row needs any more. The change that led here is saved, so a failure is only
// reported, and the end of the request stops nothing.
func Remove(ctx context.Context, disk, path string) {
	if err := remove(context.WithoutCancel(ctx), disk, path); err != nil {
		laravel.Report(ctx, fmt.Errorf("files: removing %s from the disk %s: %w", path, disk, err))
	}
}

func remove(ctx context.Context, disk, path string) error {
	if _, ok := config.From(ctx).Filesystems.Disks[disk]; !ok {
		return ErrNoDisk
	}

	return storage.From(ctx).Disk(disk).Delete(ctx, path)
}
