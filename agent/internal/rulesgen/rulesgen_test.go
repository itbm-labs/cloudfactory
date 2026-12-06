package rulesgen

import (
	"strings"
	"testing"
)

func TestGenerate(t *testing.T) {
	goCode, phpCode, err := Generate([]byte(`{
		"fragments": {"word": "[a-z]+"},
		"rules": {"twoWords": {"what": "name", "doc": "Two words.", "pattern": "^{word}/{word}$", "not": ["^x"], "maxLength": 9, "empty": true, "message": "Enter two words."}},
		"sets": {"reservedNames": {"doc": "Names.", "values": ["a", "it's"]}},
		"limits": {"words": {"doc": "The largest number.", "value": 2}}
	}`))
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"func TwoWords(s string) error { return ruleTwoWords.check(s) }",
		"pattern:   regexp.MustCompile(`^[a-z]+/[a-z]+$`)",
		`rules["twoWords"] = &ruleTwoWords`,
		`var reservedNames = []string{"a", "it's"}`,
		"const MaxWords = 2",
	} {
		if !strings.Contains(string(goCode), want) {
			t.Errorf("the Go file does not have: %s\n%s", want, goCode)
		}
	}
	for _, want := range []string{
		// One pattern: empty, or (length, not, pattern). "/" has an escape, and D ends the text at "$".
		`public const TWO_WORDS = '/^(?:\\z|(?=[\\s\\S]{0,9}\\z)(?![\\s\\S]*?(?:^x))(?:^[a-z]+\\/[a-z]+$))/D';`,
		`'twoWords' => self::TWO_WORDS,`,
		`'twoWords' => 'Enter two words.',`,
		`public const RESERVED_NAMES = ['a', 'it\'s'];`,
		"public const MAX_WORDS = 2;",
	} {
		if !strings.Contains(string(phpCode), want) {
			t.Errorf("the PHP file does not have: %s\n%s", want, phpCode)
		}
	}
}

func TestGenerateRefusesARuleThatTheTwoLanguagesReadDifferently(t *testing.T) {
	rule := func(pattern string) string {
		return `{"rules": {"a": {"what": "a", "doc": "A.", "message": "A.", "pattern": "` + pattern + `"}}}`
	}
	for name, schema := range map[string]string{
		"a lookahead, which Go does not have": rule("^(?=a)a$"),
		"no anchors":                          rule("a"),
		"a fragment that does not exist":      rule("^{none}$"),
		"a field that does not exist":         `{"rules": {}, "extra": 1}`,
		"no message":                          `{"rules": {"a": {"what": "a", "doc": "A.", "pattern": "^a$"}}}`,
	} {
		if _, _, err := Generate([]byte(schema)); err == nil {
			t.Errorf("%s: want an error", name)
		}
	}
}

func TestGenerateWritesThePHPIniTable(t *testing.T) {
	goCode, phpCode, err := Generate([]byte(`{"phpIni": {
		"error_reporting": {"type": "enum", "description": "Errors.", "example": "E_ALL", "values": ["E_ALL", "E_ALL & ~E_NOTICE"], "bare": true},
		"memory_limit": {"type": "size", "description": "Memory.", "example": "256M", "min": 16, "max": 64, "memoryBound": true},
		"opcache.revalidate_freq": {"type": "int", "description": "It's the time.", "example": "2", "min": 0, "max": 60, "unit": "seconds"}
	}}`))
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		`phpIni["error_reporting"] = &IniSetting{Type: "enum", Values: []string{"E_ALL", "E_ALL & ~E_NOTICE"}, Bare: true}`,
		`phpIni["memory_limit"] = &IniSetting{Type: "size", Min: 16, Max: 64, MemoryBound: true}`,
		`phpIni["opcache.revalidate_freq"] = &IniSetting{Type: "int", Min: 0, Max: 60, Unit: "seconds"}`,
	} {
		if !strings.Contains(string(goCode), want) {
			t.Errorf("the Go file does not have: %s\n%s", want, goCode)
		}
	}
	for _, want := range []string{
		`'memory_limit' => ['type' => 'size', 'description' => 'Memory.', 'example' => '256M', 'min' => 16, 'max' => 64, 'memoryBound' => true],`,
		`'opcache.revalidate_freq' => ['type' => 'int', 'description' => 'It\'s the time.', 'example' => '2', 'min' => 0, 'max' => 60, 'unit' => 'seconds'],`,
	} {
		if !strings.Contains(string(phpCode), want) {
			t.Errorf("the PHP file does not have: %s\n%s", want, phpCode)
		}
	}
}

func TestGenerateRefusesAPHPIniSettingWithNoCompleteFields(t *testing.T) {
	setting := func(key, fields string) string {
		return `{"phpIni": {"` + key + `": {"description": "A.", "example": "1", ` + fields + `}}}`
	}
	for name, schema := range map[string]string{
		"a type that does not exist":              setting("a", `"type": "float"`),
		"an int with no range":                    setting("a", `"type": "int"`),
		"a range that is not in order":            setting("a", `"type": "int", "min": 5, "max": 1`),
		"a bool with a range":                     setting("a", `"type": "bool", "min": 0, "max": 1`),
		"an enum with no values":                  setting("a", `"type": "enum"`),
		"a bare value that is not a PHP constant": setting("a", `"type": "enum", "values": ["1\nextension=x"], "bare": true`),
		"a value in quotes with a quote":          setting("a", `"type": "enum", "values": ["x\\" y"]`),
		"a value in quotes with a variable":       setting("a", `"type": "enum", "values": ["${HOME}"]`),
		"a bare bool":                             setting("a", `"type": "bool", "bare": true`),
		"a memory bound in seconds":               setting("a", `"type": "int", "min": 0, "max": 1, "unit": "seconds", "memoryBound": true`),
		"a unit that does not exist":              setting("a", `"type": "int", "min": 0, "max": 1, "unit": "hours"`),
		"a key with a quote":                      setting(`a\"b`, `"type": "bool"`),
		"a key with two dots":                     setting("a.b.c", `"type": "bool"`),
		"no description":                          `{"phpIni": {"a": {"type": "bool", "example": "On"}}}`,
	} {
		if _, _, err := Generate([]byte(schema)); err == nil {
			t.Errorf("%s: want an error", name)
		}
	}
}
