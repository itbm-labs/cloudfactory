package stalwart

import (
	"context"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/maillogs"
)

// The policy of a mail domain: its catch-all address and its sender rules.
//
// The catch-all address is the field catchAllAddress of the domain (x:Domain). The mail server
// gives it the mail for each address of the domain that does not exist.
//
// Each sender rule is an entry of the lookup "cf-senders" (x:MemoryLookupKeyValue). The key is
// the address of the rule and the sender, with "|" between them, for example
// "info@example.com|news@shop.example" or "@example.com|@shop.example". "@" and a domain is
// for all addresses of that domain. The value is "allow" or "block".
//
// Two expressions of the mail server read the lookup (senderChecks):
//
//   - At RCPT TO, the rule "block" sends the recipient to the trusted Sieve script "cf-block",
//     which refuses it with 550. Only that recipient is refused. The expression has the address
//     that the client sent, so a block rule of a mailbox is not for the mail to its aliases or
//     to the catch-all address.
//   - At DATA, the spam filter does not check a message when each recipient has the rule
//     "allow". A message with more than maxAllowedRecipients recipients is always checked. The
//     expression has the recipients after the changes of RCPT TO, so an allow rule of a mailbox
//     is also for the mail to its aliases and to the catch-all address (dataSpamFilter).
//
// The rule of a recipient is the first rule of these four: the mailbox and the address of the
// sender, the mailbox and the domain of the sender, the domain and the address of the sender,
// and the domain and the domain of the sender. The value of each missing key is "", so the
// expression joins the four values and takes the first one.

const (
	// senderLookup is the name of the lookup of the sender rules.
	senderLookup = "cf-senders"
	// blockScript is the trusted Sieve script that refuses a recipient at RCPT TO.
	blockScript = maillogs.BlockScript
	// maxAllowedRecipients is the largest number of recipients of a message that the spam
	// filter does not check. The expressions have no loop, so each recipient is in the text.
	maxAllowedRecipients = 10
	// maxSenderKey is the largest length of a key of the lookup.
	maxSenderKey = 255
	// lookupBatch is the largest number of changes in one call. The server accepts 500.
	lookupBatch = 500
)

// blockSieve is the text of the trusted Sieve script blockScript. The answer of the mail server
// to the RCPT TO has the recipient, and the delivery log reads it (maillogs.BlockReply).
var blockSieve = "require [\"envelope\", \"reject\", \"variables\"];\nreject \"" + fmt.Sprintf(maillogs.BlockReply, "${envelope.to}") + "\";"

// SenderRule is a sender rule of a mail domain.
type SenderRule struct {
	// LocalPart is the mailbox of the rule, or "" for all addresses of the domain.
	LocalPart string
	// Sender is a mail address, or "@" and a domain.
	Sender string
	// Allow is true for "allow" and false for "block".
	Allow bool
}

// senderKey gives the key of the rule in the lookup.
func (r SenderRule) senderKey(domain string) string {
	return r.LocalPart + "@" + domain + "|" + r.Sender
}

func (r SenderRule) value() string {
	if r.Allow {
		return "allow"
	}
	return "block"
}

// ruleOf gives the expression of the rule of the sender for a recipient: "allow", "block" or
// "". address and domain are expressions of the address and the domain of the recipient.
func ruleOf(address, domain string) string {
	get := func(target, sender string) string {
		return "key_get('" + senderLookup + "', " + target + " + '|' + " + sender + ")"
	}
	return strings.Join([]string{
		get(address, "sender"),
		get(address, "'@' + sender_domain"),
		get("'@' + "+domain, "sender"),
		get("'@' + "+domain, "'@' + sender_domain"),
	}, " + ")
}

// rcptAddress is the expression of the address of the recipient at RCPT TO with no tag:
// "name+tag@domain" is the mailbox "name@domain". The mail server removes the tag after this
// stage.
const rcptAddress = "split_once(email_part(rcpt, 'local') + '+', '+')[0] + '@' + rcpt_domain"

// rcptScript is the expression of the script of RCPT TO: "cf-block" for a recipient with the
// rule "block".
func rcptScript() object {
	return object{
		"match": object{"0": object{"if": "starts_with(" + ruleOf(rcptAddress, "rcpt_domain") + ", 'block')", "then": "'" + blockScript + "'"}},
		"else":  "false",
	}
}

// spamFilterOn is the expression of the mail server that turns on the spam filter for a
// message: for a message from a sender that did not sign in. It is the default of the server.
const spamFilterOn = "is_empty(authenticated_as)"

// dataSpamFilter is the expression that turns on the spam filter at DATA: off when each
// recipient has the rule "allow". At RCPT TO, after the script of rcptScript, the mail server
// changes an address with a tag to the address of the mailbox, an alias to its destinations,
// and an address that does not exist to the catch-all address. So at DATA, the allow rule of a
// mailbox also applies to the mail for its aliases and for the catch-all address. The block
// rule of a mailbox does not, because the script of rcptScript has the address that the client
// sent.
func dataSpamFilter() object {
	allowed := func(i int) string {
		r := "recipients[" + strconv.Itoa(i) + "]"
		return "starts_with(" + ruleOf(r, "email_part("+r+", 'domain')") + ", 'allow')"
	}
	all := []string{"count(recipients) <= " + strconv.Itoa(maxAllowedRecipients), allowed(0)}
	for i := 1; i < maxAllowedRecipients; i++ {
		all = append(all, "(count(recipients) <= "+strconv.Itoa(i)+" || "+allowed(i)+")")
	}
	return object{
		"match": object{"0": object{"if": strings.Join(all, " && "), "then": "false"}},
		"else":  spamFilterOn,
	}
}

// senderChecks adds the checks of the sender rules to the mail server: the trusted script
// "cf-block", and the expressions of RCPT TO and DATA. It reports true when it changed a
// setting. The settings apply after the next reload of the settings.
func (c *Client) senderChecks(ctx context.Context) (bool, error) {
	script, err := c.blockScript(ctx)
	if err != nil {
		return false, err
	}
	rcpt, err := c.setExpression(ctx, "x:MtaStageRcpt", "script", rcptScript())
	if err != nil {
		return false, err
	}
	data, err := c.setExpression(ctx, "x:MtaStageData", "enableSpamFilter", dataSpamFilter())
	return script || rcpt || data, err
}

// blockScript makes or changes the trusted script "cf-block". The server keeps only the active
// trusted scripts, by their names in lower case. It reports true when it changed the script.
func (c *Client) blockScript(ctx context.Context) (bool, error) {
	scripts, err := c.get(ctx, "x:SieveSystemScript", nil, "name", "isActive", "contents")
	if err != nil {
		return false, err
	}
	want := object{"name": blockScript, "isActive": true, "contents": blockSieve}
	for _, s := range scripts {
		if name, _ := s["name"].(string); !strings.EqualFold(name, blockScript) {
			continue
		}
		// The server keeps the script with no space at its end.
		if contents, _ := s["contents"].(string); s["name"] == want["name"] && s["isActive"] == true && strings.TrimSpace(contents) == blockSieve {
			return false, nil
		}
		id, _ := s["id"].(string)
		return true, c.update(ctx, "x:SieveSystemScript", id, want)
	}
	want["description"] = "The sender rules of the panel: refuses a recipient"
	_, err = c.create(ctx, "x:SieveSystemScript", want)
	return true, err
}

// setExpression sets one expression of a setting of the server, when it is different. It
// reports true when it changed the expression.
func (c *Client) setExpression(ctx context.Context, kind, field string, want object) (bool, error) {
	current, err := c.get(ctx, kind, []string{singleton}, field)
	if err != nil {
		return false, err
	}
	if len(current) == 1 && reflect.DeepEqual(current[0][field], want) {
		return false, nil
	}
	return true, c.update(ctx, kind, singleton, object{field: want})
}

// SetCatchAll sets the catch-all address of a mail domain: localPart and the domain, or no
// catch-all address with "". The mail server uses the new address at once.
func (c *Client) SetCatchAll(ctx context.Context, domain, localPart string) error {
	id, err := c.existingDomain(ctx, domain)
	if err != nil {
		return err
	}
	var want any
	if localPart != "" {
		want = localPart + "@" + domain
	}
	current, err := c.get(ctx, "x:Domain", []string{id}, "catchAllAddress")
	if err != nil {
		return err
	}
	if len(current) == 1 && current[0]["catchAllAddress"] == want {
		return nil
	}
	return c.update(ctx, "x:Domain", id, object{"catchAllAddress": want})
}

// clearCatchAll removes the catch-all address of a domain when it is the address. The mail
// server would send the mail of the catch-all address to an address that does not exist.
func (c *Client) clearCatchAll(ctx context.Context, domainID, address string) error {
	current, err := c.get(ctx, "x:Domain", []string{domainID}, "catchAllAddress")
	if err != nil || len(current) != 1 {
		return err
	}
	if have, _ := current[0]["catchAllAddress"].(string); !strings.EqualFold(have, address) {
		return nil
	}
	return c.update(ctx, "x:Domain", domainID, object{"catchAllAddress": nil})
}

// forgetAddress removes an address from the policy of its domain before the address goes: the
// catch-all address, and with rules, the sender rules of the mailbox. The panel refuses to
// remove the catch-all address, so this is a second check: else the mail server would send
// mail to an address that does not exist.
func (c *Client) forgetAddress(ctx context.Context, domainID, address string, rules bool) error {
	if err := c.clearCatchAll(ctx, domainID, address); err != nil {
		return err
	}
	if !rules {
		return nil
	}
	return c.removeSenderRules(ctx, func(target string) bool { return strings.EqualFold(target, address) })
}

// lookupEntry is an entry of a lookup of the mail server (x:MemoryLookupKeyValue).
type lookupEntry struct {
	id, key, value string
}

// target gives the address of the sender rule of the entry: an address, or "@" and a domain.
func (e lookupEntry) target() string {
	target, _, _ := strings.Cut(e.key, "|")
	return target
}

// senderEntries gives the entries of the lookup of the sender rules.
func (c *Client) senderEntries(ctx context.Context) ([]lookupEntry, error) {
	return c.lookupEntries(ctx, senderLookup)
}

// lookupEntries gives the entries of a lookup.
func (c *Client) lookupEntries(ctx context.Context, namespace string) ([]lookupEntry, error) {
	ids, err := c.query(ctx, "x:MemoryLookupKeyValue", object{"namespace": namespace})
	if err != nil {
		return nil, err
	}
	var out []lookupEntry
	for len(ids) > 0 {
		n := min(len(ids), lookupBatch)
		list, err := c.get(ctx, "x:MemoryLookupKeyValue", ids[:n], "namespace", "key", "value")
		if err != nil {
			return nil, err
		}
		for _, o := range list {
			// The agent does not trust that the filter is an exact comparison.
			if o["namespace"] != namespace {
				continue
			}
			id, _ := o["id"].(string)
			key, _ := o["key"].(string)
			value, _ := o["value"].(string)
			out = append(out, lookupEntry{id: id, key: key, value: value})
		}
		ids = ids[n:]
	}
	return out, nil
}

// inDomain reports whether an address, or "@" and a domain, is in the domain.
func inDomain(target, domain string) bool {
	at := strings.LastIndexByte(target, '@')
	return at >= 0 && strings.EqualFold(target[at+1:], domain)
}

// SetSenderRules sets all sender rules of a mail domain and of its mailboxes. It removes the
// other rules of the domain. The mail server uses the new rules at once.
//
// Configure adds the checks that read the rules at each start of the agent. SetSenderRules
// adds them too, so the rules apply also when that start did not configure the mail server.
func (c *Client) SetSenderRules(ctx context.Context, domain string, rules []SenderRule) error {
	want := map[string]string{}
	for _, r := range rules {
		key := r.senderKey(domain)
		if len(key) > maxSenderKey {
			return fmt.Errorf("the rule for %s is too long: an address and a sender have at most %d characters together", r.Sender, maxSenderKey-1)
		}
		if have, ok := want[key]; ok && have != r.value() {
			return fmt.Errorf("the address %s@%s has two rules for %s", r.LocalPart, domain, r.Sender)
		}
		want[key] = r.value()
	}
	if _, err := c.senderChecks(ctx); err != nil {
		return err
	}
	// The checks apply only after a reload of the settings. The job reloads them each time:
	// when a reload failed after a change, the checks are already there in the next run.
	if err := c.reload(ctx, "ReloadSettings"); err != nil {
		return err
	}
	current, err := c.senderEntries(ctx)
	if err != nil {
		return err
	}
	changes := lookupChanges{update: object{}}
	for _, e := range current {
		if !inDomain(e.target(), domain) {
			continue
		}
		value, ok := want[e.key]
		switch {
		case !ok:
			changes.destroy = append(changes.destroy, e.id)
		case value != e.value:
			changes.update[e.id] = object{"value": value}
		}
		delete(want, e.key)
	}
	for _, key := range sortedKeys(want) {
		changes.create = append(changes.create, object{"namespace": senderLookup, "key": key, "value": want[key], "isGlobPattern": false})
	}
	return c.applyLookupChanges(ctx, changes)
}

// removeSenderRules removes the entries of the lookup whose address is one that remove gives.
func (c *Client) removeSenderRules(ctx context.Context, remove func(target string) bool) error {
	current, err := c.senderEntries(ctx)
	if err != nil {
		return err
	}
	changes := lookupChanges{update: object{}}
	for _, e := range current {
		if remove(e.target()) {
			changes.destroy = append(changes.destroy, e.id)
		}
	}
	return c.applyLookupChanges(ctx, changes)
}

// lookupChanges are the changes of the entries of the lookups.
type lookupChanges struct {
	create  []object
	update  object
	destroy []string
}

// applyLookupChanges sends the changes in batches, and then makes the server read the lookups
// again. The server reads them also with no change: the server uses the entries only after
// the reload, and an earlier run of the job can stop between the changes and the reload.
func (c *Client) applyLookupChanges(ctx context.Context, ch lookupChanges) error {
	// The removals come first: an entry with a new value of the same key is not a duplicate.
	for ids := range slices.Chunk(ch.destroy, lookupBatch) {
		if err := c.destroy(ctx, "x:MemoryLookupKeyValue", ids...); err != nil {
			return err
		}
	}
	for _, id := range sortedKeys(ch.update) {
		if err := c.update(ctx, "x:MemoryLookupKeyValue", id, ch.update[id].(object)); err != nil {
			return err
		}
	}
	for batch := range slices.Chunk(ch.create, lookupBatch) {
		if err := c.createAll(ctx, "x:MemoryLookupKeyValue", batch); err != nil {
			return err
		}
	}
	return c.reload(ctx, "ReloadLookupStores")
}

// createAll makes objects in one call.
func (c *Client) createAll(ctx context.Context, kind string, values []object) error {
	create := object{}
	for i, v := range values {
		create["n"+strconv.Itoa(i)] = v
	}
	result, err := c.call(ctx, kind+"/set", object{"create": create})
	if err != nil {
		return err
	}
	failed, _ := result["notCreated"].(object)
	var errs []error
	for i := range values {
		if f := failed["n"+strconv.Itoa(i)]; f != nil {
			errs = append(errs, setError(kind+"/set", f))
		}
	}
	return errors.Join(errs...)
}

func sortedKeys[V any](m map[string]V) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	slices.Sort(keys)
	return keys
}
