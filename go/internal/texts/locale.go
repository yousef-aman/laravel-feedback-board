// Package texts finds the package's words in the language of a request.
package texts

import (
	"fmt"
	"io/fs"
	"path"
	"strings"
	"sync"
)

const english = "en"

// Serbian and Chinese have a file for each script, and none under the plain name.
var scriptFiles = map[string]string{
	"sr": "sr_latn", "sr_rs": "sr_cyrl",
	"zh": "zh_cn", "zh_hant": "zh_tw", "zh_mo": "zh_hk",
}

var scriptTags = map[string]string{"latin": "Latn", "cyrillic": "Cyrl"}

// Tag turns pt_BR into pt-BR, and sr_RS@latin into sr-Latn-RS.
func Tag(locale string) string {
	tag, modifier, _ := strings.Cut(strings.ReplaceAll(locale, "_", "-"), "@")
	script, ok := scriptTags[strings.ToLower(modifier)]
	if !ok {
		return tag
	}
	language, region, hasRegion := strings.Cut(tag, "-")
	if !hasRegion {
		return language + "-" + script
	}

	return language + "-" + script + "-" + region
}

func normalize(locale string) string {
	return strings.ToLower(strings.ReplaceAll(Tag(locale), "-", "_"))
}

// fileNames gives the closest language first.
func fileNames(locale string) []string {
	var names []string
	parts := strings.SplitN(normalize(locale), "_", 4)
	for n := len(parts); n > 0; n-- {
		name := strings.Join(parts[:n], "_")
		if script, ok := scriptFiles[name]; ok {
			name = script
		}
		names = append(names, name)
	}

	return names
}

// openFiles reads each file once, when it is first needed.
func openFiles[T any](folder fs.FS, read func(data []byte) (T, error)) (map[string]func() T, error) {
	names, err := fs.Glob(folder, "*.json")
	if err != nil {
		return nil, fmt.Errorf("texts: listing the languages: %w", err)
	}

	files := make(map[string]func() T, len(names))
	for _, name := range names {
		files[normalize(strings.TrimSuffix(name, path.Ext(name)))] = sync.OnceValue(func() T {
			value, err := readFile(folder, name, read)
			if err != nil {
				panic(err)
			}

			return value
		})
	}

	return files, nil
}

func readFile[T any](folder fs.FS, name string, read func(data []byte) (T, error)) (T, error) {
	data, err := fs.ReadFile(folder, name)
	if err != nil {
		var none T

		return none, fmt.Errorf("texts: reading %s: %w", name, err)
	}
	value, err := read(data)
	if err != nil {
		return value, fmt.Errorf("texts: %s: %w", name, err)
	}

	return value, nil
}
