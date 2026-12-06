package stalwart

import (
	"context"
	"errors"
	"fmt"
	"html"
	"io"
	"regexp"
	"strings"
	"time"
)

// ErrRefused is the error of an autoresponder that the mail server did not accept, for
// example a text that is too long.
var ErrRefused = errors.New("the mail server refused the autoresponder")

// vacationScript is the name of the Sieve script that the mail server makes from the
// autoresponder (JMAP VacationResponse).
const vacationScript = "vacation"

// Autoresponder is the autoresponder of a mailbox (JMAP VacationResponse). The mail server
// makes a Sieve script from it, and runs the script for each new message.
type Autoresponder struct {
	Enabled bool
	// Empty: the subject is "Auto:" and the subject of the message.
	Subject string
	Text    string
	// Zero: no start, or no end.
	StartsAt, EndsAt time.Time
	// FilterScript is the name of the Sieve script with the filter rules of the mailbox that
	// stop while the autoresponder is on, for example a script of a mail program: the active
	// script while the autoresponder is off, or the script that it stopped. The mail server runs
	// one script for each mailbox. The filter rules of the webmail do not stop: they include
	// the autoresponder (filters.go).
	FilterScript string
	// FilterScriptRestarts is true when FilterScript becomes active again when
	// SetAutoresponder turns off the autoresponder.
	FilterScriptRestarts bool
}

// GetAutoresponder gives the autoresponder of a mailbox.
func (c *Client) GetAutoresponder(ctx context.Context, domain, localPart string) (Autoresponder, error) {
	account, err := c.MailAccount(ctx, domain, localPart)
	if err != nil {
		return Autoresponder{}, err
	}
	return c.autoresponder(ctx, account)
}

func (c *Client) autoresponder(ctx context.Context, account string) (Autoresponder, error) {
	result, err := c.call(ctx, "VacationResponse/get", object{"accountId": account, "ids": []string{singleton}})
	if err != nil {
		return Autoresponder{}, err
	}
	list, _ := result["list"].([]any)
	var v object
	if len(list) == 1 {
		v, _ = list[0].(object)
	}
	if v == nil {
		return Autoresponder{}, fmt.Errorf("mail server: VacationResponse/get gave no autoresponder: %v", result)
	}
	a := Autoresponder{}
	a.Enabled, _ = v["isEnabled"].(bool)
	a.Subject, _ = v["subject"].(string)
	a.Text, _ = v["textBody"].(string)
	if htmlBody, _ := v["htmlBody"].(string); a.Text == "" && htmlBody != "" {
		// A mail program can set only the HTML text.
		a.Text = plainText(htmlBody)
	}
	for field, t := range map[string]*time.Time{"fromDate": &a.StartsAt, "toDate": &a.EndsAt} {
		if s, ok := v[field].(string); ok && s != "" {
			if *t, err = time.Parse(time.RFC3339, s); err != nil {
				return Autoresponder{}, fmt.Errorf("mail server: the autoresponder has the date %q: %w", s, err)
			}
		}
	}
	m, err := c.mailboxScripts(ctx, account)
	if err != nil {
		return Autoresponder{}, err
	}
	switch {
	case m.webmail != nil && m.rules.active:
		// The mail server reports the autoresponder as off, because its script is not the
		// active script.
		if m.webmail.includesVacation() && m.vacation != nil {
			a.Enabled = true
		}
	case m.rules != nil:
		a.FilterScript, a.FilterScriptRestarts = m.rules.name, m.restarts
	}
	return a, nil
}

// sieveScript is a Sieve script of a mailbox.
type sieveScript struct {
	id, name, blobID string
	active           bool
}

// sieveScripts gives the Sieve scripts of a mailbox.
func (c *Client) sieveScripts(ctx context.Context, account string) ([]sieveScript, error) {
	result, err := c.call(ctx, "SieveScript/get", object{"accountId": account, "properties": []string{"id", "name", "isActive", "blobId"}})
	if err != nil {
		return nil, err
	}
	list, _ := result["list"].([]any)
	var out []sieveScript
	for _, item := range list {
		o, _ := item.(object)
		s := sieveScript{active: o["isActive"] == true}
		s.id, _ = o["id"].(string)
		s.name, _ = o["name"].(string)
		s.blobID, _ = o["blobId"].(string)
		out = append(out, s)
	}
	return out, nil
}

// mailboxScripts are the Sieve scripts of a mailbox, as the agent finds them before a change of
// the autoresponder.
type mailboxScripts struct {
	// vacation is the script of the autoresponder, or nil.
	vacation *sieveScript
	// rules is the script of the filter rules that the agent keeps: the active script, or the
	// script that the autoresponder stopped. The agent knows the stopped script only when the
	// mailbox has one script that is not the script of the autoresponder. Nil: no such script.
	rules *sieveScript
	// webmail is the content of rules when the webmail made it, or nil.
	webmail *webmailFilters
	// restarts is true when the agent makes rules active again when the autoresponder goes
	// off: the mailbox has no other script.
	restarts bool
}

// mailboxScripts gives the Sieve scripts of a mailbox.
func (c *Client) mailboxScripts(ctx context.Context, account string) (mailboxScripts, error) {
	list, err := c.sieveScripts(ctx, account)
	if err != nil {
		return mailboxScripts{}, err
	}
	var m mailboxScripts
	var others []*sieveScript
	for i := range list {
		s := &list[i]
		if s.name == vacationScript {
			m.vacation = s
			continue
		}
		others = append(others, s)
		if s.active {
			m.rules = s
		}
	}
	m.restarts = len(others) == 1
	if m.rules == nil && m.vacation != nil && m.vacation.active && m.restarts {
		m.rules = others[0]
	}
	if m.rules != nil {
		m.webmail, err = c.webmailFilters(ctx, account, *m.rules)
	}
	return m, err
}

// maxScript is the largest Sieve script that the agent reads.
const maxScript = 1 << 20

// webmailFilters gives the filter rules of the webmail, or nil for a different script.
func (c *Client) webmailFilters(ctx context.Context, account string, s sieveScript) (*webmailFilters, error) {
	if s.blobID == "" {
		return nil, nil
	}
	body, err := c.openBlob(ctx, account, s.blobID, s.name+".sieve")
	if errors.Is(err, errNoBlob) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	defer body.Close()
	raw, err := io.ReadAll(io.LimitReader(body, maxScript+1))
	if err != nil {
		return nil, err
	}
	if len(raw) > maxScript {
		return nil, nil
	}
	f, _ := parseFilters(string(raw))
	return f, nil
}

// writeFilters adds the include of the autoresponder to the filter rules of the webmail, or
// removes it. It does nothing when the script is already so.
func (c *Client) writeFilters(ctx context.Context, account string, m mailboxScripts, on bool) error {
	script, err := m.webmail.withVacation(on)
	if err != nil || script == m.webmail.text {
		return err
	}
	blob, err := c.upload(ctx, account, "application/sieve", strings.NewReader(script), int64(len(script)))
	if err != nil {
		return err
	}
	return c.updateScript(ctx, account, m.rules.id, object{"update": object{m.rules.id: object{"blobId": blob}}})
}

// activateScript makes a Sieve script active. The active script stops.
func (c *Client) activateScript(ctx context.Context, account, id string) error {
	return c.updateScript(ctx, account, id, object{"onSuccessActivateScript": id})
}

// updateScript sends a change of the Sieve script id.
func (c *Client) updateScript(ctx context.Context, account, id string, args object) error {
	args["accountId"] = account
	result, err := c.call(ctx, "SieveScript/set", args)
	if err != nil {
		return err
	}
	if failed, _ := result["notUpdated"].(object); failed[id] != nil {
		return setError("SieveScript/set", failed[id])
	}
	return nil
}

// SetAutoresponder sets the autoresponder of a mailbox, and gives it as the mail server has
// it. The autoresponder gets only the plain text: the HTML text of a mail program goes.
// FilterScript and FilterScriptRestarts are not used.
//
// The mail server runs one Sieve script for each mailbox. The agent keeps the filter rules of
// the mailbox (mailboxScripts.rules):
//
//   - The filter rules of the webmail stay active and include the autoresponder, as the
//     webmail does it. The script of the autoresponder never becomes active.
//   - Other filter rules stop while the autoresponder is on: the mail server makes the script
//     of the autoresponder active. When the autoresponder goes off, the agent makes the rules
//     active again.
//
// Each step leaves the mailbox in a state from which the next request continues. First the
// stopped rules become active again, then the autoresponder gets its texts, and last the
// include changes. When the mail server refuses the change of the include, for example for a
// full mailbox, the error is ErrFiltersNotChanged: "on" leaves the autoresponder off, and "off"
// sets the last day of the autoresponder to now.
func (c *Client) SetAutoresponder(ctx context.Context, domain, localPart string, a Autoresponder) (Autoresponder, error) {
	account, err := c.MailAccount(ctx, domain, localPart)
	if err != nil {
		return Autoresponder{}, err
	}
	m, err := c.mailboxScripts(ctx, account)
	if err != nil {
		return Autoresponder{}, err
	}
	if a.Enabled && m.webmail == nil {
		// The filter rules stop. The answer names them also when the agent cannot find them
		// later, with more than one script.
		if err := c.setVacation(ctx, account, a); err != nil {
			return Autoresponder{}, err
		}
		got, err := c.autoresponder(ctx, account)
		if err == nil && m.rules != nil && m.rules.active {
			got.FilterScript, got.FilterScriptRestarts = m.rules.name, m.restarts
		}
		return got, err
	}
	if m.rules != nil && !m.rules.active {
		// The autoresponder stopped the rules. The active rules stop the autoresponder, or
		// include it.
		if err := c.activateScript(ctx, account, m.rules.id); err != nil {
			return Autoresponder{}, fmt.Errorf("the filter rules of the mailbox: %w", err)
		}
	}
	on := a.Enabled
	if m.webmail != nil {
		// The included autoresponder has the texts before the include starts.
		a.Enabled = false
		if on {
			if err := c.setVacation(ctx, account, a); err != nil {
				return Autoresponder{}, err
			}
		}
		if err := c.writeFilters(ctx, account, m, on); err != nil {
			return Autoresponder{}, c.filtersError(ctx, account, a, on, err)
		}
	}
	if !on || m.webmail == nil {
		if err := c.setVacation(ctx, account, a); err != nil {
			return Autoresponder{}, err
		}
	}
	return c.autoresponder(ctx, account)
}

// ErrFiltersNotChanged is the error when the mail server did not add or remove the include of
// the autoresponder in the filter rules of the webmail.
var ErrFiltersNotChanged = errors.New("the mail server did not change the filter rules of the mailbox")

// filtersError gives the error of a change of the include that failed. When the mail server
// refused to remove the include, the last day of the autoresponder becomes now: the mail server
// makes the script of the autoresponder again, with no answer after this time, and this needs
// no space in the mailbox.
func (c *Client) filtersError(ctx context.Context, account string, a Autoresponder, on bool, cause error) error {
	var e *SetError
	if !errors.As(cause, &e) {
		return fmt.Errorf("the filter rules of the mailbox: %w", cause)
	}
	verb := map[bool]string{true: "on", false: "off"}[on]
	reason, then := "the mail server refused the change", "Turn "+verb+" the autoresponder again"
	if e.Type == "overQuota" {
		reason, then = "the mailbox is full", "Make space in the mailbox, and then turn "+verb+" the autoresponder again"
	}
	if on {
		return fmt.Errorf("%w: %s. The autoresponder is off. %s", ErrFiltersNotChanged, reason, then)
	}
	a.StartsAt, a.EndsAt = time.Time{}, time.Now().Add(-time.Second)
	if err := c.setVacation(ctx, account, a); err != nil {
		return fmt.Errorf("the filter rules of the mailbox: %w", cause)
	}
	return fmt.Errorf("%w: %s. The autoresponder does not answer, because its last day is now. %s", ErrFiltersNotChanged, reason, then)
}

// setVacation sets the autoresponder (JMAP VacationResponse).
func (c *Client) setVacation(ctx context.Context, account string, a Autoresponder) error {
	date := func(t time.Time) any {
		if t.IsZero() {
			return nil
		}
		return t.UTC().Format(time.RFC3339)
	}
	text := func(s string) any {
		if s == "" {
			return nil
		}
		return s
	}
	result, err := c.call(ctx, "VacationResponse/set", object{"accountId": account, "update": object{singleton: object{
		"isEnabled": a.Enabled,
		"subject":   text(a.Subject),
		"textBody":  text(a.Text),
		"htmlBody":  nil,
		"fromDate":  date(a.StartsAt),
		"toDate":    date(a.EndsAt),
	}}})
	if err != nil {
		return err
	}
	if failed, _ := result["notUpdated"].(object); failed[singleton] != nil {
		e := setError("VacationResponse/set", failed[singleton])
		if e.Type == "invalidProperties" {
			return fmt.Errorf("%w: %s", ErrRefused, e.Detail)
		}
		return e
	}
	return nil
}

var (
	htmlBreak = regexp.MustCompile(`(?i)<br\s*/?>|</(p|div|li|h[1-6]|tr)>`)
	htmlTag   = regexp.MustCompile(`<[^>]*>`)
	blankRuns = regexp.MustCompile(`\n{3,}`)
)

// plainText gives the text of an HTML text, with a line break for each paragraph.
func plainText(s string) string {
	s = htmlBreak.ReplaceAllString(s, "\n")
	s = htmlTag.ReplaceAllString(s, "")
	s = html.UnescapeString(s)
	lines := strings.Split(strings.ReplaceAll(s, "\r\n", "\n"), "\n")
	for i, line := range lines {
		lines[i] = strings.TrimSpace(line)
	}
	return strings.TrimSpace(blankRuns.ReplaceAllString(strings.Join(lines, "\n"), "\n\n"))
}
