package mcp_test

import (
	"crypto/sha256"
	"fmt"
	"os"
	"strings"
	"testing"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

const skillURI = "skill://feedback-board-reports/SKILL.md"

func TestTheSkillTellsHowToWork(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("off"))

	resources := a.ask[sdk.ListResourcesResult]("resources/list", nil).Resources
	if len(resources) != 1 || resources[0].URI != skillURI || resources[0].MIMEType != "text/markdown" {
		t.Fatalf("the resources are %s", inJSON(t, resources))
	}
	contents := a.ask[sdk.ReadResourceResult]("resources/read", args{"uri": skillURI}).Contents
	if len(contents) != 1 {
		t.Fatalf("the skill has the contents %s", inJSON(t, contents))
	}
	text := contents[0].Text
	if header := fmt.Sprintf("---\nname: %s\ndescription: %s\n---\n", resources[0].Name, resources[0].Description); !strings.HasPrefix(text, header) {
		t.Errorf("the skill starts with %q, want %q", text[:len(header)], header)
	}

	skill := args{
		"uri":         skillURI,
		"frontmatter": args{"name": resources[0].Name, "description": resources[0].Description},
		"resources":   []args{{"uri": skillURI, "digest": fmt.Sprintf("sha256:%x", sha256.Sum256([]byte(text))), "size": len(text)}},
	}
	assertEqual(t, a.ask[args]("skills/list", nil)["skills"], []args{skill})
	assertEqual(t, a.ask[args]("skills/get", args{"uri": skillURI})["skill"], skill)
}

func TestTheSkillIsTheOneOfTheRepository(t *testing.T) {
	t.Parallel()
	const name = "skills/feedback-board-reports/SKILL.md"
	want, err := os.ReadFile("../../resources/boost/" + name)
	if err != nil {
		t.Fatal(err)
	}

	got, err := os.ReadFile(name)

	if err != nil || string(got) != string(want) {
		t.Errorf("mcp/%s is another one than resources/boost/%[1]s: %v", name, err)
	}
}

func TestAnUnknownSkill(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("off"))

	for _, params := range []args{nil, {}, {"uri": "skill://other/SKILL.md"}} {
		answer := a.request("skills/get", params).JSON[struct {
			Error protocolError `json:"error"`
		}]()
		if want := (protocolError{Code: -32602, Message: "The [uri] parameter must be the URI of a registered skill."}); answer.Error != want {
			t.Errorf("skills/get with %v gave %+v, want %+v", params, answer.Error, want)
		}
	}
}
