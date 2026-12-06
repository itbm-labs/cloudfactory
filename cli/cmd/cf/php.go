package main

import (
	"context"
	"fmt"
	"net/http"
	"strings"
)

// phpIniSetting is a php.ini setting that a website can change, as the API gives it
// (App\Validation\PhpIni::settings).
type phpIniSetting struct {
	Key         string   `json:"key"`
	Type        string   `json:"type"`
	Description string   `json:"description"`
	Example     string   `json:"example"`
	Min         *int64   `json:"min"`
	Max         *int64   `json:"max"`
	Unit        *string  `json:"unit"`
	Values      []string `json:"values"`
	MemoryBound bool     `json:"memoryBound"`
}

// values gives the permitted values of a setting, for example "1 to 3600 seconds".
func (s phpIniSetting) values() string {
	switch s.Type {
	case "bool", "enum":
		// A value can have " | ", for example "E_ERROR | E_WARNING | E_PARSE".
		return strings.Join(s.Values, ", ")
	case "timezone":
		return "a time zone"
	}
	text := fmt.Sprintf("%d to %d", *s.Min, *s.Max)
	if s.Type == "size" {
		text = iniSize(*s.Min) + " to " + iniSize(*s.Max)
	} else if s.Unit != nil {
		text += " " + *s.Unit
	}
	if s.MemoryBound {
		text += ", at most the memory limit of the website"
	}
	return text
}

// iniSize gives "16M" for 16777216.
func iniSize(bytes int64) string {
	for _, u := range []struct {
		suffix string
		scale  int64
	}{{"G", 1 << 30}, {"M", 1 << 20}, {"K", 1 << 10}} {
		if bytes >= u.scale && bytes%u.scale == 0 {
			return fmt.Sprintf("%d%s", bytes/u.scale, u.suffix)
		}
	}
	return fmt.Sprint(bytes)
}

// phpIniSettings lists the php.ini settings that "cf runtime set --ini" accepts.
func (a *app) phpIniSettings(ctx context.Context) error {
	var r struct {
		Data []phpIniSetting `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, "/php-ini-settings", nil, nil, &r); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(r.Data)
	}
	rows := make([]map[string]any, len(r.Data))
	for i, s := range r.Data {
		rows[i] = map[string]any{"key": s.Key, "values": s.values(), "example": s.Example, "description": s.Description}
	}
	a.table(rows, []string{"key", "values", "example", "description"})
	return nil
}
