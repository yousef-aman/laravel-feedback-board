// Package pagecontext says what is behind the page that a report was sent from.
package pagecontext

import (
	"fmt"
	"net/url"
	"runtime"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type Collector struct {
	Enabled    bool
	AppVersion string
	Routes     *Routes
}

// Collect leaves out what it can't work out, as that must not cost the reporter their report.
func (c Collector) Collect(r *web.Request, address, component string) *models.Context {
	if !c.Enabled {
		return nil
	}
	app := config.From(r).App

	return &models.Context{
		Version: models.ContextVersion,
		Page:    c.page(r, app.BasePath, address, component),
		App: &models.AppContext{
			Version:     c.AppVersion,
			Environment: string(app.Env),
			Stack: &models.StackContext{
				Language:         "go",
				LanguageVersion:  strings.TrimPrefix(runtime.Version(), "go"),
				Framework:        "laravel",
				FrameworkVersion: laravel.Version,
			},
		},
	}
}

func (c Collector) page(r *web.Request, basePath, address, component string) *models.PageContext {
	var page models.PageContext
	if location := parseAddress(address); location != nil {
		page.Path = location.EscapedPath()
		if route, ok := c.Routes.Find(location); ok {
			page.Route = &models.RouteContext{Name: route.Name, URI: routeURI(route)}
			page.Handler = handler(route)
		}
	}
	inertia, err := inertiaPage(basePath, component)
	if err != nil {
		r.Report(fmt.Errorf("pagecontext: looking for the Inertia page %q: %w", component, err))
	}
	page.Inertia = inertia
	if page == (models.PageContext{}) {
		return nil
	}

	return &page
}

func parseAddress(address string) *url.URL {
	location, err := url.Parse(address)
	if err != nil || location.Host == "" || (location.Scheme != "http" && location.Scheme != "https") {
		return nil
	}

	return location.JoinPath()
}

// routeURI drops the first slash, as the format of the context has none.
func routeURI(route web.Route) string {
	if route.URI == "/" {
		return "/"
	}

	return strings.TrimPrefix(route.URI, "/")
}

// filament serves every page of a panel with one function, and only the route's name tells them apart.
const filament = "github.com/filamentphp/filament-laravel-go"

func handler(route web.Route) *models.HandlerContext {
	// The board's own pages are where the reporter happened to be, not what the report is about.
	own := strings.HasPrefix(route.Name, links.Name+".")
	// The framework writes "view", "inertia Orders/Show" or "redirect to /" for a route without a function.
	isFunction := strings.Contains(route.Handler, ".") && !strings.Contains(route.Handler, " ")
	if own || !isFunction || strings.HasPrefix(route.Handler, filament) {
		return nil
	}

	return &models.HandlerContext{Kind: "function", Class: route.Handler}
}
