// Package feedbackboard is a feedback board for Laravel for Go: users send
// reports with screenshots, and developers answer them on a board.
//
// An app gives its user model the method of [User], installs the package, and
// prints the button in its layout with {{ feedbackBoard }}:
//
//	Packages: []laravel.Package{feedbackboard.New[models.User]()},
//
// The [guide] shows each step.
//
//   - "My reports" and the board are pages of the package. Links use the names
//     of their routes, feedback-board.page and feedback-board.board.page.
//   - [Config] is what an app can change, and [WithTheme] what one request can.
//   - [ReportsScreen] and [BoardScreen] show the same two in a page of the app,
//     and [Button] is for Inertia.
//   - The package events tells the app what happens on the board.
//
// [guide]: https://github.com/yousef-aman/laravel-feedback-board/blob/main/go/README.md
package feedbackboard

import (
	"context"
	"fmt"
	"html/template"
	"slices"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/commands"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/launcher"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/notifications"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/once"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pagecontext"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/screens"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
	"github.com/yousef-aman/laravel-feedback-board/go/migrations"
)

// Board is the package, for an app whose user model is U.
type Board[U User] struct {
	configure  []func(cfg *Config)
	developers func(ctx context.Context) ([]U, error)
}

// New returns the package for laravel.Options.Packages. Each function changes
// the settings after they were read from the environment:
//
//	feedbackboard.New[models.User](func(cfg *feedbackboard.Config) {
//		cfg.Attachments.MaxFiles = 5
//	})
func New[U User](configure ...func(cfg *Config)) *Board[U] {
	return &Board[U]{configure: configure}
}

// NotifyDevelopers says which users get the mails about new reports and what
// their reporters write, in place of the addresses in Config.DeveloperEmails:
//
//	feedbackboard.New[models.User]().NotifyDevelopers(func(ctx context.Context) ([]models.User, error) {
//		return model.Query[models.User]().WhereEq("is_admin", true).Get(ctx)
//	})
func (b *Board[U]) NotifyDevelopers(find func(ctx context.Context) ([]U, error)) *Board[U] {
	b.developers = find

	return b
}

// Register implements [laravel.Package].
func (b *Board[U]) Register(app *laravel.Registrar) error {
	cfg := readConfig(app.Env())
	for _, change := range b.configure {
		change(&cfg)
	}
	if err := cfg.check(app.Config()); err != nil {
		return err
	}

	catalog, err := texts.NewCatalog(folder("lang"), cfg.Texts, app.Config().App.FallbackLocale)
	if err != nil {
		return err
	}
	times, err := texts.NewTimes(folder("time"))
	if err != nil {
		return err
	}
	users, err := people.NewUsers(cfg.UserType, describe[U])
	if err != nil {
		return err
	}

	storage := cfg.Attachments.storage()
	documents := screens.New(screens.Settings{
		Theme:  cfg.Theme,
		Files:  storage.Policy,
		Levels: cfg.MCP.levels(),
	}, catalog, times)

	var router *routing.Router
	pages := pagecontext.NewRoutes(func() []web.Route { return router.Routes() })
	button := &launcher.Launcher{People: users, Documents: documents, Inertia: pages.HasInertia}

	app.Services(&installed{userType: cfg.UserType, people: users, documents: documents})
	app.Migrations(migrations.All...)
	app.Middleware(func(m *laravel.Middleware) { m.Global.Prepend(handlers.NoStoreUnder{Path: cfg.RoutePrefix + apiPath}) })
	app.Assets(links.Name, folder("dist"))
	app.Views(links.Name, folder("views"))
	developers := b.readers(users, cfg.DeveloperEmails)
	if cfg.Mail {
		sender := notifications.Sender{Texts: catalog, People: users, UserType: cfg.UserType, Developers: developers}
		app.Listeners(sender.Listeners()...)
	}
	app.ViewFuncs(func(ctx context.Context) template.FuncMap {
		return template.FuncMap{"feedbackBoard": button.ForPage(ctx)}
	})
	replies := reports.PreparedReplies{Enabled: cfg.MCP.outcomesOn(), People: users}
	app.Commands(
		&commands.AgentKey{People: users, UserType: cfg.UserType, Levels: cfg.MCP.levels()},
		&commands.ForgetReporter{UserType: cfg.UserType},
		&commands.ReleaseReplies{
			Replies:  replies,
			SendsAll: cfg.MCP.highestLevel() == models.LevelSend,
			Revision: pagecontext.Revision(),
		},
	)
	guard := once.Guard{Texts: catalog}
	comments := handlers.NewComment{Files: storage, Texts: catalog, Once: guard}
	app.Web(func(route *routing.Router, _ *config.Config) {
		router = route
		routes{
			prefix:           cfg.RoutePrefix,
			reportsPerMinute: cfg.ReportsPerMinute,
			people:           users,
			pages:            handlers.Pages{Documents: documents},
			reports: handlers.Reports{
				Project:  cfg.Project,
				MaxFiles: storage.Policy.MaxFiles,
				Context: pagecontext.Collector{
					Enabled:    cfg.Context.Enabled,
					AppVersion: pagecontext.AppVersion(cfg.Context.AppVersion),
					Routes:     pages,
				},
				Once: guard,
			},
			myReports:   handlers.MyReports{Comments: comments, Texts: catalog},
			attachments: handlers.Attachments{Files: storage, Texts: catalog},
			edits:       handlers.Edits{Texts: catalog},
			board:       newBoard(cfg, reports.Team{Notified: developers, People: users}, catalog, comments),
			agentKeys:   handlers.AgentKeys{Levels: cfg.MCP.levels(), Replies: replies, Texts: catalog},
		}.register(route)
	})
	if cfg.MCP.Enabled {
		agents := newAgentRoutes(cfg, replies, catalog, storage)
		app.Bare(func(route *routing.Router, _ *config.Config) { agents.register(route) })
	}

	return nil
}

// readers finds who gets the mails for developers.
func (b *Board[U]) readers(users *people.Users[U], addresses []string) func(ctx context.Context) ([]people.Person, error) {
	if b.developers == nil {
		readers := make([]people.Person, 0, len(addresses))
		for _, address := range addresses {
			readers = append(readers, people.Person{Email: address})
		}

		return func(context.Context) ([]people.Person, error) { return readers, nil }
	}

	return func(ctx context.Context) ([]people.Person, error) {
		developers, err := b.developers(ctx)
		if err != nil {
			return nil, fmt.Errorf("finding the developers: %w", err)
		}
		readers := make([]people.Person, 0, len(developers))
		for _, developer := range developers {
			readers = append(readers, users.Person(developer))
		}

		return readers, nil
	}
}

func (a Attachments) storage() files.Storage {
	return files.Storage{
		Policy:        files.Policy{MaxFiles: a.MaxFiles, MaxKB: a.MaxKB, Extensions: a.Extensions},
		Disk:          a.Disk,
		Directory:     a.Directory,
		StripMetadata: a.StripMetadata,
	}
}

// levels always has notes, and as much more as the app allows.
func (m MCP) levels() []models.Level {
	if !m.Enabled {
		return nil
	}

	return models.Levels[:slices.Index(outcomes, m.Outcomes)+1]
}

func (m MCP) highestLevel() models.Level {
	return models.Levels[slices.Index(outcomes, m.Outcomes)]
}

// outcomesOn is whether agents may prepare replies.
func (m MCP) outcomesOn() bool {
	return len(m.levels()) > 1
}
