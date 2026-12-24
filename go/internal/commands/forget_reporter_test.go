package commands_test

import (
	"fmt"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestAReporterIsForgottenAfterAQuestion(t *testing.T) {
	t.Parallel()
	server := newServer(t, "off")
	reports := []models.Report{server.report(models.Report{}), server.report(models.Report{})}
	command := fmt.Sprintf("feedback-board:forget-reporter %d", server.lena.ID)
	question := fmt.Sprintf("Remove user %d from 2 reports and delete the files they sent? This cannot be undone.", server.lena.ID)

	// Nobody answers a scheduled command.
	for _, answers := range [][]laraveltest.CommandOption{nil, {laraveltest.Answer(question, "no")}} {
		server.Command(command, answers...).AssertExitCode(1).AssertOutputContains("Nothing was changed.")
		if got := server.Find[models.Report](reports[0].ID).Reporter; got != server.lena.Ref() {
			t.Errorf("the reporter is %v", got)
		}
	}

	server.Command(command, laraveltest.Answer(question, "yes")).AssertSuccessful().
		AssertErrorOutputContains(fmt.Sprintf("Removed user %d from 2 reports.", server.lena.ID))
	for _, report := range reports {
		if got := server.Find[models.Report](report.ID).Reporter; got != (models.UserRef{}) {
			t.Errorf("the reporter is %v", got)
		}
	}
	server.Command(command).AssertSuccessful().AssertErrorOutputContains(fmt.Sprintf("User %d has no reports.", server.lena.ID))
}

func TestADeletedUserIsForgottenWithoutAQuestion(t *testing.T) {
	t.Parallel()
	server := newServer(t, "off")
	report := server.report(models.Report{})
	if err := model.Delete(server.Context(), server.lena); err != nil {
		t.Fatal(err)
	}

	server.Command(fmt.Sprintf("feedback-board:forget-reporter --force %d", server.lena.ID)).AssertSuccessful().
		AssertErrorOutputContains(fmt.Sprintf("Removed user %d from 1 report.", server.lena.ID))

	if got := server.Find[models.Report](report.ID).Reporter; got != (models.UserRef{}) {
		t.Errorf("the reporter is %v", got)
	}
}
