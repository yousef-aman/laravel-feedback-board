package commands

import (
	"context"
	"flag"
	"fmt"

	laravel "go.laravel.com"
	"go.laravel.com/console"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type ForgetReporter struct {
	UserType string

	force bool
}

func (*ForgetReporter) Name() string { return "feedback-board:forget-reporter" }

func (*ForgetReporter) Description() string {
	return "Remove a person from the reports they sent and delete the files they attached"
}

func (*ForgetReporter) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "USER", Description: "The reporter's ID, also after the account is deleted", Required: true}}
}

func (c *ForgetReporter) Flags(flags *flag.FlagSet) {
	flags.BoolVar(&c.force, "force", false, "Do not ask first")
}

func (c *ForgetReporter) Run(ctx context.Context, out *console.Console) error {
	id := out.Args[0]
	reporter := models.UserRef{Type: models.RefText(c.UserType), ID: models.RefText(id)}
	count, err := reports.CountFrom(ctx, reporter)
	if err != nil {
		return err
	}
	if count == 0 {
		out.Infof("User %s has no reports.", id)

		return nil
	}

	if !c.force {
		question := fmt.Sprintf("Remove user %s from %s and delete the files they sent? This cannot be undone.", id, counted(count))
		sure, err := out.Confirm(ctx, question, false)
		if err != nil {
			return err
		}
		if !sure {
			out.Line("Nothing was changed.")

			return console.Exit(1)
		}
	}

	if count, err = reports.Forget(ctx, reporter); err != nil {
		return err
	}
	out.Infof("Removed user %s from %s.", id, counted(count))

	return nil
}

func counted(reports int) string {
	if reports == 1 {
		return "1 report"
	}

	return fmt.Sprintf("%d reports", reports)
}
