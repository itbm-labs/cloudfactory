package validate

import (
	"errors"
	"fmt"
	"slices"
	"strings"
	"unicode"
	"unicode/utf8"
)

// The checks of the sets of an app pack (cf-app/1). The rules and the limits are in
// rules_gen.go.

// AppRuntime checks a runtime of an app: a value of the set "appRuntimes".
func AppRuntime(s string) error { return inSet("runtime", s, appRuntimes) }

// AppField checks a value that the panel asks for: a value of the set "appFields".
func AppField(s string) error { return inSet("field", s, appFields) }

// AppPHPExtension checks a PHP extension of an app: a value of the set "appPhpExtensions".
func AppPHPExtension(s string) error { return inSet("PHP extension", s, appPhpExtensions) }

// IsAppPlaceholder reports whether a placeholder, for example "database.host", is in the set
// "appPlaceholders". {secret.NAME} is not in the set: the secrets of the app give it.
func IsAppPlaceholder(s string) bool { return slices.Contains(appPlaceholders, s) }

// IsAppDatabase reports whether an engine is a built-in engine of an app or "none" (the set
// "appDatabases").
func IsAppDatabase(s string) bool { return slices.Contains(appDatabases, s) }

// AppTitleUnicode checks the Unicode rule of the title of an app (cf-app/1). The rule
// "appTitle" checks only ASCII. The title also has no Unicode control characters, no U+2028,
// no U+2029 and no bidirectional controls: such a character can change how a terminal or a
// page shows the title, and the commands of an app get the title. The panel checks the same.
func AppTitleUnicode(s string) error {
	if !utf8.ValidString(s) {
		return errors.New("the title of an app is not valid UTF-8")
	}
	for _, r := range s {
		if unicode.IsControl(r) || r == '\u2028' || r == '\u2029' || bidiControl(r) {
			return fmt.Errorf("the title of an app has the character U+%04X, which is not permitted", r)
		}
	}
	return nil
}

// bidiControl reports whether a character changes the direction of text: U+061C, U+200E,
// U+200F, U+202A to U+202E and U+2066 to U+2069.
func bidiControl(r rune) bool {
	return r == '\u061c' || r == '\u200e' || r == '\u200f' || (r >= '\u202a' && r <= '\u202e') || (r >= '\u2066' && r <= '\u2069')
}

// AppRuntimes gives the number of runtimes that an app can have: one of each runtime of the
// set "appRuntimes".
func AppRuntimes() int { return len(appRuntimes) }

// AppFields gives the number of values that the panel can ask for.
func AppFields() int { return len(appFields) }

// AppPHPExtensions gives the number of PHP extensions that an app can ask for.
func AppPHPExtensions() int { return len(appPhpExtensions) }

// IsPHPRuntime reports whether a runtime is a built-in PHP runtime (the set "phpRuntimes").
func IsPHPRuntime(s string) bool { return slices.Contains(phpRuntimes, s) }

// ReservedAppName reports whether an app pack cannot have the name: the panel installs the
// app itself (the set "reservedAppNames").
func ReservedAppName(s string) bool { return slices.Contains(reservedAppNames, s) }

func inSet(what, s string, set []string) error {
	if !slices.Contains(set, s) {
		return fmt.Errorf("the %s %q is not known; use one of %s", what, s, strings.Join(set, ", "))
	}
	return nil
}
