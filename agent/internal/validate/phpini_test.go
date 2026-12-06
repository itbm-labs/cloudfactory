package validate

import (
	"encoding/json"
	"os"
	"slices"
	"testing"
)

// The agent and the panel accept the same php.ini values. The two have the table phpIni from
// schema/input-rules.json, and the two run the examples in the section phpIni of
// schema/input-vectors.json (the panel: api/tests/Unit/PhpIniTest.php).
func TestTheAgentAndThePanelUseTheSamePHPIniExamples(t *testing.T) {
	b, err := os.ReadFile("../../../schema/input-vectors.json")
	if err != nil {
		t.Fatal(err)
	}
	var vectors struct {
		PHPIni struct {
			MemoryBytes int64 `json:"memoryBytes"`
			Settings    map[string]struct {
				Valid, Invalid []string
				OverMemory     []string `json:"overMemory"`
			} `json:"settings"`
			Unknown []string `json:"unknown"`
		} `json:"phpIni"`
	}
	if err := json.Unmarshal(b, &vectors); err != nil {
		t.Fatal(err)
	}
	examples := vectors.PHPIni
	if examples.MemoryBytes <= 0 {
		t.Fatal("the examples have no memoryBytes")
	}
	for key := range examples.Settings {
		if phpIni[key] == nil {
			t.Errorf("the examples have the php.ini setting %q, which is not in the table", key)
		}
	}
	for key, s := range phpIni {
		e := examples.Settings[key]
		if len(e.Valid) == 0 || len(e.Invalid) == 0 {
			t.Errorf("the php.ini setting %q must have valid and invalid examples", key)
		}
		if s.MemoryBound != (len(e.OverMemory) > 0) {
			t.Errorf("the php.ini setting %q: a setting with memoryBound, and only such a setting, has examples in overMemory", key)
		}
		for _, v := range e.Valid {
			if err := PHPIni(key, v); err != nil {
				t.Errorf("%s: the agent refuses the valid example %q: %v", key, v, err)
			}
			if got := s.Limit(v, examples.MemoryBytes); got != v {
				t.Errorf("%s: the agent changes the valid example %q to %q", key, v, got)
			}
		}
		for _, v := range e.Invalid {
			if PHPIni(key, v) == nil {
				t.Errorf("%s: the agent accepts the invalid example %q", key, v)
			}
		}
		for _, v := range e.OverMemory {
			if err := PHPIni(key, v); err != nil {
				t.Errorf("%s: the agent refuses the example %q, which is in the range of the setting: %v", key, v, err)
			}
			if got := s.Limit(v, examples.MemoryBytes); got == v || s.bytes(got) > examples.MemoryBytes {
				t.Errorf("%s: the agent writes %q for %q, not the memory limit", key, got, v)
			}
		}
	}
	for _, key := range examples.Unknown {
		if PHPIni(key, "1") == nil {
			t.Errorf("the agent accepts the php.ini setting %q", key)
		}
	}
}

// The value of a setting with no quotes in the php.ini file is a PHP constant expression from
// the table, never a value of the user.
func TestOnlyAnEnumIsBare(t *testing.T) {
	for key, s := range phpIni {
		if s.Bare && (s.Type != "enum" || slices.ContainsFunc(s.Values, func(v string) bool { return v == "" })) {
			t.Errorf("the php.ini setting %q has no quotes, but it is not an enum", key)
		}
	}
}

func TestLimitWritesTheMemoryOfTheWebsite(t *testing.T) {
	memory, _ := PHPIniSetting("memory_limit")
	opcache, _ := PHPIniSetting("opcache.memory_consumption")
	for _, c := range []struct {
		s        IniSetting
		v        string
		bytes    int64
		expected string
	}{
		{memory, "2G", 512 << 20, "536870912"},
		{memory, "256M", 512 << 20, "256M"},
		{memory, "2G", 0, "2G"},
		{opcache, "1024", 512 << 20, "512"},
		{opcache, "128", 512 << 20, "128"},
	} {
		if got := c.s.Limit(c.v, c.bytes); got != c.expected {
			t.Errorf("Limit(%q, %d) = %q, want %q", c.v, c.bytes, got, c.expected)
		}
	}
}
