package maillogs

import (
	"cmp"
	"slices"
	"strings"
	"time"
)

// maxSignedIn is the largest number of signed-in SMTP connections that a Counter keeps.
const maxSignedIn = 50000

// Count is the mail of one sender in one hour.
type Count struct {
	// Sent is the number of accepted recipients. Each recipient counts as one email, as in
	// the throttles of the sending limits.
	Sent int
	// RefusedMailbox is the number of refusals by the sending limit of the mailbox
	// (SendMailboxThrottle): one for each refused recipient or MAIL FROM.
	RefusedMailbox int
	// RefusedDomain is the number of refusals by the sending limit of the domain
	// (SendDomainThrottle).
	RefusedDomain int
}

// SenderCount is the mail of one sender in one UTC hour.
type SenderCount struct {
	// Address is the mailbox that signed in, in lower case. For a message from the webmail, it
	// is the sender of the message (Counter).
	Address string
	// Hour is the start of the UTC hour.
	Hour time.Time
	Count
}

// Counter counts the mail that each signed-in sender sent in each UTC hour, for the sending
// limits (stalwart.Client.SetSendLimits). It reads the lines of the journal in the sequence of
// their times, and it keeps the counts of the current and of the previous hour.
//
// The sender of an SMTP connection is the mailbox of its auth.success line. The Counter keeps
// its own state for each signed-in connection: the connections of port 25 do not remove it, as
// they remove the state of a Builder (maxSessions).
//
// A message from the webmail goes through JMAP: its lines have no connection and no mailbox.
// Its sender is the sender of the message. The mail server accepts only an address of the
// mailbox that signed in as sender (mustMatchSender), so the sender is the mailbox or one of
// its aliases. When two messages from the webmail mix their lines (overlap), the Counter counts
// the recipients of the line of the queue, and a refusal at RCPT TO counts for no sender.
type Counter struct {
	// Throttle gives the description of an inbound throttle from its ID, or "" when the
	// description is not known (Builder.Throttle). Only a refusal of a throttle of the sending
	// limit of a mailbox or of a domain counts. The sending limit of the server is a limit of
	// the administrator, not of the customer: its refusals do not count.
	Throttle func(id string) string

	signedIn map[string]*sending
	webmail  sending
	mix      overlap
	// swept is the time of the last removal of the old connections.
	swept time.Time
	// latest is the newest hour of the counts.
	latest time.Time
	hours  map[time.Time]map[string]*Count
}

// sending is the state of one signed-in SMTP connection, or of the messages from the webmail.
type sending struct {
	seen time.Time
	// account is the mailbox that signed in. It is "" for the webmail.
	account string
	// sender is the sender of the last MAIL FROM.
	sender string
	// recipients is the number of accepted recipients since the last MAIL FROM. The mail
	// server writes no smtp.rcpt-to line for a refused recipient.
	recipients int
	// throttle is the ID of the throttle of the first line of a refusal, until the next line.
	throttle string
}

// Add reads one event, at the time of its line in the journal.
func (c *Counter) Add(at time.Time, e Event) {
	c.mix.see(at)
	s := c.state(at, e)
	if s == nil {
		if e.Name == "queue.authenticated-message-queued" {
			// A connection that signed in before the first line that the Counter read, or
			// longer ago than sessionAge.
			c.count(at, sender(e.Keys["from"])).Sent += max(len(addresses(e.Keys["to"])), 1)
		}
		return
	}
	webmail := s == &c.webmail
	throttle := s.throttle
	s.throttle = ""
	switch e.Name {
	case "smtp.ehlo", "smtp.rset":
		s.sender, s.recipients = "", 0
	case "smtp.mail-from":
		if webmail {
			c.mix.mailFrom(at)
		}
		s.sender, s.recipients = sender(e.Keys["from"]), 0
	case "smtp.rcpt-to":
		s.recipients += len(addresses(e.Keys["to"]))
	case "smtp.rate-limit-exceeded":
		if !limitAddress(e) {
			s.throttle = throttleID(e)
			return
		}
		who := s.account
		if webmail {
			// The refused sender at MAIL FROM, or the sender of the message at RCPT TO.
			who = s.sender
			if _, ok := e.Keys["from"]; ok {
				who = sender(e.Keys["from"])
			} else if c.mix.mixed {
				return
			}
		}
		if n := c.refusal(at, who, throttle); n != nil {
			*n++
		}
	case "queue.authenticated-message-queued":
		// The "to" of the event has the destinations of the aliases and of the forwarders,
		// not the addresses of RCPT TO.
		n, who := s.recipients, s.account
		if webmail {
			who = sender(e.Keys["from"])
			if c.mix.mixed || s.sender != who {
				n = 0
			}
		}
		if n == 0 {
			n = max(len(addresses(e.Keys["to"])), 1)
		}
		c.count(at, who).Sent += n
		s.sender, s.recipients = "", 0
		if webmail {
			c.mix.queued()
		}
	}
}

// refusal gives the count of the refusals of a sender by a throttle, or nil when the throttle
// is not of the sending limit of a mailbox or of a domain.
func (c *Counter) refusal(at time.Time, who, throttle string) *int {
	if throttle == "" || c.Throttle == nil {
		return nil
	}
	switch description := c.Throttle(throttle); {
	case strings.HasPrefix(description, SendMailboxThrottle):
		return &c.count(at, who).RefusedMailbox
	case strings.HasPrefix(description, SendDomainThrottle):
		return &c.count(at, who).RefusedDomain
	}
	return nil
}

// state gives the state of the connection of an event: of a signed-in connection, of the
// webmail, or nil. An auth.success line makes the state of its connection.
func (c *Counter) state(at time.Time, e Event) *sending {
	key := sessionKey(e)
	if key == "" {
		if !webmailEvent(e) {
			return nil
		}
		if at.Sub(c.webmail.seen) > sessionAge {
			c.webmail = sending{}
		}
		c.webmail.seen = at
		return &c.webmail
	}
	if at.Sub(c.swept) > time.Minute {
		c.forget(at)
	}
	if e.Name == "auth.success" {
		account := address(e.Keys["accountName"])
		if account == "" {
			delete(c.signedIn, key)
			return nil
		}
		if c.signedIn == nil {
			c.signedIn = map[string]*sending{}
		}
		if _, ok := c.signedIn[key]; !ok && len(c.signedIn) >= maxSignedIn {
			c.forget(at)
		}
		c.signedIn[key] = &sending{seen: at, account: account}
		return nil
	}
	s := c.signedIn[key]
	if s == nil {
		return nil
	}
	if at.Sub(s.seen) > sessionAge {
		delete(c.signedIn, key)
		return nil
	}
	s.seen = at
	return s
}

// forget removes the signed-in connections with no new line for sessionAge. When the Counter
// still has maxSignedIn connections, it removes the oldest half of them.
func (c *Counter) forget(at time.Time) {
	c.swept = at
	for key, s := range c.signedIn {
		if at.Sub(s.seen) > sessionAge {
			delete(c.signedIn, key)
		}
	}
	if len(c.signedIn) < maxSignedIn {
		return
	}
	seen := make([]time.Time, 0, len(c.signedIn))
	for _, s := range c.signedIn {
		seen = append(seen, s.seen)
	}
	slices.SortFunc(seen, time.Time.Compare)
	oldest := seen[len(seen)/2]
	for key, s := range c.signedIn {
		if !s.seen.After(oldest) {
			delete(c.signedIn, key)
		}
	}
}

// count gives the count of a sender in the hour of a time. The Counter keeps only the newest
// hour and the hour before it: the count of an older hour goes nowhere.
func (c *Counter) count(at time.Time, address string) *Count {
	hour := at.UTC().Truncate(time.Hour)
	if address == "" || hour.Before(c.latest.Add(-time.Hour)) {
		return &Count{}
	}
	if c.hours == nil {
		c.hours = map[time.Time]map[string]*Count{}
	}
	if hour.After(c.latest) {
		c.latest = hour
		for h := range c.hours {
			if h.Before(hour.Add(-time.Hour)) {
				delete(c.hours, h)
			}
		}
	}
	senders := c.hours[hour]
	if senders == nil {
		senders = map[string]*Count{}
		c.hours[hour] = senders
	}
	n := senders[address]
	if n == nil {
		n = &Count{}
		senders[address] = n
	}
	return n
}

// Counts gives the counts of the UTC hour of now and of the hour before it, in the sequence
// of the hours and then of the addresses. The counts are the totals of each hour.
func (c *Counter) Counts(now time.Time) []SenderCount {
	current := now.UTC().Truncate(time.Hour)
	var out []SenderCount
	for hour, senders := range c.hours {
		if hour.After(current) || hour.Before(current.Add(-time.Hour)) {
			continue
		}
		for address, n := range senders {
			out = append(out, SenderCount{Address: address, Hour: hour, Count: *n})
		}
	}
	slices.SortFunc(out, func(a, b SenderCount) int {
		return cmp.Or(a.Hour.Compare(b.Hour), cmp.Compare(a.Address, b.Address))
	})
	return out
}
