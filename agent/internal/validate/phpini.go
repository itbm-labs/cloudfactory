package validate

import (
	"errors"
	"fmt"
	"slices"
	"strconv"
	"strings"
)

// IniSetting is one php.ini setting that a website can change: an item of the table phpIni of
// schema/input-rules.json. The generated file rules_gen.go has the table. The panel API checks
// the values with the same table (api/app/Validation/PhpIni.php), and the two run the examples
// in schema/input-vectors.json.
type IniSetting struct {
	// Type is "bool", "enum", "int", "size" or "timezone".
	Type string
	// Min and Max are the range of an "int" (in its unit) or of a "size" (in bytes).
	Min, Max int64
	// Unit is the unit of an "int": "", "bytes", "megabytes" or "seconds".
	Unit string
	// Values are the permitted values of an "enum".
	Values []string
	// MemoryBound is true when the value must not be more than the memory limit of the
	// website. The panel refuses a larger value. The agent writes the memory limit in its
	// place (Limit), because a smaller plan can lower the memory limit after the change.
	MemoryBound bool
	// Bare is true when the php.ini file has the value with no quotes, because the value is a
	// PHP constant expression such as E_ALL & ~E_DEPRECATED. PHP reads a value in quotes as text.
	Bare bool
}

// PHPIniSetting gives the setting of a php.ini key. It gives false for a key that a website
// cannot change.
func PHPIniSetting(key string) (IniSetting, bool) {
	s, ok := phpIni[key]
	if !ok {
		return IniSetting{}, false
	}
	return *s, true
}

// PHPIni checks one php.ini value of a website: the key must be in the table phpIni, and the
// value must agree with the type and the range of the key. The memory limit of the website does
// not change the result (IniSetting.MemoryBound).
func PHPIni(key, value string) error {
	s, ok := phpIni[key]
	if !ok {
		return fmt.Errorf("the php.ini setting %q is not a setting that a website can change", key)
	}
	if err := s.check(value); err != nil {
		return fmt.Errorf("the php.ini value of %s is not valid: %w", key, err)
	}
	return nil
}

func (s *IniSetting) check(v string) error {
	switch s.Type {
	case "bool":
		if !slices.Contains(iniBooleans, v) {
			return errors.New("use On or Off")
		}
	case "enum":
		if !slices.Contains(s.Values, v) {
			return errors.New("use one of the values of the setting")
		}
	case "timezone":
		return TimeZone(v)
	case "int":
		if err := IniNumber(v); err != nil {
			return err
		}
		return s.inRange(v)
	case "size":
		if err := IniSize(v); err != nil {
			return err
		}
		return s.inRange(v)
	default:
		return fmt.Errorf("the type %q is not known", s.Type)
	}
	return nil
}

func (s *IniSetting) inRange(v string) error {
	n := s.number(v)
	if n < s.Min || n > s.Max {
		return fmt.Errorf("use a value from %d to %d", s.Min, s.Max)
	}
	return nil
}

// number gives a value that the rules iniNumber or iniSize accepted as a number: bytes for a
// size, and the number in its unit for an int.
func (s *IniSetting) number(v string) int64 {
	if s.Type != "size" {
		n, _ := strconv.ParseInt(v, 10, 64)
		return n
	}
	scale := int64(1)
	switch v[len(v)-1] {
	case 'K', 'k':
		scale = 1 << 10
	case 'M', 'm':
		scale = 1 << 20
	case 'G', 'g':
		scale = 1 << 30
	}
	n, _ := strconv.ParseInt(strings.TrimRight(v, "KMGkmg"), 10, 64)
	return n * scale
}

// bytes gives the bytes of a valid value of a setting with MemoryBound.
func (s *IniSetting) bytes(v string) int64 {
	if s.Unit == "megabytes" {
		return s.number(v) << 20
	}
	return s.number(v)
}

// Limit gives the value that the php.ini file of a website has for a valid value: the value,
// or the memory limit of the website when the value of a setting with MemoryBound is larger.
// A memory limit of 0 or less is no limit.
func (s IniSetting) Limit(v string, memoryBytes int64) string {
	if !s.MemoryBound || memoryBytes <= 0 || s.bytes(v) <= memoryBytes {
		return v
	}
	if s.Unit == "megabytes" {
		return strconv.FormatInt(max(memoryBytes>>20, s.Min), 10)
	}
	return strconv.FormatInt(max(memoryBytes, s.Min), 10)
}
