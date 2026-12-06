package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"slices"
	"strconv"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// The policy of a mail domain: the catch-all address and the sender rules. The catch-all
// address gets the mail for each address of the domain that does not exist. A sender rule
// blocks a sender, or allows it: the spam filter does not check its mail. A rule is for all
// addresses of the domain or for one mailbox.

// allowWarning is the warning for an allow rule.
const allowWarning = "Other mail servers can send a false sender address. Add an allow rule only for a sender that you trust."

// mailCatchAll shows or changes the catch-all address of a mail domain:
// "cf mail catch-all DOMAIN [LOCALPART | --off]".
func (a *app) mailCatchAll(ctx context.Context, domain string, args []string) error {
	// The local part comes before the options.
	var local string
	if len(args) > 0 && !strings.HasPrefix(args[0], "-") {
		local, args = args[0], args[1:]
	}
	fs := flag.NewFlagSet("catch-all", flag.ContinueOnError)
	fs.SetOutput(a.err)
	off := fs.Bool("off", false, "remove the catch-all address. The mail server then refuses mail for an address that does not exist")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("unexpected argument %q: give one local part or --off", fs.Arg(0))
	}
	if *off && local != "" {
		return errors.New("give a local part or --off, not the two")
	}
	d, err := a.mailDomain(ctx, domain)
	if err != nil {
		return err
	}
	path := fmt.Sprintf("/mail/domains/%v/catch-all", d["id"])
	if *off {
		return a.change(ctx, http.MethodPut, path, map[string]any{"localPart": nil})
	}
	if local != "" {
		part, err := localPartOf(d, local)
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPut, path, map[string]any{"localPart": part})
	}
	if a.json {
		return a.printJSON(d)
	}
	if s, _ := d["catchAll"].(string); s != "" {
		fmt.Fprintf(a.out, "Catch-all address: %s@%v\nThis address gets the mail for each address of the domain that does not exist.\n", s, d["name"])
		return nil
	}
	fmt.Fprintln(a.out, "Catch-all address: none\nThe mail server refuses mail for an address of the domain that does not exist.")
	return nil
}

// localPartOf gives the local part of an address of a mail domain. It also accepts the local
// part alone.
func localPartOf(d map[string]any, ref string) (string, error) {
	ref = strings.ToLower(strings.TrimSpace(ref))
	local, name, found := strings.Cut(ref, "@")
	if found && name != d["name"] {
		return "", fmt.Errorf("%s is not an address of %v. Give the local part, for example info", ref, d["name"])
	}
	if local == "" {
		return "", errors.New("give a local part, for example info")
	}
	return local, nil
}

// domainMailbox finds a mailbox of a mail domain by its local part or by its address.
func (a *app) domainMailbox(ctx context.Context, d map[string]any, ref string) (map[string]any, error) {
	local, err := localPartOf(d, ref)
	if err != nil {
		return nil, err
	}
	address := fmt.Sprintf("%s@%v", local, d["name"])
	rows, err := client.All[map[string]any](ctx, a.api, "/mail/mailboxes", url.Values{"domainId": {fmt.Sprint(d["id"])}})
	if err != nil {
		return nil, err
	}
	for _, m := range rows {
		if m["address"] == address {
			return m, nil
		}
	}
	return nil, fmt.Errorf("there is no mailbox %s. See: cf mail mailboxes list --domain %v", address, d["name"])
}

// mailSenderRules lists, adds or removes the sender rules of a mail domain.
func (a *app) mailSenderRules(ctx context.Context, verb string, args []string) error {
	switch verb {
	case "add", "create":
		return a.addSenderRules(ctx, args)
	case "remove", "rm", "delete":
		if err := need(args, 1, "the ID of a rule. See: cf mail sender-rules DOMAIN"); err != nil {
			return err
		}
		if len(args) > 1 {
			return errors.New("give one rule ID")
		}
		return a.change(ctx, http.MethodDelete, "/mail/sender-rules/"+url.PathEscape(args[0]), nil)
	case "list", "ls":
		if err := need(args, 1, "a mail domain"); err != nil {
			return err
		}
		verb, args = args[0], args[1:]
	}
	return a.listSenderRules(ctx, verb, args)
}

// listSenderRules shows the sender rules of a mail domain: "cf mail sender-rules DOMAIN". The
// panel gives the rules of the domain first, then the rules of each mailbox.
func (a *app) listSenderRules(ctx context.Context, domain string, args []string) error {
	fs := flag.NewFlagSet("sender-rules", flag.ContinueOnError)
	fs.SetOutput(a.err)
	mailbox := fs.String("mailbox", "", "show only the rules of this mailbox: a local part or an address of the domain")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("unexpected argument %q", fs.Arg(0))
	}
	d, err := a.mailDomain(ctx, domain)
	if err != nil {
		return err
	}
	var m map[string]any
	if *mailbox != "" {
		if m, err = a.domainMailbox(ctx, d, *mailbox); err != nil {
			return err
		}
	}
	rows, err := client.All[map[string]any](ctx, a.api, fmt.Sprintf("/mail/domains/%v/sender-rules", d["id"]), nil)
	if err != nil {
		return err
	}
	// The rules of the domain apply to each mailbox too.
	domainRules := 0
	if m != nil {
		var own []map[string]any
		for _, r := range rows {
			switch r["mailboxId"] {
			case m["id"]:
				own = append(own, r)
			case nil:
				domainRules++
			}
		}
		rows = own
	}
	if rows == nil {
		rows = []map[string]any{}
	}
	if a.json {
		return a.printJSON(rows)
	}
	a.table(rows, []string{"id", "address", "sender", "action"})
	switch {
	case domainRules == 1:
		fmt.Fprintf(a.out, "1 rule of the domain applies to the mailbox too. A rule of the mailbox comes first. See: cf mail sender-rules %v\n", d["name"])
	case domainRules > 1:
		fmt.Fprintf(a.out, "%d rules of the domain apply to the mailbox too. A rule of the mailbox comes first. See: cf mail sender-rules %v\n", domainRules, d["name"])
	}
	return nil
}

// addSenderRules adds a rule for each sender:
// "cf mail sender-rules add DOMAIN SENDER... (--block | --allow) [--mailbox LOCALPART]".
func (a *app) addSenderRules(ctx context.Context, args []string) error {
	fs := flag.NewFlagSet("add", flag.ContinueOnError)
	fs.SetOutput(a.err)
	block := fs.Bool("block", false, "the mail server refuses mail from the senders")
	allow := fs.Bool("allow", false, "the spam filter does not check mail from the senders")
	mailbox := fs.String("mailbox", "", "the rules are only for this mailbox: a local part or an address of the domain. With none, the rules are for all addresses of the domain")
	// The options can come before, between or after the senders.
	var words []string
	for {
		if err := fs.Parse(args); err != nil {
			return err
		}
		if fs.NArg() == 0 {
			break
		}
		words = append(words, fs.Arg(0))
		args = fs.Args()[1:]
	}
	if *block && *allow {
		return errors.New("give --block or --allow, not the two")
	}
	if !*block && !*allow {
		return errors.New("give --block or --allow")
	}
	if len(words) == 0 {
		return errors.New("give a mail domain and one or more senders, for example: cf mail sender-rules add acme.example.com @spam.example --block")
	}
	senders := senderList(words[1:])
	if len(senders) == 0 {
		return errors.New("give one or more senders: an address, or @ and a domain, for example @spam.example")
	}
	d, err := a.mailDomain(ctx, words[0])
	if err != nil {
		return err
	}
	action := "block"
	if *allow {
		action = "allow"
	}
	body := map[string]any{"senders": senders, "action": action, "mailboxId": nil}
	if *mailbox != "" {
		m, err := a.domainMailbox(ctx, d, *mailbox)
		if err != nil {
			return err
		}
		body["mailboxId"] = m["id"]
	}
	if *allow {
		fmt.Fprintln(a.err, allowWarning)
	}
	return senderErrors(a.change(ctx, http.MethodPost, fmt.Sprintf("/mail/domains/%v/sender-rules", d["id"]), body), senders)
}

// senderList gives the senders in lower case, each one time. The panel accepts only lower case.
func senderList(words []string) []string {
	var list []string
	for _, w := range words {
		s := strings.ToLower(strings.TrimSpace(w))
		if s != "" && !slices.Contains(list, s) {
			list = append(list, s)
		}
	}
	return list
}

// senderErrors names the sender in an error of the panel. The panel gives the position of the
// sender in the list ("senders.1").
func senderErrors(err error, senders []string) error {
	var apiErr *client.Error
	if !errors.As(err, &apiErr) || len(apiErr.Fields) == 0 {
		return err
	}
	fields := make(map[string][]string, len(apiErr.Fields))
	for k, v := range apiErr.Fields {
		if i, ok := strings.CutPrefix(k, "senders."); ok {
			if n, err := strconv.Atoi(i); err == nil && n >= 0 && n < len(senders) {
				k = senders[n]
			}
		}
		fields[k] = v
	}
	named := *apiErr
	named.Fields = fields
	return &named
}
