package stalwart

import (
	"context"
	"errors"
	"io"
	"slices"
	"strings"
	"testing"
	"time"
)

func TestPlainTextReadsTheHTMLOfAMailProgram(t *testing.T) {
	for in, want := range map[string]string{
		"<p>I am away.</p><p>Back on <b>Monday</b> &amp; Tuesday.</p>": "I am away.\nBack on Monday & Tuesday.",
		"<div>One<br>Two<br/>Three</div>":                              "One\nTwo\nThree",
		"No tags":                                                      "No tags",
		"<p>One</p>\n\n\n\n<p>Two</p>":                                 "One\n\nTwo",
	} {
		if got := plainText(in); got != want {
			t.Errorf("plainText(%q) = %q, want %q", in, got, want)
		}
	}
}

// testAutoresponder runs in TestRealServer, on a domain with the mailbox "info".
func testAutoresponder(ctx context.Context, t *testing.T, c *Client, domain string) {
	t.Helper()
	a, err := c.GetAutoresponder(ctx, domain, "info")
	if err != nil || a.Enabled || a.Text != "" || a.FilterScript != "" {
		t.Fatalf("a new mailbox: %+v, err %v", a, err)
	}
	if _, err := c.GetAutoresponder(ctx, domain, "nobody"); !errors.Is(err, ErrNoMailbox) {
		t.Fatalf("an address with no mailbox: %v", err)
	}
	if _, err := c.GetAutoresponder(ctx, "missing.example.com", "info"); !errors.Is(err, ErrNoMailbox) {
		t.Fatalf("a domain that the server does not have: %v", err)
	}
	// The filter rules of a mail program: the autoresponder stops them when it is on, and they
	// start again when it is off.
	account, err := c.MailAccount(ctx, domain, "info")
	if err != nil {
		t.Fatal(err)
	}
	const mailProgram = "require \"fileinto\";\nif header :contains \"subject\" \"offer\" { fileinto \"Junk\"; }\n"
	rules := createScript(ctx, t, c, account, "rules", mailProgram)
	if a, err := c.GetAutoresponder(ctx, domain, "info"); err != nil || a.FilterScript != "rules" || !a.FilterScriptRestarts {
		t.Fatalf("with filter rules: %+v, err %v", a, err)
	}
	start, end := time.Date(2026, 12, 20, 8, 0, 0, 0, time.UTC), time.Date(2027, 1, 4, 23, 59, 59, 0, time.UTC)
	want := Autoresponder{Enabled: true, Subject: `"Away" \ back soon`, Text: "Hello,\n\nI am away. Café \"; discard; \".\n\tAnn", StartsAt: start, EndsAt: end, FilterScript: "rules", FilterScriptRestarts: true}
	for range 2 {
		got, err := c.SetAutoresponder(ctx, domain, "info", want)
		if err != nil || got != want {
			t.Fatalf("set %+v, err %v", got, err)
		}
		if active, _ := activeScript(ctx, t, c, account); active != scriptID(ctx, t, c, account, vacationScript) {
			t.Fatalf("active %q", active)
		}
	}
	// Off, with no subject and no dates: the text stays for the next time.
	off := Autoresponder{Text: "Back soon.", FilterScript: "rules", FilterScriptRestarts: true}
	if got, err := c.SetAutoresponder(ctx, domain, "info", off); err != nil || got != off {
		t.Fatalf("off %+v, err %v", got, err)
	}
	if active, _ := activeScript(ctx, t, c, account); active != rules {
		t.Fatalf("active %q", active)
	}
	// Filter rules that the user stopped stay stopped.
	deactivate(ctx, t, c, account)
	if got, err := c.SetAutoresponder(ctx, domain, "info", Autoresponder{Text: "Back soon."}); err != nil || got != (Autoresponder{Text: "Back soon."}) {
		t.Fatalf("off with stopped rules %+v, err %v", got, err)
	}
	if active, _ := activeScript(ctx, t, c, account); active != "" {
		t.Fatalf("active %q", active)
	}
	// With two scripts, the agent does not know later which script the autoresponder stopped.
	// The answers tell that the rules do not start again.
	other := createScript(ctx, t, c, account, "other", mailProgram)
	if a, err := c.GetAutoresponder(ctx, domain, "info"); err != nil || a.FilterScript != "other" || a.FilterScriptRestarts {
		t.Fatalf("two scripts: %+v, err %v", a, err)
	}
	if got, err := c.SetAutoresponder(ctx, domain, "info", Autoresponder{Enabled: true, Text: "Away."}); err != nil || got != (Autoresponder{Enabled: true, Text: "Away.", FilterScript: "other"}) {
		t.Fatalf("on with two scripts %+v, err %v", got, err)
	}
	if got, err := c.SetAutoresponder(ctx, domain, "info", Autoresponder{Text: "Back."}); err != nil || got != (Autoresponder{Text: "Back."}) {
		t.Fatalf("off with two scripts %+v, err %v", got, err)
	}
	if active, _ := activeScript(ctx, t, c, account); active != "" {
		t.Fatalf("active %q", active)
	}
	removeScripts(ctx, t, c, account, rules, other)

	// The filter rules of the webmail include the autoresponder and do not stop. The webmail
	// writes its rules into the active script, so the name of the script is not important.
	webmail := strings.ReplaceAll(webmailScript, "offer */ now", "offer")
	filters := createScript(ctx, t, c, account, "bulwark", webmail)
	on := Autoresponder{Enabled: true, Text: "Away."}
	for range 2 {
		if got, err := c.SetAutoresponder(ctx, domain, "info", on); err != nil || got != on {
			t.Fatalf("on with the webmail %+v, err %v", got, err)
		}
		if active, text := activeScript(ctx, t, c, account); active != filters || !strings.Contains(text, vacationInclude) {
			t.Fatalf("active %q:\n%s", active, text)
		}
	}
	// With no script of the autoresponder, the include does nothing.
	if _, err := c.call(ctx, "SieveScript/set", object{"accountId": account, "destroy": []string{scriptID(ctx, t, c, account, vacationScript)}}); err != nil {
		t.Fatal(err)
	}
	if a, err := c.GetAutoresponder(ctx, domain, "info"); err != nil || a.Enabled {
		t.Fatalf("no script of the autoresponder: %+v, err %v", a, err)
	}
	if got, err := c.SetAutoresponder(ctx, domain, "info", Autoresponder{Text: "Back."}); err != nil || got != (Autoresponder{Text: "Back."}) {
		t.Fatalf("off with the webmail %+v, err %v", got, err)
	}
	if active, text := activeScript(ctx, t, c, account); active != filters || strings.Contains(text, "include :personal") || !strings.Contains(text, "# Rule: Offers") {
		t.Fatalf("active %q:\n%s", active, text)
	}
	removeScripts(ctx, t, c, account, filters)

	// Old filter rules of the webmail that are not active do not replace the active script.
	old := createScript(ctx, t, c, account, "filters", strings.ReplaceAll(webmail, "Offers", "Old"))
	program := createScript(ctx, t, c, account, "program", mailProgram)
	for _, step := range [][2]Autoresponder{{on, {Enabled: true, Text: "Away.", FilterScript: "program"}}, {{Text: "Back."}, {Text: "Back."}}} {
		if got, err := c.SetAutoresponder(ctx, domain, "info", step[0]); err != nil || got != step[1] {
			t.Fatalf("set %+v, err %v", got, err)
		}
	}
	if text := scriptText(ctx, t, c, account, "filters"); text != strings.ReplaceAll(webmail, "Offers", "Old") {
		t.Fatalf("the old rules changed:\n%s", text)
	}
	removeScripts(ctx, t, c, account, old, program)

	testFullMailbox(ctx, t, c, domain, webmail)
	if _, err := c.SetAutoresponder(ctx, domain, "info", Autoresponder{Enabled: true, Text: strings.Repeat("a", 4000)}); !errors.Is(err, ErrRefused) {
		t.Fatalf("a text that is too long: %v", err)
	}
	// The webmail can set only the HTML text.
	if _, err := c.call(ctx, "VacationResponse/set", object{"accountId": account, "update": object{singleton: object{"textBody": nil, "htmlBody": "<p>Away</p><p>Ann</p>"}}}); err != nil {
		t.Fatal(err)
	}
	if a, err := c.GetAutoresponder(ctx, domain, "info"); err != nil || a.Text != "Away\nAnn" {
		t.Fatalf("HTML only: %+v, err %v", a, err)
	}
}

// testFullMailbox sets the autoresponder of a mailbox that is full. The mail server does not
// change a Sieve script of a full mailbox.
func testFullMailbox(ctx context.Context, t *testing.T, c *Client, domain, webmail string) {
	t.Helper()
	const hash = "$2y$12$7mTVQ4oM0n0Nq8sK4q6sUeUj2r4cQwQy6u1p8bq3v2w1o0n9m8l7K"
	if err := c.SetMailbox(ctx, domain, "away", 1<<20, hash); err != nil {
		t.Fatal(err)
	}
	defer func() {
		if err := c.DeleteMailbox(ctx, domain, "away"); err != nil {
			t.Error(err)
		}
	}()
	account, err := c.MailAccount(ctx, domain, "away")
	if err != nil {
		t.Fatal(err)
	}
	filters := createScript(ctx, t, c, account, "filters", webmail)
	on := Autoresponder{Enabled: true, Text: "Away."}
	if got, err := c.SetAutoresponder(ctx, domain, "away", on); err != nil || got != on {
		t.Fatalf("on %+v, err %v", got, err)
	}
	message := "From: ann@example.org\r\nSubject: Large\r\n\r\n" + strings.Repeat("A large message.\r\n", 2000)
	blob, err := c.Upload(ctx, account, strings.NewReader(message), int64(len(message)))
	if err != nil {
		t.Fatal(err)
	}
	folders, err := c.Folders(ctx, account)
	if err != nil {
		t.Fatal(err)
	}
	inbox := folders[slices.IndexFunc(folders, func(f Folder) bool { return f.Role == "inbox" })].ID
	if refused, err := c.ImportEmails(ctx, account, []Email{{BlobID: blob, Folders: []string{inbox}}}); err != nil || len(refused) != 0 {
		t.Fatalf("import: %v, err %v", refused, err)
	}
	quota := func(bytes int64) {
		t.Helper()
		if err := c.SetMailbox(ctx, domain, "away", bytes, ""); err != nil {
			t.Fatal(err)
		}
	}
	quota(1000)
	// The agent cannot remove the include: the autoresponder stops with its last day.
	_, err = c.SetAutoresponder(ctx, domain, "away", Autoresponder{Text: "Back."})
	if !errors.Is(err, ErrFiltersNotChanged) || !strings.Contains(err.Error(), "the mailbox is full. The autoresponder does not answer") {
		t.Fatalf("off with a full mailbox: %v", err)
	}
	if a, err := c.GetAutoresponder(ctx, domain, "away"); err != nil || !a.Enabled || a.EndsAt.IsZero() || a.EndsAt.After(time.Now()) {
		t.Fatalf("after off with a full mailbox: %+v, err %v", a, err)
	}
	quota(1 << 20)
	if got, err := c.SetAutoresponder(ctx, domain, "away", Autoresponder{Text: "Back."}); err != nil || got != (Autoresponder{Text: "Back."}) {
		t.Fatalf("off %+v, err %v", got, err)
	}
	// The agent cannot add the include: the autoresponder stays off, and the filter rules
	// continue.
	quota(1000)
	_, err = c.SetAutoresponder(ctx, domain, "away", on)
	if !errors.Is(err, ErrFiltersNotChanged) || !strings.Contains(err.Error(), "the mailbox is full. The autoresponder is off") {
		t.Fatalf("on with a full mailbox: %v", err)
	}
	if a, err := c.GetAutoresponder(ctx, domain, "away"); err != nil || a.Enabled || a.FilterScript != "" {
		t.Fatalf("after on with a full mailbox: %+v, err %v", a, err)
	}
	if active, text := activeScript(ctx, t, c, account); active != filters || strings.Contains(text, vacationInclude) {
		t.Fatalf("active %q:\n%s", active, text)
	}
	// Filter rules of the webmail that a different program stopped start again, with the
	// include, also with a full mailbox: the include is there already.
	quota(1 << 20)
	if got, err := c.SetAutoresponder(ctx, domain, "away", on); err != nil || got != on {
		t.Fatalf("on %+v, err %v", got, err)
	}
	if _, err := c.call(ctx, "VacationResponse/set", object{"accountId": account, "update": object{singleton: object{"isEnabled": true}}}); err != nil {
		t.Fatal(err)
	}
	if a, err := c.GetAutoresponder(ctx, domain, "away"); err != nil || !a.Enabled || a.FilterScript != "filters" || !a.FilterScriptRestarts {
		t.Fatalf("stopped by a different program: %+v, err %v", a, err)
	}
	quota(1000)
	if got, err := c.SetAutoresponder(ctx, domain, "away", on); err != nil || got != on {
		t.Fatalf("on again %+v, err %v", got, err)
	}
	if active, text := activeScript(ctx, t, c, account); active != filters || !strings.Contains(text, vacationInclude) {
		t.Fatalf("active %q:\n%s", active, text)
	}
	quota(1 << 20)
	if got, err := c.SetAutoresponder(ctx, domain, "away", Autoresponder{Text: "Back."}); err != nil || got != (Autoresponder{Text: "Back."}) {
		t.Fatalf("off %+v, err %v", got, err)
	}
	removeScripts(ctx, t, c, account, filters)
}

// createScript makes an active Sieve script, and gives its ID.
func createScript(ctx context.Context, t *testing.T, c *Client, account, name, script string) string {
	t.Helper()
	blob, err := c.upload(ctx, account, "application/sieve", strings.NewReader(script), int64(len(script)))
	if err != nil {
		t.Fatal(err)
	}
	result, err := c.call(ctx, "SieveScript/set", object{"accountId": account, "create": object{"f": object{"name": name, "blobId": blob}}, "onSuccessActivateScript": "#f"})
	if err != nil {
		t.Fatal(err)
	}
	created, _ := result["created"].(object)
	f, _ := created["f"].(object)
	id, _ := f["id"].(string)
	if id == "" {
		t.Fatalf("the script %s: %v", name, result)
	}
	return id
}

// activeScript gives the ID and the text of the active Sieve script.
func activeScript(ctx context.Context, t *testing.T, c *Client, account string) (string, string) {
	t.Helper()
	scripts, err := c.sieveScripts(ctx, account)
	if err != nil {
		t.Fatal(err)
	}
	for _, s := range scripts {
		if s.active {
			body, err := c.openBlob(ctx, account, s.blobID, s.name+".sieve")
			if err != nil {
				t.Fatal(err)
			}
			defer body.Close()
			raw, _ := io.ReadAll(body)
			return s.id, string(raw)
		}
	}
	return "", ""
}

// scriptID gives the ID of the Sieve script name, or "".
func scriptID(ctx context.Context, t *testing.T, c *Client, account, name string) string {
	t.Helper()
	scripts, err := c.sieveScripts(ctx, account)
	if err != nil {
		t.Fatal(err)
	}
	for _, s := range scripts {
		if s.name == name {
			return s.id
		}
	}
	return ""
}

// scriptText gives the text of the Sieve script name.
func scriptText(ctx context.Context, t *testing.T, c *Client, account, name string) string {
	t.Helper()
	scripts, err := c.sieveScripts(ctx, account)
	if err != nil {
		t.Fatal(err)
	}
	for _, s := range scripts {
		if s.name == name {
			body, err := c.openBlob(ctx, account, s.blobID, s.name+".sieve")
			if err != nil {
				t.Fatal(err)
			}
			defer body.Close()
			raw, _ := io.ReadAll(body)
			return string(raw)
		}
	}
	t.Fatalf("no script %s", name)
	return ""
}

// deactivate stops the active Sieve script.
func deactivate(ctx context.Context, t *testing.T, c *Client, account string) {
	t.Helper()
	if _, err := c.call(ctx, "SieveScript/set", object{"accountId": account, "onSuccessDeactivateScript": true}); err != nil {
		t.Fatal(err)
	}
}

// removeScripts removes Sieve scripts.
func removeScripts(ctx context.Context, t *testing.T, c *Client, account string, ids ...string) {
	t.Helper()
	deactivate(ctx, t, c, account)
	if result, err := c.call(ctx, "SieveScript/set", object{"accountId": account, "destroy": ids}); err != nil || len(result["destroyed"].([]any)) != len(ids) {
		t.Fatalf("destroy %v, err %v", result, err)
	}
}
