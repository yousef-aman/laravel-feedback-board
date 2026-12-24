package feedbackboard

import (
	"embed"
	"io/fs"
)

//go:embed dist lang time views
var embedded embed.FS

func folder(name string) fs.FS {
	files, err := fs.Sub(embedded, name)
	if err != nil {
		panic(err)
	}

	return files
}
