package stalwart

import (
	"bytes"
	"encoding/json"
	"maps"
	"regexp"
	"slices"
	"strconv"
	"strings"
)

// The filter rules of the webmail (Bulwark) are a Sieve script that starts with the rules as
// JSON between "/* @metadata:begin" and "@metadata:end */". The webmail makes the Sieve
// commands from that JSON. It writes the rules into the active script of the mailbox, or into
// a new script "filters" when the mailbox has no script.
//
// The mail server runs one active script for each mailbox, and the autoresponder is the script
// "vacation". When the autoresponder is on, the webmail keeps its script active and includes
// the script of the autoresponder (RFC 6609): "includeVacation" in the JSON, and the comment
// "# Vacation auto-reply" and the command `include :personal :optional "vacation";` after the
// require command. The agent does the same (Client.SetAutoresponder), so the filter rules do
// not stop.

const (
	metadataBegin = "/* @metadata:begin"
	metadataEnd   = "@metadata:end */"
	// vacationComment is the comment of the webmail before the include.
	vacationComment = "# Vacation auto-reply"
	vacationInclude = `include :personal :optional "` + vacationScript + `";`
)

var (
	// requireLine is the require command that the webmail writes: one line, with each
	// extension in quotes.
	requireLine = regexp.MustCompile(`^require \[((?:"[^"\\]*"(?:, )?)*)\];$`)
	// audienceLine is the condition of the webmail around the include when the autoresponder
	// answers only the senders of some domains, or only the other senders.
	audienceLine = regexp.MustCompile(`^if (not )?envelope :domain :is "from" \[.*\] \{$`)
)

// webmailFilters is a script of the filter rules of the webmail.
type webmailFilters struct {
	// metadata are the fields of the JSON. Each value keeps the text of the webmail.
	metadata map[string]json.RawMessage
	// head is the text before the JSON, and body the text after the end of the JSON.
	head, body string
	// text is the full script.
	text string
}

// parseFilters reads a script of the webmail. It reports false for a different script, for
// example a script of a mail program.
func parseFilters(script string) (*webmailFilters, bool) {
	start := strings.Index(script, metadataBegin)
	if start < 0 || strings.TrimSpace(script[:start]) != "" {
		return nil, false
	}
	rest := script[start+len(metadataBegin):]
	end := strings.Index(rest, metadataEnd)
	if end < 0 {
		return nil, false
	}
	f := &webmailFilters{head: script[:start], body: rest[end+len(metadataEnd):], text: script}
	if json.Unmarshal([]byte(rest[:end]), &f.metadata) != nil || f.metadata == nil {
		return nil, false
	}
	return f, true
}

// flag reports whether the JSON has "includeVacation": true.
func (f *webmailFilters) flag() bool {
	var on bool
	_ = json.Unmarshal(f.metadata["includeVacation"], &on)
	return on
}

// includesVacation reports whether the script includes the script of the autoresponder.
func (f *webmailFilters) includesVacation() bool {
	_, _, found := includeBlock(lines(f.body))
	return f.flag() && found
}

// withVacation gives the script with or without the include of the autoresponder. A script
// that is already so does not change. Only the include that the webmail writes changes: an
// include in a rule of the user stays.
func (f *webmailFilters) withVacation(on bool) (string, error) {
	body := lines(f.body)
	from, to, found := includeBlock(body)
	_, key := f.metadata["includeVacation"]
	if on && f.flag() && found || !on && !key && !found {
		return f.text, nil
	}
	if found {
		body = slices.Delete(body, from, to)
	}
	metadata := maps.Clone(f.metadata)
	if on {
		metadata["includeVacation"] = json.RawMessage("true")
		body = addInclude(body, metadata["vacationAudience"])
	} else {
		delete(metadata, "includeVacation")
	}
	var b bytes.Buffer
	enc := json.NewEncoder(&b)
	enc.SetEscapeHTML(false)
	if err := enc.Encode(metadata); err != nil {
		return "", err
	}
	// The JSON is in a comment: the webmail writes "*/" as "*\/" in its texts.
	text := strings.ReplaceAll(strings.TrimSpace(b.String()), "*/", `*\/`)
	return f.head + metadataBegin + "\n" + text + "\n" + metadataEnd + strings.Join(body, "\n"), nil
}

func lines(s string) []string {
	return strings.Split(strings.ReplaceAll(s, "\r\n", "\n"), "\n")
}

// includeBlock finds the include that the webmail writes: the comment, and then the include
// or the condition of the webmail with the include. The block starts at the empty line
// before the comment, when there is one.
func includeBlock(body []string) (from, to int, found bool) {
	for i, line := range body {
		if line != vacationComment {
			continue
		}
		next := body[i+1:]
		switch {
		case len(next) > 0 && next[0] == vacationInclude:
			to = i + 2
		case len(next) > 2 && audienceLine.MatchString(next[0]) && next[1] == "    "+vacationInclude && next[2] == "}":
			to = i + 4
		default:
			continue
		}
		from = i
		if from > 0 && body[from-1] == "" {
			from--
		}
		return from, to, true
	}
	return 0, 0, false
}

// addInclude adds the include of the autoresponder after the require command, as the webmail
// does. audience is the "vacationAudience" of the webmail: the autoresponder answers only the
// senders of these domains, or only the other senders.
func addInclude(body []string, audience json.RawMessage) []string {
	var a struct {
		Only    string   `json:"only"`
		Domains []string `json:"domains"`
	}
	block := []string{"", vacationComment, vacationInclude}
	need := []string{"include"}
	if json.Unmarshal(audience, &a) == nil && len(a.Domains) > 0 {
		quoted := make([]string, len(a.Domains))
		for i, d := range a.Domains {
			quoted[i] = sieveString(d)
		}
		not := ""
		if a.Only == "external" {
			not = "not "
		}
		block = []string{"", vacationComment, "if " + not + `envelope :domain :is "from" [` + strings.Join(quoted, ", ") + "] {", "    " + vacationInclude, "}"}
		need = append(need, "envelope")
	}
	for i, line := range body {
		m := requireLine.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		var have []string
		for _, ext := range strings.Split(m[1], ", ") {
			if ext != "" {
				have = append(have, ext)
			}
		}
		for _, ext := range need {
			if q := strconv.Quote(ext); !slices.Contains(have, q) {
				have = append(have, q)
			}
		}
		slices.Sort(have)
		body[i] = "require [" + strings.Join(have, ", ") + "];"
		return slices.Insert(body, i+1, block...)
	}
	// No require command: the webmail writes it after the JSON and an empty line.
	quoted := make([]string, len(need))
	for i, ext := range need {
		quoted[i] = strconv.Quote(ext)
	}
	slices.Sort(quoted)
	at := min(2, len(body))
	return slices.Insert(body, at, append([]string{"require [" + strings.Join(quoted, ", ") + "];"}, block...)...)
}

// sieveString gives a text as a quoted string of Sieve.
func sieveString(s string) string {
	return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`).Replace(s) + `"`
}
