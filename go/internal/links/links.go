// Package links writes the addresses of the board.
package links

import (
	"context"
	"crypto/sha1"
	"encoding/hex"
	"fmt"
	"net/url"

	"go.laravel.com/config"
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

// ReportOnBoard is where developers work on the report.
func ReportOnBoard(ctx context.Context, id int64) (string, error) {
	return urls.Route(ctx, Name+".board.page", "report", id)
}

func File(ctx context.Context, id int64) (string, error) {
	return urls.Route(ctx, Name+".attachments.show", "attachment", id)
}

// Agents is where the agents of developers connect.
func Agents(ctx context.Context) (string, error) {
	return secured(ctx, Name+".mcp")
}

// AfterImage is where an agent uploads the image for a prepared reply.
func AfterImage(ctx context.Context, replyID int64, token string) (string, error) {
	link, err := secured(ctx, Name+".mcp.fix-image", "reply", replyID)

	return link + "?" + url.Values{"token": {token}}.Encode(), err
}

// secured is for an address that is used with a secret. A proxy may end TLS without telling the app, whose own
// address says it all the same.
func secured(ctx context.Context, route string, params ...any) (string, error) {
	link, err := urls.Route(ctx, route, params...)
	if err != nil {
		return "", err
	}
	address, err := url.Parse(link)
	if err != nil {
		return "", fmt.Errorf("links: %w", err)
	}
	app, err := url.Parse(config.From(ctx).App.URL)
	if err != nil {
		return "", fmt.Errorf("links: %w", err)
	}
	if address.Scheme == "http" && app.Scheme == "https" && address.Hostname() == app.Hostname() {
		address.Scheme, address.Host = app.Scheme, app.Host
	}

	return address.String(), nil
}

// PreparedImage is another address for another file, so that no browser shows the image before from its cache.
func PreparedImage(ctx context.Context, reply int64, path string) (string, error) {
	version := sha1.Sum([]byte(path))

	return urls.Route(ctx, Name+".prepared-replies.image", "prepared_reply", reply, "v", hex.EncodeToString(version[:])[:12])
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
