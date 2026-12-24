package pagecontext

import (
	"cmp"
	"math"
	"net/http"
	"net/url"
	"regexp"
	"slices"
	"strings"
	"sync"

	"go.laravel.com/web"
)

const inertiaMiddleware = "go.laravel.com/inertia.Middleware"

// Routes does what the app's router does, which can't be asked for the route of an address.
type Routes struct {
	table func() table
}

// NewRoutes calls list at the first use, when the app has all its routes.
func NewRoutes(list func() []web.Route) *Routes {
	return &Routes{table: sync.OnceValue(func() table { return newTable(list()) })}
}

func (r *Routes) Find(address *url.URL) (web.Route, bool) {
	request := &http.Request{Method: http.MethodGet, URL: &url.URL{Path: address.Path, RawPath: address.RawPath}}
	for _, domain := range r.table().domains {
		if !domain.matches(address.Hostname()) {
			continue
		}
		handler, _ := domain.mux.Handler(request)
		if found, ok := handler.(page); ok {
			return found.Route, true
		}
	}

	return web.Route{}, false
}

func (r *Routes) HasInertia() bool {
	return r.table().inertia
}

type table struct {
	// domains start with the one that has the fewest parameters, and end with the routes of every domain.
	domains []domain
	inertia bool
}

type domain struct {
	pattern string
	mux     *http.ServeMux
}

// page is only looked up in a mux, never served.
type page struct{ web.Route }

func (page) ServeHTTP(http.ResponseWriter, *http.Request) {}

func newTable(routes []web.Route) table {
	var built table
	for _, route := range routes {
		built.inertia = built.inertia || slices.Contains(route.Middleware, inertiaMiddleware)
		method, ok := pageMethod(route)
		if !ok {
			continue
		}
		mux := built.mux(route.Domain)
		for _, path := range muxPaths(route.URI) {
			mux.Handle(method+path, page{route})
		}
	}
	slices.SortStableFunc(built.domains, func(a, b domain) int { return cmp.Compare(a.rank(), b.rank()) })

	return built
}

func (t *table) mux(pattern string) *http.ServeMux {
	for _, known := range t.domains {
		if known.pattern == pattern {
			return known.mux
		}
	}
	added := domain{pattern: pattern, mux: http.NewServeMux()}
	t.domains = append(t.domains, added)

	return added.mux
}

func (d domain) rank() int {
	if d.pattern == "" {
		return math.MaxInt
	}

	return strings.Count(d.pattern, "{")
}

func (d domain) matches(hostname string) bool {
	if d.pattern == "" {
		return true
	}

	return slices.EqualFunc(strings.Split(d.pattern, "."), strings.Split(hostname, "."), func(want, label string) bool {
		return strings.HasPrefix(want, "{") || strings.EqualFold(want, label)
	})
}

// pageMethod starts the route's pattern in a mux. A route without methods answers them all.
func pageMethod(route web.Route) (string, bool) {
	if strings.HasSuffix(route.URI, "{fallback...}") {
		return "", false
	}
	if len(route.Methods) == 0 {
		return "", true
	}

	return http.MethodGet + " ", slices.Contains(route.Methods, http.MethodGet)
}

var parameter = regexp.MustCompile(`^\{(\w+)(?::\w+)?(\?|\.\.\.)?\}$`)

// muxPaths gives two paths for a URI with an optional parameter: one without it, and one with it.
func muxPaths(uri string) []string {
	paths := []string{""}
	for segment := range strings.SplitSeq(strings.TrimPrefix(uri, "/"), "/") {
		longest := paths[len(paths)-1]
		found := parameter.FindStringSubmatch(segment)
		switch {
		case found == nil:
			paths = []string{longest + "/" + segment}
		case found[2] == "?":
			paths = append(paths, longest+"/{"+found[1]+"}")
		default:
			paths = []string{longest + "/{" + found[1] + found[2] + "}"}
		}
	}
	if paths[0] == "" || paths[0] == "/" {
		paths[0] = "/{$}"
	}

	return paths
}
