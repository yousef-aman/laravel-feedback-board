package models

const ContextVersion = 1

// Context helps a developer to find the code behind the page of a report.
type Context struct {
	Version int          `json:"v"`
	Page    *PageContext `json:"page,omitzero"`
	App     *AppContext  `json:"app,omitzero"`
}

type PageContext struct {
	Path    string          `json:"path,omitzero"`
	Route   *RouteContext   `json:"route,omitzero"`
	Handler *HandlerContext `json:"handler,omitzero"`
	Inertia *InertiaContext `json:"inertia,omitzero"`
}

type RouteContext struct {
	Name string `json:"name,omitzero"`
	URI  string `json:"uri,omitzero"`
}

type HandlerContext struct {
	Kind   string `json:"kind"`
	Class  string `json:"class,omitzero"`
	Method string `json:"method,omitzero"`
	File   string `json:"file,omitzero"`
	Line   int    `json:"line,omitzero"`
}

type InertiaContext struct {
	Component string `json:"component,omitzero"`
	File      string `json:"file,omitzero"`
}

type AppContext struct {
	Version     string        `json:"version,omitzero"`
	Environment string        `json:"environment,omitzero"`
	Stack       *StackContext `json:"stack,omitzero"`
}

type StackContext struct {
	Language         string `json:"language"`
	LanguageVersion  string `json:"language_version"`
	Framework        string `json:"framework"`
	FrameworkVersion string `json:"framework_version"`
}
