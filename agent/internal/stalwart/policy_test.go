package stalwart

import (
	"context"
	"errors"
	"fmt"
	"net/smtp"
	"net/textproto"
	"os"
	"slices"
	"strings"
	"testing"
	"time"
)

func TestTheSenderRulesHaveOneKeyForEachAddressAndSender(t *testing.T) {
	domainRule := SenderRule{Sender: "@shop.example", Allow: true}
	mailboxRule := SenderRule{LocalPart: "info", Sender: "news@shop.example"}
	if got := domainRule.senderKey("example.com"); got != "@example.com|@shop.example" || domainRule.value() != "allow" {
		t.Errorf("the rule of the domain: %q %q", got, domainRule.value())
	}
	if got := mailboxRule.senderKey("example.com"); got != "info@example.com|news@shop.example" || mailboxRule.value() != "block" {
		t.Errorf("the rule of the mailbox: %q %q", got, mailboxRule.value())
	}
	for target, want := range map[string]bool{"@example.com": true, "info@example.com": true, "info@EXAMPLE.com": true, "@sub.example.com": false, "info@other.example": false, "example.com": false} {
		if inDomain(target, "example.com") != want {
			t.Errorf("inDomain(%q) is not %v", target, want)
		}
	}
	// The rule of the mailbox comes before the rule of the domain, and the address of the sender
	// before the domain of the sender.
	want := "key_get('cf-senders', rcpt + '|' + sender) + key_get('cf-senders', rcpt + '|' + '@' + sender_domain) + " +
		"key_get('cf-senders', '@' + rcpt_domain + '|' + sender) + key_get('cf-senders', '@' + rcpt_domain + '|' + '@' + sender_domain)"
	if got := ruleOf("rcpt", "rcpt_domain"); got != want {
		t.Errorf("ruleOf:\n got %s\nwant %s", got, want)
	}
	data := dataSpamFilter()["match"].(object)["0"].(object)["if"].(string)
	if !strings.HasPrefix(data, "count(recipients) <= 10 && starts_with(") || !strings.Contains(data, "(count(recipients) <= 9 || starts_with(key_get('cf-senders', recipients[9] + '|' + sender)") || strings.Contains(data, "recipients[10]") {
		t.Errorf("the expression of DATA: %s", data)
	}
}

// testPolicy tests the catch-all address and the sender rules of the domain, which has the
// mailbox info. With CF_TEST_STALWART_SMTP, the address of the SMTP port of the server (Ports.SMTP),
// it sends mail to the server, as a different mail server does.
func testPolicy(ctx context.Context, t *testing.T, c *Client, domain string) {
	t.Helper()
	const hash = "$2y$12$7mTVQ4oM0n0Nq8sK4q6sUeUj2r4cQwQy6u1p8bq3v2w1o0n9m8l7K"
	if err := c.SetMailbox(ctx, domain, "ann", 1<<30, hash); err != nil {
		t.Fatal(err)
	}
	if err := c.SetAddress(ctx, domain, "sales", []string{"info@" + domain}); err != nil {
		t.Fatal(err)
	}
	smtpAddress := os.Getenv("CF_TEST_STALWART_SMTP")
	send := func(from, subject string, to ...string) []error {
		t.Helper()
		if smtpAddress == "" {
			return nil
		}
		// The server accepts at most 5 connections in a second from one address.
		time.Sleep(250 * time.Millisecond)
		errs, err := sendMail(smtpAddress, from, subject, to)
		if err != nil {
			t.Fatal(err)
		}
		return errs
	}
	refused := func(errs []error, i int) bool {
		var e *textproto.Error
		return smtpAddress == "" || errors.As(errs[i], &e) && e.Code == 550
	}

	// The catch-all address.
	if errs := send("bob@sender.example.org", "No catch-all", "random@"+domain); !refused(errs, 0) {
		t.Fatalf("a domain with no catch-all address accepts mail for an address that does not exist: %v", errs)
	}
	for range 2 {
		if err := c.SetCatchAll(ctx, domain, "info"); err != nil {
			t.Fatal(err)
		}
	}
	id, err := c.existingDomain(ctx, domain)
	if err != nil {
		t.Fatal(err)
	}
	if got, err := c.get(ctx, "x:Domain", []string{id}, "catchAllAddress"); err != nil || got[0]["catchAllAddress"] != "info@"+domain {
		t.Fatalf("domain %v, err %v", got, err)
	}
	if destinations, err := c.Destinations(ctx); err != nil || !slices.Equal(destinations["@"+domain], []string{"info@" + domain}) {
		t.Fatalf("destinations %v, err %v", destinations, err)
	}
	if errs := send("bob@sender.example.org", "Catch-all", "random@"+domain); smtpAddress != "" && errs[0] != nil {
		t.Fatalf("the catch-all address: %v", errs)
	}
	waitFor(ctx, t, c, domain, "info", "Catch-all", smtpAddress != "")
	if err := c.SetCatchAll(ctx, domain, "nobody"); err != nil {
		// The server checks no address, so the panel checks it.
		t.Fatal(err)
	}
	if err := c.SetCatchAll(ctx, "missing.example.com", "info"); err == nil {
		t.Fatal("a catch-all address for a domain that the server does not have must fail")
	}

	// The sender rules.
	rules := []SenderRule{
		{Sender: "@blocked.example.org"},
		{Sender: "@friend.example.org", Allow: true},
		{LocalPart: "info", Sender: "spam@sender.example.org"},
		{LocalPart: "info", Sender: "boss@friend.example.org"},
		{LocalPart: "info", Sender: "@neutral.example.org", Allow: true},
		{LocalPart: "ann", Sender: "ok@blocked.example.org", Allow: true},
	}
	if err := c.SetCatchAll(ctx, domain, "info"); err != nil {
		t.Fatal(err)
	}
	// A mail server that the agent did not configure at its start gets the checks from the
	// first rules.
	if err := c.update(ctx, "x:MtaStageRcpt", singleton, object{"script": object{"match": object{}, "else": "false"}}); err != nil {
		t.Fatal(err)
	}
	for range 2 {
		if err := c.SetSenderRules(ctx, domain, rules); err != nil {
			t.Fatal(err)
		}
	}
	if changed, err := c.senderChecks(ctx); err != nil || changed {
		t.Fatalf("the sender rules did not add the checks: changed %v, err %v", changed, err)
	}
	if got := senderKeys(ctx, t, c, domain); !slices.Equal(got, []string{
		"@" + domain + "|@blocked.example.org=block", "@" + domain + "|@friend.example.org=allow",
		"ann@" + domain + "|ok@blocked.example.org=allow", "info@" + domain + "|@neutral.example.org=allow",
		"info@" + domain + "|boss@friend.example.org=block", "info@" + domain + "|spam@sender.example.org=block",
	}) {
		t.Fatalf("keys %v", got)
	}
	// The rules of a different domain stay.
	if err := c.SetSenderRules(ctx, "other.example.com", []SenderRule{{Sender: "@blocked.example.org"}}); err != nil {
		t.Fatal(err)
	}
	// The rule of a mailbox for the address of the sender comes before the rule of the domain.
	if errs := send("ok@blocked.example.org", "Blocked", "info@"+domain, "ann@"+domain); smtpAddress != "" && (!refused(errs, 0) || errs[1] != nil) {
		t.Fatalf("a blocked domain: %v", errs)
	}
	waitFor(ctx, t, c, domain, "ann", "Blocked", smtpAddress != "")
	if errs := send("spam@sender.example.org", "Spam", "info@"+domain, "info+tag@"+domain, "sales@"+domain, "ann@"+domain); smtpAddress != "" && (!refused(errs, 0) || !refused(errs, 1) || errs[2] != nil || errs[3] != nil) {
		// A block rule of a mailbox is for the address of the mailbox, also with a tag. It is not
		// for an alias.
		t.Fatalf("a blocked sender of a mailbox: %v", errs)
	}
	// A block rule of a mailbox is not for the catch-all address: the script of RCPT TO has the
	// address that the client sent.
	if errs := send("spam@sender.example.org", "Spam catch-all", "random@"+domain); smtpAddress != "" && errs[0] != nil {
		t.Fatalf("a blocked sender of the catch-all mailbox: %v", errs)
	}
	waitFor(ctx, t, c, domain, "info", "Spam catch-all", smtpAddress != "")
	if errs := send("boss@friend.example.org", "Boss", "info@"+domain); !refused(errs, 0) {
		t.Fatalf("the rule of the mailbox comes first: %v", errs)
	}
	if errs := send("", "Bounce", "info@"+domain); smtpAddress != "" && errs[0] != nil {
		t.Fatalf("a bounce: %v", errs)
	}
	// The spam filter does not check a message when each recipient allows the sender.
	send("pal@friend.example.org", "Friend", "info@"+domain, "sales@"+domain, "ann@"+domain)
	send("pal@neutral.example.org", "Neutral info", "info@"+domain)
	send("pal@neutral.example.org", "Neutral both", "info@"+domain, "ann@"+domain)
	send("bob@sender.example.org", "Normal", "info@"+domain)
	// An allow rule of a mailbox is also for its aliases and the catch-all address: at DATA, the
	// mail server has changed them to the address of the mailbox.
	send("pal@neutral.example.org", "Neutral alias", "sales@"+domain)
	send("pal@neutral.example.org", "Neutral catch-all", "random@"+domain)
	for subject, checked := range map[string]bool{"Friend": false, "Neutral info": false, "Neutral both": true, "Normal": true, "Neutral alias": false, "Neutral catch-all": false} {
		if headers := waitFor(ctx, t, c, domain, "info", subject, smtpAddress != ""); smtpAddress != "" && strings.Contains(headers, "X-Spam-Result") != checked {
			t.Errorf("%s: the spam filter checked the message: %v\n%s", subject, !checked, headers)
		}
	}

	// A change keeps the other rules.
	rules = append(rules[1:5], SenderRule{LocalPart: "ann", Sender: "ok@blocked.example.org"})
	if err := c.SetSenderRules(ctx, domain, rules); err != nil {
		t.Fatal(err)
	}
	if got := senderKeys(ctx, t, c, domain); len(got) != 5 || got[1] != "ann@"+domain+"|ok@blocked.example.org=block" {
		t.Fatalf("keys %v", got)
	}
	if err := c.SetSenderRules(ctx, domain, append(rules, SenderRule{LocalPart: "ann", Sender: "ok@blocked.example.org", Allow: true})); err == nil {
		t.Fatal("two rules of one address for one sender must fail")
	}
	long := SenderRule{LocalPart: strings.Repeat("a", 64), Sender: strings.Repeat("b", 64) + "@" + strings.Repeat("c", 63) + "." + strings.Repeat("d", 63) + ".example"}
	if err := c.SetSenderRules(ctx, domain, []SenderRule{long}); err == nil || !strings.Contains(err.Error(), "too long") {
		t.Fatalf("a key that is too long: %v", err)
	}

	// The removal of a mailbox removes its rules and the catch-all address.
	if err := c.DeleteMailbox(ctx, domain, "info"); err != nil {
		t.Fatal(err)
	}
	if got := senderKeys(ctx, t, c, domain); len(got) != 2 || strings.HasPrefix(got[0], "info@") {
		t.Fatalf("keys after the removal of the mailbox %v", got)
	}
	if got, err := c.get(ctx, "x:Domain", []string{id}, "catchAllAddress"); err != nil || got[0]["catchAllAddress"] != nil {
		t.Fatalf("the catch-all address after the removal of the mailbox: %v, err %v", got, err)
	}
	if err := c.SetMailbox(ctx, domain, "info", 1<<30, hash); err != nil {
		t.Fatal(err)
	}
	if err := c.DeleteMailbox(ctx, domain, "ann"); err != nil {
		t.Fatal(err)
	}
	if err := c.DeleteAddress(ctx, domain, "sales"); err != nil {
		t.Fatal(err)
	}
	if got := senderKeys(ctx, t, c, "other.example.com"); len(got) != 1 {
		t.Fatalf("the keys of the other domain %v", got)
	}
	if err := c.SetSenderRules(ctx, "other.example.com", nil); err != nil {
		t.Fatal(err)
	}
}

// senderKeys gives the entries of the lookup of the sender rules of a domain, as "key=value".
func senderKeys(ctx context.Context, t *testing.T, c *Client, domain string) []string {
	t.Helper()
	entries, err := c.senderEntries(ctx)
	if err != nil {
		t.Fatal(err)
	}
	var out []string
	for _, e := range entries {
		if inDomain(e.target(), domain) {
			out = append(out, e.key+"="+e.value)
		}
	}
	slices.Sort(out)
	return out
}

// sendMail sends a message as a different mail server does, and gives the answer of the server
// to each recipient. err is an error of the connection or of the message.
func sendMail(address, from, subject string, to []string) (errs []error, err error) {
	s, err := smtp.Dial(address)
	if err != nil {
		return nil, err
	}
	defer s.Close()
	if err := s.Hello("mx.sender.example.org"); err != nil {
		return nil, err
	}
	if err := s.Mail(from); err != nil {
		return nil, err
	}
	accepted := 0
	for _, r := range to {
		err := s.Rcpt(r)
		errs = append(errs, err)
		if err == nil {
			accepted++
		}
	}
	if accepted == 0 {
		return errs, s.Reset()
	}
	w, err := s.Data()
	if err != nil {
		return nil, err
	}
	sender := from
	if sender == "" {
		sender = "mailer-daemon@sender.example.org"
	}
	if _, err := fmt.Fprintf(w, "From: %s\r\nTo: %s\r\nSubject: %s\r\nMessage-ID: <%d@sender.example.org>\r\n\r\nHello.\r\n", sender, strings.Join(to, ", "), subject, time.Now().UnixNano()); err != nil {
		return nil, err
	}
	if err := w.Close(); err != nil {
		return nil, err
	}
	return errs, s.Quit()
}

// waitFor waits until the mailbox has a message with the subject, and gives its header. With
// wait false, it gives "" at once.
func waitFor(ctx context.Context, t *testing.T, c *Client, domain, localPart, subject string, wait bool) string {
	t.Helper()
	if !wait {
		return ""
	}
	account, err := c.MailAccount(ctx, domain, localPart)
	if err != nil {
		t.Fatal(err)
	}
	deadline := time.Now().Add(20 * time.Second)
	for {
		found, err := c.mailCall(ctx, "Email/query", object{"accountId": account, "filter": object{"subject": subject}})
		if err != nil {
			t.Fatal(err)
		}
		if ids, _ := found["ids"].([]any); len(ids) > 0 {
			got, err := c.mailCall(ctx, "Email/get", object{"accountId": account, "ids": ids[:1], "properties": []string{"subject", "headers"}})
			if err != nil {
				t.Fatal(err)
			}
			list, _ := got["list"].([]any)
			if len(list) == 1 && list[0].(object)["subject"] == subject {
				var b strings.Builder
				headers, _ := list[0].(object)["headers"].([]any)
				for _, h := range headers {
					fmt.Fprintf(&b, "%v:%v\n", h.(object)["name"], h.(object)["value"])
				}
				return b.String()
			}
		}
		if time.Now().After(deadline) {
			t.Fatalf("the mailbox %s has no message %q", localPart, subject)
		}
		time.Sleep(200 * time.Millisecond)
	}
}
