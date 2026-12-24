package files

import (
	"context"
	"errors"
	"fmt"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/storage"
)

var ErrNoDisk = errors.New("the app has no such disk")

// removalTime is what a file gets of its own, as the request may have no time left.
const removalTime = 30 * time.Second

// Remove deletes a file that no row needs any more. The change that led here is saved, so a failure is only
// reported, and the end of the request stops nothing.
func Remove(ctx context.Context, disk, path string) {
	removing, cancel := context.WithTimeout(context.WithoutCancel(ctx), removalTime)
	defer cancel()
	if err := remove(removing, disk, path); err != nil {
		laravel.Report(ctx, fmt.Errorf("files: removing %s from the disk %s: %w", path, disk, err))
	}
}

func remove(ctx context.Context, disk, path string) error {
	if _, ok := config.From(ctx).Filesystems.Disks[disk]; !ok {
		return ErrNoDisk
	}

	return storage.From(ctx).Disk(disk).Delete(ctx, path)
}
