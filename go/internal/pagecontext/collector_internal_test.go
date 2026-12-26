package pagecontext

import (
	"testing"

	"go.laravel.com/web"
)

func TestAPageOfAPanelHasNoHandler(t *testing.T) {
	page := web.Route{
		Name:    "filament.admin.pages.orders",
		Handler: "github.com/filamentphp/filament-laravel-go.(*Panel).Register.func2.2",
	}
	if got := handler(page); got != nil {
		t.Errorf("got %+v, which is the same for every page of every panel", got)
	}
}
