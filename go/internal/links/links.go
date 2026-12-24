// Package links writes the addresses of the board.
package links

import (
	"context"

	"go.laravel.com/urls"
	"go.laravel.com/view"
)

// Name starts the names of the package's routes, and is the namespace of its views and assets.
const Name = "feedback-board"

func MyReports(ctx context.Context) (string, error) {
	return urls.Route(ctx, Name+".page")
}

func Report(ctx context.Context, id int64) (string, error) {
	return urls.Route(ctx, Name+".page", "report", id)
}

func File(ctx context.Context, id int64) (string, error) {
	return urls.Route(ctx, Name+".attachments.show", "attachment", id)
}

// API takes the end of a route's name, such as reports.store.
func API(ctx context.Context, route string, params ...any) (string, error) {
	return urls.Route(ctx, Name+".api.v1."+route, params...)
}

func Pinned(ctx context.Context, query, route string, params ...any) (string, error) {
	link, err := API(ctx, route, params...)
	if err != nil || query == "" {
		return link, err
	}

	return link + "?" + query, nil
}

func Asset(ctx context.Context, file string) string {
	return view.VendorAsset(ctx, Name, file)
}
