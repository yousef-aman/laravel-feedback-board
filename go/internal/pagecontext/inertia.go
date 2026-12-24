package pagecontext

import (
	"io/fs"
	"os"
	"path"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

const inertiaPages = "resources/js/pages"

var inertiaExtensions = []string{".tsx", ".jsx", ".ts", ".js", ".vue", ".svelte"}

// inertiaPage takes the browser's word only for a component with a file in the project.
func inertiaPage(basePath, component string) (*models.InertiaContext, error) {
	if component == "" || !fs.ValidPath(component) {
		return nil, nil
	}
	project, err := os.OpenRoot(basePath)
	if err != nil {
		return nil, err
	}
	defer project.Close()

	for _, extension := range inertiaExtensions {
		file := path.Join(inertiaPages, component+extension)
		if info, err := project.Stat(file); err == nil && info.Mode().IsRegular() {
			return &models.InertiaContext{Component: component, File: file}, nil
		}
	}

	return nil, nil
}
