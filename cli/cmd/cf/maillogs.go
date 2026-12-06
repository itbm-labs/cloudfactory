package main

import (
	"context"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"time"
)

// The delivery log of a mail server: one entry for each step of a message. The owner of a mail
// domain sees only the entries of the domain. An administrator can search a full mail server.

// mailLogStatuses are the states of an entry, in the order of the panel.
var mailLogStatuses = []string{"accepted", "delivered", "junk", "deferred", "bounced", "refused"}

// mailLogEntry is one step of the delivery of a message, as the panel API gives it.
type mailLogEntry struct {
	At         string   `json:"at"`
	Status     string   `json:"status"`
	Event      string   `json:"event"`
	QueueID    *string  `json:"queueId"`
	Sender     string   `json:"sender"`
	Recipients []string `json:"recipients"`
	Account    *string  `json:"account"`
	Remote     *string  `json:"remote"`
	Code       *int     `json:"code"`
	Detail     string   `json:"detail"`
	Size       *int64   `json:"size"`
}

// mailLogResult is a page of a search in the delivery log. Partial is true when a mail server
// of a cluster did not answer.
type mailLogResult struct {
	Entries    []mailLogEntry `json:"entries"`
	Next       *string        `json:"next"`
	ReadBackTo *string        `json:"readBackTo"`
	Partial    bool           `json:"partial"`
}

// mailLogs searches the delivery log of a mail domain: "cf mail logs DOMAIN".
func (a *app) mailLogs(ctx context.Context, domain string, args []string) error {
	d, err := a.mailDomain(ctx, domain)
	if err != nil {
		return err
	}
	return a.searchMailLogs(ctx, fmt.Sprintf("/mail/domains/%v/logs", d["id"]), false, args)
}

// searchMailLogs searches the delivery log of a mail domain, or of a mail server (with the
// option --domain). It reads the pages of the API until it has the number of entries, and
// shows the oldest entry first, as a log file does.
func (a *app) searchMailLogs(ctx context.Context, path string, domains bool, args []string) error {
	fs := flag.NewFlagSet("mail-logs", flag.ContinueOnError)
	fs.SetOutput(a.err)
	domain := new(string)
	if domains {
		domain = fs.String("domain", "", "only the entries of this mail domain")
	}
	address := fs.String("address", "", "the entries that have this address as the sender, the mailbox or a recipient")
	status := fs.String("status", "", "accepted, delivered, junk, deferred, bounced or refused, with commas between them")
	search := fs.String("search", "", `the words that each entry must have. "-word" is a word that the entry must not have`)
	since := fs.String("since", "", "a duration such as 15m, 2h or 7d, or a time such as 2026-11-14T09:00:00Z")
	until := fs.String("until", "", "a time such as 2026-11-14T10:00:00Z")
	limit := fs.Int("limit", 100, fmt.Sprintf("the number of entries, at most %d", maxLogEntries))
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("unexpected argument %q: give the words of the search with --search", fs.Arg(0))
	}
	if *limit < 1 || *limit > maxLogEntries {
		return fmt.Errorf("--limit must be from 1 to %d", maxLogEntries)
	}
	statuses, err := mailLogStatusList(*status)
	if err != nil {
		return err
	}
	q := url.Values{}
	for key, value := range map[string]string{"domain": strings.ToLower(*domain), "address": strings.ToLower(*address), "status": statuses, "q": *search} {
		if v := strings.TrimSpace(value); v != "" {
			q.Set(key, v)
		}
	}
	for key, value := range map[string]string{"from": *since, "to": *until} {
		if value == "" {
			continue
		}
		t, err := logTime(value, time.Now())
		if err != nil {
			return fmt.Errorf("--%s: %w", map[string]string{"from": "since", "to": "until"}[key], err)
		}
		q.Set(key, t.UTC().Format(time.RFC3339Nano))
	}
	var all mailLogResult
	// failed is the error of a page after the first page. The command shows the entries of
	// the pages before it, and then the error.
	var failed error
	for {
		q.Set("limit", strconv.Itoa(min(*limit-len(all.Entries), logPage)))
		var page mailLogResult
		if err := a.api.Do(ctx, http.MethodGet, path, q, nil, &page); err != nil {
			if len(all.Entries) == 0 {
				return err
			}
			failed = err
			break
		}
		all.Entries = append(all.Entries, page.Entries...)
		all.Next = page.Next
		all.ReadBackTo = page.ReadBackTo
		all.Partial = all.Partial || page.Partial
		if all.Next == nil || len(all.Entries) >= *limit {
			break
		}
		q.Set("cursor", *all.Next)
	}
	if a.json {
		if err := a.printJSON(all); err != nil {
			return err
		}
	} else {
		for i := len(all.Entries) - 1; i >= 0; i-- {
			fmt.Fprintln(a.out, mailLogLine(all.Entries[i]))
		}
		if all.Partial {
			fmt.Fprintln(a.err, "Some mail servers of the cluster did not answer. The list can be incomplete.")
		}
	}
	if failed != nil {
		return fmt.Errorf("the panel gave %d entries, and then the next page failed: %w", len(all.Entries), failed)
	}
	if !a.json && all.Next != nil && len(all.Entries) > 0 {
		fmt.Fprintf(a.out, "There are older entries. Use --limit with a number larger than %d, or --until %s.\n", len(all.Entries), all.Entries[len(all.Entries)-1].At)
	}
	return nil
}

// mailLogStatusList checks the value of --status, and gives the statuses with commas between
// them, each one time.
func mailLogStatusList(s string) (string, error) {
	if strings.TrimSpace(s) == "" {
		return "", nil
	}
	var list []string
	for _, v := range strings.Split(s, ",") {
		v = strings.ToLower(strings.TrimSpace(v))
		if !slices.Contains(mailLogStatuses, v) {
			return "", fmt.Errorf("--status: use accepted, delivered, junk, deferred, bounced or refused, not %q", v)
		}
		if !slices.Contains(list, v) {
			list = append(list, v)
		}
	}
	return strings.Join(list, ","), nil
}

// mailLogLine gives one entry as one line of text. A bounce message has no sender, and the
// line shows "<>" for it, as SMTP does.
func mailLogLine(e mailLogEntry) string {
	sender := e.Sender
	if sender == "" {
		sender = "<>"
	}
	recipients := strings.Join(e.Recipients, ",")
	if recipients == "" {
		recipients = "-"
	}
	line := fmt.Sprintf("%s %-9s %s → %s", e.At, e.Status, sender, recipients)
	if detail := strings.TrimSpace(oneLine(e.Detail)); detail != "" {
		line += " " + detail
	}
	return line
}
