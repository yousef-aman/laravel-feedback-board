package testapp

import (
	"cmp"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// CreatePreparedReply adds what the given reply leaves out. A reply with an image path gets that file, too.
func CreatePreparedReply(t testing.TB, client *laraveltest.Client, owner *User, reply models.PreparedReply) models.PreparedReply {
	t.Helper()

	reply.PreparedBy = owner.Ref()
	reply.Outcome = cmp.Or(reply.Outcome, models.StatusResolved)
	reply.Body = cmp.Or(reply.Body, "Fixed. Try again.")
	reply.State = cmp.Or(reply.State, models.ReplyDraft)
	reply.AgentKeyName = cmp.Or(reply.AgentKeyName, "Laptop")
	if reply.ImagePath != nil {
		image := webtest.FakeImage("file", "after.png", 2, 2).Content
		if err := client.Disk("local").Put(client.Context(), *reply.ImagePath, image); err != nil {
			t.Fatal(err)
		}
		reply.ImageDisk, reply.ImageName = new("local"), new("after.png")
		reply.ImageMIME, reply.ImageSize = new("image/png"), new(int64(len(image)))
	}
	if err := model.Create(client.Context(), &reply); err != nil {
		t.Fatal(err)
	}

	return reply
}
