package validate

import "testing"

// The title of an app has no character that changes how a terminal or a page shows it.
func TestAppTitleUnicodeRefusesControlsAndDirectionMarks(t *testing.T) {
	for _, ok := range []string{"My site", "Caf\u00e9 M\u00fcller", "\u0391\u03b8\u03ae\u03bd\u03b1 2026", "\u6771\u4eac\u306e\u5e97", "Mike's \"best\" site"} {
		if err := AppTitleUnicode(ok); err != nil {
			t.Errorf("%q: %v", ok, err)
		}
	}
	for _, bad := range []string{
		"tab\there", "line\nend", "del\x7f", "c1\u0085", "c1\u009b",
		"line\u2028sep", "para\u2029sep",
		"\u061carabic", "\u200emark", "\u200fmark", "\u202aembed", "\u202eoverride", "\u2066isolate", "\u2069pop",
		"bad \xff utf-8",
	} {
		if AppTitleUnicode(bad) == nil {
			t.Errorf("%q was accepted", bad)
		}
	}
}
