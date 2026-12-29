package feedbackboard

import (
	"go.laravel.com/routing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
)

func registerPlan(board *routing.Router, h handlers.Board) {
	board.Get("/team", h.ShowTeam).Name("team")
	board.Post("/labels", h.AddLabel).Name("labels.store")
	labels := board.Where("label", routing.Number)
	labels.Post("/labels/{label}", h.ChangeLabel).Name("labels.update")
	labels.Post("/labels/{label}/delete", h.DeleteLabel).Name("labels.delete")

	report := board.Prefix("/reports/{report}").Name("reports.")
	report.Post("/due", h.DueDate).Name("due")
	report.Post("/labels", h.Label).Name("labels")
	report.Post("/members", h.Member).Name("members")
	report.Post("/checklists", h.AddChecklist).Name("checklists.store")
	checklists := report.Where("checklist", routing.Number)
	checklists.Post("/checklists/{checklist}", h.RenameChecklist).Name("checklists.update")
	checklists.Post("/checklists/{checklist}/delete", h.DeleteChecklist).Name("checklists.delete")
	checklists.Post("/checklists/{checklist}/tasks", h.AddTask).Name("tasks.store")
	tasks := report.Where("task", routing.Number)
	tasks.Post("/tasks/{task}", h.ChangeTask).Name("tasks.update")
	tasks.Post("/tasks/{task}/move", h.MoveTask).Name("tasks.move")
	tasks.Post("/tasks/{task}/delete", h.DeleteTask).Name("tasks.delete")
}
