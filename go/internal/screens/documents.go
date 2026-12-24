// Package screens builds the documents that the shared screens start from. Their shapes are a part of the JSON API.
package screens

import (
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

const documentVersion = 1

type Settings struct {
	Theme string
	Files files.Policy
	// Levels is empty in an app without agents.
	Levels []models.Level
}

type Documents struct {
	settings    Settings
	catalog     *texts.Catalog
	times       *texts.Times
	reportsText []string
	boardText   []string
}

func New(settings Settings, catalog *texts.Catalog, times *texts.Times) *Documents {
	return &Documents{
		settings:    settings,
		catalog:     catalog,
		times:       times,
		reportsText: reportsText(catalog),
		boardText:   boardText(catalog),
	}
}
