package texts

import (
	"encoding/json/jsontext"
	"errors"
	"io/fs"
)

// Times holds the words for relative times, such as "5 minutes ago".
type Times struct {
	tables map[string]func() jsontext.Value
}

func NewTimes(folder fs.FS) (*Times, error) {
	tables, err := openFiles(folder, readTable)
	if err != nil {
		return nil, err
	}

	return &Times{tables: tables}, nil
}

func (t *Times) Table(locale string) jsontext.Value {
	for _, name := range fileNames(locale) {
		if table, ok := t.tables[name]; ok {
			return table()
		}
	}

	return nil
}

func readTable(data []byte) (jsontext.Value, error) {
	table := jsontext.Value(data)
	if table.Kind() != jsontext.KindBeginObject || !table.IsValid() {
		return nil, errors.New("it isn't a JSON object")
	}

	return table, nil
}
