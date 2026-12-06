package stalwart

import (
	"context"
	"fmt"
	"slices"
	"strconv"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/maillogs"
)

// The sending limits of the mail server: the largest number of recipients that the signed-in
// senders can send mail to in each UTC clock hour. Each accepted recipient counts as one email.
//
// Each limit is a rate limit of the incoming SMTP sessions (x:MtaInboundThrottle) that the mail
// server checks at each RCPT TO of a signed-in sender. Over the limit, the mail server refuses
// the recipient with "452 4.4.5". The webmail sends through JMAP, and the same limits apply.
// The mail server counts in fixed windows of one hour, and it keeps the counter of a rate limit
// with the values of its key and its rate. So a rate limit that the agent removes and makes
// again with the same key and rate keeps its counters.
//
// All the mailboxes of a mail domain belong to one customer, so they have the same limit. The
// agent keeps the limits for each domain, in two lookups (x:MemoryLookupKeyValue):
// "cf-send-mailbox" has the limit of each mailbox of the domain, and "cf-send-domain" has the
// limit of all the mailboxes of the domain together. The key of an entry is "@" and the domain
// in lower case, and the value is the limit. One rate limit for each distinct value (a tier)
// reads the lookup. A change of the limit of a domain to a value that has a tier then needs only
// a reload of the lookups. The rate limit of the server has no key, so all the signed-in senders
// share one counter.
//
// The mail server checks the rate limits in the order in which it made them, and stops at the
// first rate limit that refuses. Each rate limit that it checked before still counts the
// refused recipient. So the order is: the tiers of the mailboxes, then the tiers of the domains,
// then the limit of the server. Then a mailbox that keeps trying after it reached its limit
// does not use up the limit of its domain or of the server.

const (
	// inboundThrottle is the kind of the rate limits of the incoming SMTP sessions.
	inboundThrottle = "x:MtaInboundThrottle"
	// sendMailboxLookup is the lookup of the limit of each mailbox of a domain.
	sendMailboxLookup = "cf-send-mailbox"
	// sendDomainLookup is the lookup of the limit of all the mailboxes of a domain together.
	sendDomainLookup = "cf-send-domain"
	// sendPrefix is the start of the description of each rate limit of the sending limits. The
	// delivery log finds the limit of a refusal from the description.
	sendPrefix = maillogs.SendThrottle
	// sendMailboxTier and sendDomainTier are the starts of the descriptions of the tiers. The
	// limit follows, for example "cf-send-mailbox-200".
	sendMailboxTier = maillogs.SendMailboxThrottle
	sendDomainTier  = maillogs.SendDomainThrottle
	// sendServer is the description of the limit of the server.
	sendServer = maillogs.SendServerThrottle
	// sendPeriod is one hour in milliseconds.
	sendPeriod = 3600000
	// MaxSendLimit is the largest sending limit. It is the largest rate of the mail server.
	MaxSendLimit = 1000000
	// maxSendTiers is the largest number of distinct limits of the mailboxes, and of the domains.
	maxSendTiers = 100
	// getLimit is the largest number of objects that the mail server gives in one /get answer.
	getLimit = 500
)

// sendMatch is the condition of each sending limit: a signed-in sender, at RCPT TO. The
// variable rcpt makes the mail server check the limit at each RCPT TO, so the limit counts the
// recipients and not the messages.
const sendMatch = "!is_empty(authenticated_as) && !is_empty(rcpt)"

// DomainLimits are the sending limits of the mailboxes of a mail domain, in emails each hour. 0
// is no limit.
type DomainLimits struct {
	Domain string
	// Mailbox is the limit of each mailbox of the domain.
	Mailbox int
	// Total is the limit of all the mailboxes of the domain together.
	Total int
}

// SendLimits are all the sending limits of the mail server, in emails each hour.
type SendLimits struct {
	// Server is the limit of all the signed-in senders together. 0 is no limit.
	Server int
	// Domains are the domains with a limit. The other domains get no limit.
	Domains []DomainLimits
}

// Throttles gives the description of each rate limit of the incoming SMTP sessions
// (x:MtaInboundThrottle), by its ID. The delivery log names a rate limit by its ID.
func (c *Client) Throttles(ctx context.Context) (map[string]string, error) {
	list, err := c.inboundThrottles(ctx, "description")
	if err != nil {
		return nil, err
	}
	out := make(map[string]string, len(list))
	for _, o := range list {
		id, _ := o["id"].(string)
		description, _ := o["description"].(string)
		if id != "" {
			out[id] = description
		}
	}
	return out, nil
}

// inboundThrottles gives the rate limits of the incoming SMTP sessions in the order in which
// the mail server made them. It checks them in the same order.
func (c *Client) inboundThrottles(ctx context.Context, properties ...string) ([]object, error) {
	list, err := c.get(ctx, inboundThrottle, nil, properties...)
	if err != nil {
		return nil, err
	}
	if len(list) >= getLimit {
		// A /get with no IDs gives the objects in their order, but at most getLimit of them.
		return nil, fmt.Errorf("the mail server has %d or more rate limits of the incoming sessions: the agent cannot read all of them", getLimit)
	}
	return list, nil
}

// tierMatch is the condition of a tier: the domain of the signed-in sender has the limit n in
// the lookup.
func tierMatch(lookup string, n int) string {
	return sendMatch + " && key_get('" + lookup + "', '@' + email_part(authenticated_as, 'domain')) == '" + strconv.Itoa(n) + "'"
}

// sendThrottle gives a rate limit of n recipients each hour.
func sendThrottle(description string, key object, match string, n int) object {
	return object{
		"description": description,
		"enable":      true,
		"key":         key,
		// The server refuses a condition with an empty list of cases.
		"match": object{"match": object{}, "else": match},
		"rate":  object{"count": n, "period": sendPeriod},
	}
}

// sendState is the state of the mail server that a SendLimits gives.
type sendState struct {
	// throttles are the rate limits in the order in which the mail server must check them.
	throttles []object
	// entries are the entries of each lookup, from the key to the value.
	entries map[string]map[string]string
}

// Check reports an error when the mail server cannot have the limits.
func (l SendLimits) Check() error {
	_, err := sendStateOf(l)
	return err
}

// sendStateOf checks the limits and gives the state of the mail server.
func sendStateOf(l SendLimits) (sendState, error) {
	if l.Server < 0 || l.Server > MaxSendLimit {
		return sendState{}, fmt.Errorf("the limit of the server must be from 0 to %d", MaxSendLimit)
	}
	s := sendState{entries: map[string]map[string]string{sendMailboxLookup: {}, sendDomainLookup: {}}}
	tiers := map[string]map[int]bool{sendMailboxLookup: {}, sendDomainLookup: {}}
	seen := map[string]bool{}
	for _, d := range l.Domains {
		key := "@" + strings.ToLower(d.Domain)
		if d.Domain == "" || len(key) > maxSenderKey {
			return sendState{}, fmt.Errorf("the domain %q is not valid", d.Domain)
		}
		if seen[key] {
			return sendState{}, fmt.Errorf("the domain %s has two limits", d.Domain)
		}
		seen[key] = true
		for lookup, n := range map[string]int{sendMailboxLookup: d.Mailbox, sendDomainLookup: d.Total} {
			if n < 0 || n > MaxSendLimit {
				return sendState{}, fmt.Errorf("the limits of the domain %s must be from 0 to %d", d.Domain, MaxSendLimit)
			}
			if n > 0 {
				s.entries[lookup][key] = strconv.Itoa(n)
				tiers[lookup][n] = true
			}
		}
	}
	for _, values := range tiers {
		if len(values) > maxSendTiers {
			return sendState{}, fmt.Errorf("the domains have more than %d different limits", maxSendTiers)
		}
	}
	for _, n := range sortedInts(tiers[sendMailboxLookup]) {
		s.throttles = append(s.throttles, sendThrottle(sendMailboxTier+strconv.Itoa(n), set("authenticatedAs"), tierMatch(sendMailboxLookup, n), n))
	}
	for _, n := range sortedInts(tiers[sendDomainLookup]) {
		// The mail server accepts only a sender address of the signed-in account
		// (mustMatchSender), so the domain of the sender is the domain of the account.
		s.throttles = append(s.throttles, sendThrottle(sendDomainTier+strconv.Itoa(n), set("senderDomain"), tierMatch(sendDomainLookup, n), n))
	}
	if l.Server > 0 {
		s.throttles = append(s.throttles, sendThrottle(sendServer, object{}, sendMatch, l.Server))
	}
	return s, nil
}

func sortedInts(m map[int]bool) []int {
	out := make([]int, 0, len(m))
	for n := range m {
		out = append(out, n)
	}
	slices.Sort(out)
	return out
}

// throttlePlan are the changes of the rate limits of the sending limits.
type throttlePlan struct {
	// create are the rate limits to make, in their order.
	create []object
	// replace are the rate limits that a rate limit of create replaces.
	replace []string
	// unused are the other rate limits that are not in the state.
	unused []string
}

// planThrottles compares the rate limits of the sending limits on the mail server, in their
// order, with the rate limits that the mail server must have, in their order. It keeps a rate
// limit of the server when it has the same fields and comes after the last rate limit that it
// keeps. After the first rate limit that it makes, it makes all the later ones again, so that
// they come after it. It never changes a rate limit.
func planThrottles(current, want []object) throttlePlan {
	var p throttlePlan
	done := map[string]bool{}
	next := 0
	for _, w := range want {
		description := w["description"]
		if len(p.create) == 0 {
			i := slices.IndexFunc(current[next:], func(o object) bool { return o["description"] == description && hasFields(o, w) })
			if i >= 0 {
				id, _ := current[next+i]["id"].(string)
				done[id] = true
				next += i + 1
				continue
			}
		}
		p.create = append(p.create, w)
		for _, o := range current {
			if id, _ := o["id"].(string); o["description"] == description && !done[id] {
				p.replace = append(p.replace, id)
				done[id] = true
			}
		}
	}
	for _, o := range current {
		if id, _ := o["id"].(string); !done[id] {
			p.unused = append(p.unused, id)
		}
	}
	return p
}

// SetSendLimits sets all the sending limits of the mail server. It removes the limits of the
// other domains. The steps keep a limit on the mail server at each moment:
//
//  1. It makes the missing rate limits in their order, and removes the rate limits that they
//     replace. Then it reloads the settings: the mail server uses all the new rate limits from
//     that moment.
//  2. It changes the entries of the lookups, and reloads the lookups.
//  3. It removes the rate limits that nobody uses, and reloads the settings.
//
// It always reloads, so that a run after a failed reload repairs the state. A run that stops
// after a step leaves only rate limits that apply to nobody, and the next run removes them.
func (c *Client) SetSendLimits(ctx context.Context, l SendLimits) error {
	state, err := sendStateOf(l)
	if err != nil {
		return err
	}
	all, err := c.inboundThrottles(ctx)
	if err != nil {
		return err
	}
	var current []object
	for _, o := range all {
		if description, _ := o["description"].(string); strings.HasPrefix(description, sendPrefix) {
			current = append(current, o)
		}
	}
	plan := planThrottles(current, state.throttles)
	if err := c.replaceThrottles(ctx, plan.replace, plan.create); err != nil {
		return err
	}
	if err := c.reload(ctx, "ReloadSettings"); err != nil {
		return err
	}
	if err := c.setSendEntries(ctx, state.entries); err != nil {
		return err
	}
	if err := c.destroy(ctx, inboundThrottle, plan.unused...); err != nil {
		return err
	}
	return c.reload(ctx, "ReloadSettings")
}

// replaceThrottles removes the rate limits of replace and makes the rate limits of create, in
// one call when they fit. The mail server makes the objects of a call in the order of the call,
// and the keys of the call give that order: JSON has the keys of a map in alphabetical order.
// The changes apply only after the next reload of the settings.
func (c *Client) replaceThrottles(ctx context.Context, replace []string, create []object) error {
	for len(replace) > 0 || len(create) > 0 {
		args := object{}
		n := min(len(replace), lookupBatch)
		if n > 0 {
			args["destroy"] = replace[:n]
		}
		m := min(len(create), lookupBatch-n)
		values := object{}
		for i, v := range create[:m] {
			values[fmt.Sprintf("t%04d", i)] = v
		}
		if m > 0 {
			args["create"] = values
		}
		result, err := c.call(ctx, inboundThrottle+"/set", args)
		if err != nil {
			return err
		}
		notDestroyed, _ := result["notDestroyed"].(object)
		for _, id := range replace[:n] {
			if f := notDestroyed[id]; f != nil {
				if e := setError(inboundThrottle+"/set", f); e.Type != "notFound" {
					return e
				}
			}
		}
		notCreated, _ := result["notCreated"].(object)
		for key := range values {
			if f := notCreated[key]; f != nil {
				return setError(inboundThrottle+"/set", f)
			}
		}
		replace, create = replace[n:], create[m:]
	}
	return nil
}

// setSendEntries sets the entries of the lookups of the sending limits, and reloads the lookups.
func (c *Client) setSendEntries(ctx context.Context, want map[string]map[string]string) error {
	changes := lookupChanges{update: object{}}
	for _, lookup := range sortedKeys(want) {
		current, err := c.lookupEntries(ctx, lookup)
		if err != nil {
			return err
		}
		missing := map[string]string{}
		for key, value := range want[lookup] {
			missing[key] = value
		}
		for _, e := range current {
			value, ok := missing[e.key]
			switch {
			case !ok:
				changes.destroy = append(changes.destroy, e.id)
			case value != e.value:
				changes.update[e.id] = object{"value": value}
			}
			delete(missing, e.key)
		}
		for _, key := range sortedKeys(missing) {
			changes.create = append(changes.create, object{"namespace": lookup, "key": key, "value": missing[key], "isGlobPattern": false})
		}
	}
	return c.applyLookupChanges(ctx, changes)
}

// removeSendLimits removes the entries of a domain from the lookups of the sending limits, and
// reloads the lookups.
func (c *Client) removeSendLimits(ctx context.Context, domain string) error {
	changes := lookupChanges{update: object{}}
	for _, lookup := range []string{sendDomainLookup, sendMailboxLookup} {
		current, err := c.lookupEntries(ctx, lookup)
		if err != nil {
			return err
		}
		for _, e := range current {
			if strings.EqualFold(e.key, "@"+domain) {
				changes.destroy = append(changes.destroy, e.id)
			}
		}
	}
	return c.applyLookupChanges(ctx, changes)
}
