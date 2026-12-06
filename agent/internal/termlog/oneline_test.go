package termlog

import (
	"strings"
	"testing"
	"unicode/utf8"
)

func TestOneLineShowsEachCharacterOnOneLine(t *testing.T) {
	for in, want := range map[string]string{
		"rsync --server -logDtpre.iLsfxCIvu . /app/": "rsync --server -logDtpre.iLsfxCIvu . /app/",
		"echo a\nrm -rf /app":                        `echo a\nrm -rf /app`,
		"printf x\rls":                               `printf x\rls`,
		"a\tb":                                       `a\tb`,
		"echo \x1b[2Jclean":                          `echo \x1b[2Jclean`,
		"a\x00b\x07c":                                `a\x00b\x07c`,
		"a\x7fb":                                     `a\x7fb`,
		"a\u0085b\u009bc":                            `a\x85b\x9bc`,
		"ls # \u202eevil.sh":                         `ls # \u202eevil.sh`,
		"\u2066a\u2069 \u202a\u202d":                 `\u2066a\u2069 \u202a\u202d`,
		"a\u2028b\u2029c":                            `a\u2028b\u2029c`,
		"caf\xc3 \xff\xfe":                           `caf\xc3 \xff\xfe`,
		"café ünïcode 😀":                             "café ünïcode 😀",
		"  \t ls -la \n\r\n":                         "ls -la",
		"git-upload-pack 'site.git'":                 "git-upload-pack 'site.git'",
		`printf 'a\n'`:                               `printf 'a\\n'`,
		`C:\dir\\x`:                                  `C:\\dir\\\\x`,
		"":                                           "",
		" \n ":                                       "",
	} {
		line, cut := OneLine(in, 100)
		if line != want || cut {
			t.Errorf("OneLine(%q) = %q, %v; want %q", in, line, cut, want)
		}
		if !utf8.ValidString(line) || strings.ContainsAny(line, "\n\r\x00\x1b\u202e") {
			t.Errorf("OneLine(%q) = %q is not one clean line", in, line)
		}
	}
}

// A command with the text of an escape does not give the line of a command with the control
// character: the log shows which of the two ran.
func TestOneLineKeepsTheTextOfAnEscapeApart(t *testing.T) {
	for _, pair := range [][2]string{
		{"echo 'x'\nrm -rf /app/wp-content", `echo 'x'\nrm -rf /app/wp-content`},
		{"a\tb", `a\tb`},
		{"a\rb", `a\rb`},
		{"x\x1by", `x\x1by`},
		{"ls # \u202eevil", `ls # \u202eevil`},
		{"a\\nb", `a\\nb`},
	} {
		control, _ := OneLine(pair[0], 100)
		text, _ := OneLine(pair[1], 100)
		if control == text {
			t.Errorf("OneLine(%q) and OneLine(%q) are both %q", pair[0], pair[1], control)
		}
	}
	// Each backslash counts as two characters at the maximum.
	if line, cut := OneLine(`ab\`, 4); line != `ab\\` || cut {
		t.Errorf("a backslash at the maximum = %q, %v", line, cut)
	}
	if line, cut := OneLine(`abc\`, 4); line != "abc…" || !cut {
		t.Errorf("a backslash after the cut = %q, %v", line, cut)
	}
}

func TestOneLineCutsAtTheMaximum(t *testing.T) {
	// A line of exactly max characters is complete.
	line, cut := OneLine(strings.Repeat("é", 10), 10)
	if line != strings.Repeat("é", 10) || cut {
		t.Fatalf("10 characters with max 10 = %q, %v", line, cut)
	}
	line, cut = OneLine(strings.Repeat("é", 11), 10)
	if line != strings.Repeat("é", 9)+"…" || !cut {
		t.Fatalf("11 characters with max 10 = %q, %v", line, cut)
	}
	// An escape counts with its characters, and the cut does not divide it.
	line, cut = OneLine("abcdefgh\x1b", 12)
	if line != `abcdefgh\x1b` || cut {
		t.Fatalf("an escape at the maximum = %q, %v", line, cut)
	}
	line, cut = OneLine("abcdefgh\x1bx", 12)
	if line != "abcdefgh…" || !cut {
		t.Fatalf("an escape after the cut = %q, %v", line, cut)
	}
	// The space at the end does not count.
	if line, cut = OneLine("abc   ", 3); line != "abc" || cut {
		t.Fatalf("space at the end = %q, %v", line, cut)
	}
	if line, cut = OneLine("abc", 0); line != "" || !cut {
		t.Fatalf("max 0 = %q, %v", line, cut)
	}
	// A long command stops early.
	long := strings.Repeat("x", 40<<10)
	line, cut = OneLine(long, 8000)
	if !cut || utf8.RuneCountInString(line) != 8000 || !strings.HasSuffix(line, "…") {
		t.Fatalf("a long command gave %d characters, cut %v", utf8.RuneCountInString(line), cut)
	}
}
