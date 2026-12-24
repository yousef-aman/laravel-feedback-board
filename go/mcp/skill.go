package mcp

import (
	"context"
	"crypto/sha256"
	_ "embed"
	"fmt"

	"github.com/modelcontextprotocol/go-sdk/jsonrpc"
	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
)

const (
	skillsExtension  = "io.modelcontextprotocol/skills"
	skillName        = "feedback-board-reports"
	skillDescription = "Use when asked to fix, look at, or work on a feedback report, or to go through the open reports, in an app that uses Feedback Board."
	skillURI         = "skill://" + skillName + "/SKILL.md"
)

//go:embed skills/feedback-board-reports/SKILL.md
var skillText string

type skill struct {
	URI         string      `json:"uri"`
	Frontmatter frontmatter `json:"frontmatter"`
	Files       []skillFile `json:"resources"`
}

type frontmatter struct {
	Name        string `json:"name"`
	Description string `json:"description"`
}

type skillFile struct {
	URI    string `json:"uri"`
	Digest string `json:"digest"`
	Size   int    `json:"size"`
}

type listSkillsParams struct {
	sdk.ParamsBase
}

type listSkillsResult struct {
	sdk.ResultBase
	sdk.Cacheable
	Type   string  `json:"resultType"`
	Skills []skill `json:"skills"`
}

type getSkillParams struct {
	sdk.ParamsBase
	URI string `json:"uri"`
}

type getSkillResult struct {
	sdk.ResultBase
	sdk.Cacheable
	Type  string `json:"resultType"`
	Skill skill  `json:"skill"`
}

// addSkill offers the skill as a resource, and to clients that know the extension for skills.
func addSkill(server *sdk.Server) {
	server.AddResource(&sdk.Resource{
		URI:         skillURI,
		Name:        skillName,
		Title:       skillName,
		Description: skillDescription,
		MIMEType:    "text/markdown",
	}, func(context.Context, *sdk.ReadResourceRequest) (*sdk.ReadResourceResult, error) {
		return &sdk.ReadResourceResult{Contents: []*sdk.ResourceContents{{URI: skillURI, MIMEType: "text/markdown", Text: skillText}}}, nil
	})

	reports := skill{
		URI:         skillURI,
		Frontmatter: frontmatter{Name: skillName, Description: skillDescription},
		Files: []skillFile{{
			URI:    skillURI,
			Digest: fmt.Sprintf("sha256:%x", sha256.Sum256([]byte(skillText))),
			Size:   len(skillText),
		}},
	}
	forOneAgent := sdk.Cacheable{CacheScope: "private"}
	must(sdk.AddReceivingCustomMethod(server, "skills/list", func(context.Context, *sdk.ServerSession, *listSkillsParams) (*listSkillsResult, error) {
		return &listSkillsResult{Cacheable: forOneAgent, Type: "complete", Skills: []skill{reports}}, nil
	}))
	must(sdk.AddReceivingCustomMethod(server, "skills/get", func(_ context.Context, _ *sdk.ServerSession, params *getSkillParams) (*getSkillResult, error) {
		if params == nil || params.URI != skillURI {
			return nil, &jsonrpc.Error{Code: jsonrpc.CodeInvalidParams, Message: "The [uri] parameter must be the URI of a registered skill."}
		}

		return &getSkillResult{Cacheable: forOneAgent, Type: "complete", Skill: reports}, nil
	}))
}

// must is for names of methods that the protocol doesn't have.
func must(err error) {
	if err != nil {
		panic(err)
	}
}
