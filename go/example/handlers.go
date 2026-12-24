package main

import (
	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

// signIn asks for no password, as this app is only an example.
func signIn(r *web.Request) *web.Response {
	user, err := model.FromRoute[User](r)
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Login(r, &user, false); err != nil {
		return web.Fail(err)
	}

	return web.Redirect("/")
}

func signOut(r *web.Request) *web.Response {
	if err := auth.Logout(r); err != nil {
		return web.Fail(err)
	}

	return web.Redirect("/")
}

func chooseLanguage(r *web.Request) *web.Response {
	r.Session().Put("locale", r.PathValue("locale"))

	return web.Redirect("/")
}

// inChosenLanguage answers in the visitor's language, which the board follows too.
func inChosenLanguage(r *web.Request, next web.Next) *web.Response {
	locale := r.Session().ValueOr("locale", lang.Locale(r))

	return next(r.WithContext(lang.WithLocale(r, locale)))
}
