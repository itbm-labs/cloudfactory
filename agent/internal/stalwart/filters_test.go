package stalwart

import (
	"strings"
	"testing"
)

// webmailScript is a script of the filter rules of the webmail (Bulwark 1.21), as the webmail
// writes it with the autoresponder off.
const webmailScript = `/* @metadata:begin
{"version":1,"rules":[{"id":"r1","name":"Offers","enabled":true,"matchType":"all","conditions":[{"field":"subject","comparator":"contains","value":"offer */ now"}],"actions":[{"type":"move","value":"Junk"}],"stopProcessing":false}]}
@metadata:end */

require ["fileinto"];

# Rule: Offers
if header :contains "Subject" "offer */ now" {
    fileinto "Junk";
}`

func TestTheFilterRulesOfTheWebmailIncludeTheAutoresponder(t *testing.T) {
	script := strings.Replace(webmailScript, `"offer */ now"}]`, `"offer *\/ now"}]`, 1)
	f, ok := parseFilters(script)
	if !ok || f.includesVacation() {
		t.Fatalf("parse: %v, includes %v", ok, f != nil && f.includesVacation())
	}
	if same, _ := f.withVacation(false); same != script {
		t.Errorf("off changes the script:\n%s", same)
	}
	on, err := f.withVacation(true)
	if err != nil {
		t.Fatal(err)
	}
	want := `{"includeVacation":true,"rules":[{"id":"r1","name":"Offers","enabled":true,"matchType":"all","conditions":[{"field":"subject","comparator":"contains","value":"offer *\/ now"}],"actions":[{"type":"move","value":"Junk"}],"stopProcessing":false}],"version":1}
@metadata:end */

require ["fileinto", "include"];

# Vacation auto-reply
include :personal :optional "vacation";

# Rule: Offers`
	if !strings.Contains(on, want) || strings.Contains(on[:strings.Index(on, metadataEnd)], "*/") {
		t.Fatalf("on:\n%s", on)
	}
	g, ok := parseFilters(on)
	if !ok || !g.includesVacation() {
		t.Fatalf("the script with the include: %v", ok)
	}
	if same, _ := g.withVacation(true); same != on {
		t.Errorf("on changes the script again:\n%s", same)
	}
	off, _ := g.withVacation(false)
	h, _ := parseFilters(off)
	if strings.Contains(off, "vacation") || strings.Contains(off, "includeVacation") || h == nil || h.includesVacation() {
		t.Fatalf("off:\n%s", off)
	}
	if !strings.Contains(off, "@metadata:end */\n\nrequire [\"fileinto\", \"include\"];\n\n# Rule: Offers\n") {
		t.Errorf("off:\n%s", off)
	}

	// The webmail writes the include in a condition when the autoresponder answers only some
	// senders.
	audience := strings.Replace(webmailScript, `"version":1,`, `"version":2,"vacationAudience":{"only":"external","domains":["acme.example.com","a\"b"]},`, 1)
	f, _ = parseFilters(audience)
	on, _ = f.withVacation(true)
	want = `require ["envelope", "fileinto", "include"];

# Vacation auto-reply
if not envelope :domain :is "from" ["acme.example.com", "a\"b"] {
    include :personal :optional "vacation";
}

# Rule: Offers`
	if !strings.Contains(on, want) {
		t.Fatalf("audience:\n%s", on)
	}
	g, _ = parseFilters(on)
	if !g.includesVacation() {
		t.Fatal("the include in a condition")
	}
	if off, _ := g.withVacation(false); strings.Contains(off, "vacation\"") || strings.Contains(off, "envelope :domain") {
		t.Fatalf("audience off:\n%s", off)
	}

	// With no require command, the include gets one.
	f, _ = parseFilters("/* @metadata:begin\n{\"version\":1,\"rules\":[]}\n@metadata:end */\n")
	if on, _ := f.withVacation(true); !strings.HasSuffix(on, "@metadata:end */\n\nrequire [\"include\"];\n\n# Vacation auto-reply\ninclude :personal :optional \"vacation\";") {
		t.Fatalf("no require:\n%q", on)
	}

	// Only the include of the webmail changes. A rule of the user that includes the
	// autoresponder, and the answer that the webmail writes itself, stay.
	own := webmailScript + `

# --- External rules (managed outside Bulwark) ---
if header :contains "X-Team" "support" {
    include :personal :optional "vacation";
}

# Vacation auto-reply
vacation "Away.";`
	f, _ = parseFilters(own)
	if f.includesVacation() {
		t.Fatal("a rule of the user is the include of the webmail")
	}
	if same, _ := f.withVacation(false); same != own {
		t.Errorf("off changes the rules of the user:\n%s", same)
	}
	on, _ = f.withVacation(true)
	g, _ = parseFilters(on)
	off, _ = g.withVacation(false)
	if !g.includesVacation() || strings.Count(on, vacationInclude) != 2 || !strings.HasSuffix(off, strings.TrimPrefix(own, webmailScript)) || strings.Count(off, vacationInclude) != 1 {
		t.Fatalf("on:\n%s\noff:\n%s", on, off)
	}

	// The flag with no include, or the include with no flag, is not on. Each one goes when the
	// autoresponder is off.
	flagOnly := strings.Replace(webmailScript, `{"version":1,`, `{"includeVacation":true,"version":1,`, 1)
	f, _ = parseFilters(flagOnly)
	if off, _ := f.withVacation(false); f.includesVacation() || strings.Contains(off, "includeVacation") {
		t.Errorf("the flag only:\n%s", off)
	}
	includeOnly := strings.Replace(webmailScript, "require [\"fileinto\"];\n", "require [\"fileinto\", \"include\"];\n\n# Vacation auto-reply\ninclude :personal :optional \"vacation\";\n", 1)
	f, _ = parseFilters(includeOnly)
	if off, _ := f.withVacation(false); f.includesVacation() || strings.Contains(off, "Vacation auto-reply") {
		t.Errorf("the include only:\n%s", off)
	}
	if on, _ := f.withVacation(true); strings.Count(on, vacationInclude) != 1 {
		t.Errorf("the include only, on:\n%s", on)
	}

	for _, other := range []string{
		"require \"fileinto\";\nif header :contains \"subject\" \"offer\" { fileinto \"Junk\"; }\n",
		"# A comment\n/* @metadata:begin\n{}\n@metadata:end */\n",
		"/* @metadata:begin\nnot JSON\n@metadata:end */\n",
		"/* @metadata:begin\n{\"version\":1}\n",
		"/* @metadata:begin\nnull\n@metadata:end */\n",
	} {
		if _, ok := parseFilters(other); ok {
			t.Errorf("a script of the webmail: %q", other)
		}
	}
}
