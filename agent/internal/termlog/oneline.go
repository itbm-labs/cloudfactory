package termlog

import (
	"fmt"
	"strings"
	"unicode/utf8"
)

// OneLine gives the log line of a command that runs with no terminal, for example a command of
// an SSH session. The Tracker cannot find such a command in the output, so the log has the
// command itself. The line is valid UTF-8 on one line, and a viewer of the log shows each
// character of the command:
//
//   - A backslash is \\. Thus the text \n of a command and a new line give different lines.
//   - \n, \r and \t are these escapes.
//   - The other C0 control characters, DEL and the C1 control characters are \xNN, as is each
//     byte that is not valid UTF-8.
//   - The bidirectional embedding, override and isolate controls (U+202A to U+202E and U+2066
//     to U+2069), and the line and paragraph separators (U+2028 and U+2029), are \uNNNN. They
//     can make a viewer show the characters in a different order or on more lines.
//
// OneLine removes the space at the start and at the end of the command first. When the line is
// longer than max characters, OneLine cuts it before an escape or a character, so that the
// line with "…" at its end has max characters at most, and cut is true.
func OneLine(s string, max int) (line string, cut bool) {
	s = strings.TrimSpace(s)
	if max < 1 {
		return "", s != ""
	}
	var b strings.Builder
	// n is the number of characters in b, and keep is the length of b at the last place where
	// a cut line with "…" has max characters at most.
	n, keep := 0, 0
	for i := 0; i < len(s); {
		r, size := utf8.DecodeRuneInString(s[i:])
		var part string
		switch {
		case r == utf8.RuneError && size == 1:
			part = fmt.Sprintf(`\x%02x`, s[i])
		case r == '\\':
			part = `\\`
		case r == '\n':
			part = `\n`
		case r == '\r':
			part = `\r`
		case r == '\t':
			part = `\t`
		case r < 0x20 || (r >= 0x7f && r <= 0x9f):
			part = fmt.Sprintf(`\x%02x`, r)
		case (r >= 0x202a && r <= 0x202e) || (r >= 0x2066 && r <= 0x2069) || r == 0x2028 || r == 0x2029:
			part = fmt.Sprintf(`\u%04x`, r)
		default:
			part = s[i : i+size]
		}
		i += size
		chars := utf8.RuneCountInString(part)
		if n+chars <= max-1 {
			keep = b.Len() + len(part)
		}
		b.WriteString(part)
		n += chars
		if n > max {
			return b.String()[:keep] + "…", true
		}
	}
	return b.String(), false
}
