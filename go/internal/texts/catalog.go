package texts

import (
	"encoding/json/v2"
	"errors"
	"fmt"
	"io/fs"
	"maps"
	"path"
	"slices"
	"strings"
)

type Catalog struct {
	own      map[string]func() language
	host     map[string]language
	fallback string
}

// language has its texts under names such as form.heading.
type language map[string]string

// NewCatalog reads the package's own texts, and the host's that replace some of them. The host may have none.
func NewCatalog(own, host fs.FS, fallback string) (*Catalog, error) {
	files, err := openFiles(own, readLanguage)
	if err != nil {
		return nil, err
	}
	catalog := &Catalog{own: files, host: map[string]language{}, fallback: fallback}
	if _, ok := files[english]; !ok {
		return nil, errors.New("texts: en.json is missing")
	}
	if host == nil {
		return catalog, nil
	}

	names, err := fs.Glob(host, "*.json")
	if err != nil {
		return nil, fmt.Errorf("texts: listing the app's languages: %w", err)
	}
	if len(names) == 0 {
		return nil, errors.New("texts: the app's folder has no file such as en.json")
	}
	for _, name := range names {
		locale := normalize(strings.TrimSuffix(name, path.Ext(name)))
		if _, taken := catalog.host[locale]; taken {
			return nil, fmt.Errorf("texts: two of the app's files are for the language of %s", name)
		}
		if catalog.host[locale], err = readFile(host, name, readLanguage); err != nil {
			return nil, err
		}
	}

	return catalog, nil
}

// In finds a text that the locale lacks in its language, in the app's fallback, or in English.
func (c *Catalog) In(locale string) Texts {
	var texts Texts
	for _, name := range slices.Concat(fileNames(locale), fileNames(c.fallback), []string{english}) {
		if host, ok := c.host[name]; ok {
			texts = append(texts, host)
		}
		if own, ok := c.own[name]; ok {
			texts = append(texts, own())
		}
	}

	return texts
}

// Names takes groups such as form, and single texts such as form.cancel.
func (c *Catalog) Names(groups ...string) []string {
	var names []string
	for _, name := range slices.Sorted(maps.Keys(c.own[english]())) {
		if slices.ContainsFunc(groups, func(group string) bool { return within(name, group) }) {
			names = append(names, name)
		}
	}

	return names
}

func within(name, group string) bool {
	return name == group || strings.HasPrefix(name, group+".")
}

// Texts are the languages to look in, the closest first.
type Texts []language

// Get("form.max_files", "count", "10") fills the placeholder :count.
func (t Texts) Get(name string, replace ...string) string {
	text := t.find(name)
	if len(replace) == 0 {
		return text
	}

	pairs := slices.Clone(replace)
	for i := 0; i < len(pairs); i += 2 {
		pairs[i] = ":" + pairs[i]
	}

	return strings.NewReplacer(pairs...).Replace(text)
}

func (t Texts) find(name string) string {
	for _, language := range t {
		if text := language[name]; text != "" {
			return text
		}
	}

	return name
}

func (t Texts) Tree(names []string) map[string]any {
	tree := map[string]any{}
	for _, name := range names {
		groups := strings.Split(name, ".")
		last := len(groups) - 1

		branch := tree
		for _, group := range groups[:last] {
			next, ok := branch[group].(map[string]any)
			if !ok {
				next = map[string]any{}
				branch[group] = next
			}
			branch = next
		}
		branch[groups[last]] = t.Get(name)
	}

	return tree
}

func readLanguage(data []byte) (language, error) {
	var tree map[string]any
	if err := json.Unmarshal(data, &tree); err != nil {
		return nil, fmt.Errorf("it isn't valid JSON: %w", err)
	}
	texts := language{}

	return texts, flatten(tree, "", texts)
}

func flatten(tree map[string]any, prefix string, into language) error {
	for name, value := range tree {
		switch value := value.(type) {
		case string:
			into[prefix+name] = value
		case map[string]any:
			if err := flatten(value, prefix+name+".", into); err != nil {
				return err
			}
		default:
			return fmt.Errorf("%s is neither a text nor a group of texts", prefix+name)
		}
	}

	return nil
}
