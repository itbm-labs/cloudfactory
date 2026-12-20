package maillogs

import (
	"fmt"
	"maps"
	"regexp"
	"slices"
	"strings"
	"time"
	"unicode/utf8"
)

// The states of an entry: the set "mailLogStatuses" of schema/input-rules.json.
const (
	// Accepted: the mail server took the message from a different mail server or from a
	// mailbox.
	Accepted = "accepted"
	// Delivered: a mailbox or the mail server of the recipient has the message.
	Delivered = "delivered"
	// Junk: a mailbox has the message in its junk folder.
	Junk = "junk"
	// Deferred: the mail server, or the mail server of the sender, tries again later.
	Deferred = "deferred"
	// Bounced: the mail server stops and sends a bounce message to the sender.
	Bounced = "bounced"
	// Refused: the mail server refused the message or a recipient. The sender gets the error.
	Refused = "refused"
)

// Statuses are all states, in the sequence of the panel.
var Statuses = []string{Accepted, Delivered, Junk, Deferred, Bounced, Refused}

// Entry is one step of the delivery of a message.
type Entry struct {
	At     time.Time
	Status string
	// Event is the name of the event of the mail server, for example "delivery.delivered".
	Event   string
	QueueID string
	// Sender is the address of MAIL FROM. It is "" for a bounce message.
	Sender     string
	Recipients []string
	// Account is the mailbox that signed in and sent the message.
	Account string
	// Remote is the address of the client, or the host name of the mail server of the
	// recipient.
	Remote string
	// Code is the SMTP reply code, or 0.
	Code   int
	Detail string
	Size   int64

	// client is true when Remote is the address of a client of a mailbox, not of a different
	// mail server.
	client bool
	// addressed are the addresses that the client of the message sent in RCPT TO. The mail
	// server changes an alias or a forwarder to its destinations: the destinations are not
	// in addressed. It changes an address that does not exist to the catch-all address before
	// the log has it: the catch-all address is in addressed (Query.CatchAll). known is false
	// when the Builder does not have the start of the message.
	addressed []string
	known     bool
}

// sent reports whether the client of the message sent the address in RCPT TO. When the
// Builder does not have the start of the message, forwarded gives the destinations of the
// aliases and forwarders of the other customers.
func (e *Entry) sent(address string, forwarded map[string]bool) bool {
	if e.known {
		return slices.Contains(e.addressed, address)
	}
	return !forwarded[address]
}

// maxDetail is the largest size of the detail of an entry, in bytes.
const maxDetail = 1000

// The sources of the remote side.
const (
	remoteClient = "remoteIp"
	remoteServer = "hostname"
)

// rule tells how an event becomes an entry.
type rule struct {
	status string
	// remote is the key with the other side.
	remote string
	// session: the entry takes the sender, the recipients and the mailbox from the SMTP
	// session when the event does not have them.
	session bool
	// byCode: a reply code of 500 or more gives no entry, because the event
	// delivery.dsn-perm-fail follows for each recipient. A different code gives Deferred.
	byCode bool
	// byText: a detail that starts with "Permanent Failure" gives no entry, because the event
	// delivery.dsn-perm-fail follows for each recipient.
	byText bool
	// need is a key that the event must have. Without it, the event gives no entry.
	need string
	// ends: the event can end the message that the client sends now. The next message of the
	// connection starts with a new MAIL FROM.
	ends bool
	// detail is the text of the entry in place of the text of the event, or "".
	detail string
}

// The texts of the entries of the virus scan. The agent adds one milter to the mail server: the
// virus scanner (stalwart.Client.SetVirusScan). The scanner refuses a message with malware with
// a reply code. When the scanner does not answer, the mail server answers "451 4.3.5"
// (tempFailOnError). The events of the milter do not have these answers, so their texts do not
// tell what occurred. The event milter.parse-error gives no entry: the mail server ignores the
// bad parameter from the milter and accepts the message.
const (
	virusFound      = "The virus scan found malware in the message."
	virusScanFailed = "The virus scan did not answer. The sender can send the message again later."
)

// rules are the events of the delivery log. The mail server writes the other events too, for
// example each SMTP command: they give no entry.
var rules = map[string]rule{
	"delivery.auth-failed":               {status: Deferred, remote: remoteServer, byCode: true},
	"delivery.connect-error":             {status: Deferred, remote: remoteServer},
	"delivery.delivered":                 {status: Delivered, remote: remoteServer},
	"delivery.double-bounce":             {status: Bounced},
	"delivery.dsn-perm-fail":             {status: Bounced, remote: remoteServer},
	"delivery.dsn-temp-fail":             {status: Deferred, remote: remoteServer},
	"delivery.ehlo-rejected":             {status: Deferred, remote: remoteServer, byCode: true},
	"delivery.greeting-failed":           {status: Deferred, remote: remoteServer, byCode: true},
	"delivery.implicit-tls-error":        {status: Deferred, remote: remoteServer},
	"delivery.ip-lookup-failed":          {status: Deferred, remote: remoteServer, byText: true},
	"delivery.mail-from-rejected":        {status: Deferred, remote: remoteServer, byCode: true},
	"delivery.message-rejected":          {status: Deferred, remote: remoteServer, byCode: true},
	"delivery.mx-lookup-failed":          {status: Deferred, need: "causedBy"},
	"delivery.rcpt-to-failed":            {status: Deferred, remote: remoteServer},
	"delivery.rcpt-to-rejected":          {status: Deferred, remote: remoteServer, byCode: true},
	"delivery.start-tls-error":           {status: Deferred, remote: remoteServer},
	"message-ingest.error":               {status: Deferred},
	"message-ingest.ham":                 {status: Delivered},
	"message-ingest.spam":                {status: Junk},
	"milter.action-connection-failure":   {status: Deferred, remote: remoteClient, session: true, ends: true},
	"milter.action-discard":              {status: Refused, remote: remoteClient, session: true, ends: true},
	"milter.action-reject":               {status: Refused, remote: remoteClient, session: true, ends: true},
	"milter.action-reply-code":           {status: Refused, remote: remoteClient, session: true, ends: true, detail: virusFound},
	"milter.action-shutdown":             {status: Deferred, remote: remoteClient, session: true, ends: true},
	"milter.action-temp-fail":            {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"milter.disconnected":                {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"milter.frame-invalid":               {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"milter.frame-too-large":             {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"milter.io-error":                    {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"milter.timeout":                     {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"milter.tls-invalid-name":            {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"milter.unexpected-response":         {status: Deferred, remote: remoteClient, session: true, ends: true, detail: virusScanFailed},
	"mta-hook.action-discard":            {status: Refused, remote: remoteClient, session: true, ends: true},
	"mta-hook.action-reject":             {status: Refused, remote: remoteClient, session: true, ends: true},
	"queue.authenticated-message-queued": {status: Accepted, remote: remoteClient, session: true, ends: true},
	"queue.autogenerated-queued":         {status: Accepted},
	"queue.message-queued":               {status: Accepted, remote: remoteClient, ends: true},
	"queue.quota-exceeded":               {status: Refused, remote: remoteClient, session: true, ends: true},
	"queue.rate-limit-exceeded":          {status: Deferred},
	"sieve.action-reject":                {status: Refused, remote: remoteClient, session: true, need: "script"},
	"smtp.mail-from-unauthorized":        {status: Refused, remote: remoteClient, session: true},
	"smtp.mailbox-does-not-exist":        {status: Refused, remote: remoteClient, session: true},
	"smtp.message-too-large":             {status: Refused, remote: remoteClient, session: true, ends: true},
	"smtp.rcpt-to-greylisted":            {status: Deferred, remote: remoteClient, session: true},
	"smtp.relay-not-allowed":             {status: Refused, remote: remoteClient, session: true},
	"smtp.too-many-recipients":           {status: Refused, remote: remoteClient, session: true},
	"spam.classify":                      {status: Refused, remote: remoteClient, session: true, ends: true},
}

// BlockScript is the trusted Sieve script of the sender rules of the mail domains. It refuses a
// recipient at RCPT TO, and its answer has the address of the recipient (BlockReply).
const BlockScript = "cf-block"

// BlockReply is the answer of BlockScript to the RCPT TO of a recipient with a block rule for
// the sender. The script puts the address in place of "%s".
const BlockReply = "550 5.7.1 <%s> does not accept mail from this sender"

// blocked finds the recipient in an answer of BlockScript.
var blocked = regexp.MustCompile("^" + strings.Replace(regexp.QuoteMeta(BlockReply), "%s", "([^<>\\s]+)", 1) + "$")

// The descriptions of the throttles of the sending limits (stalwart.Client.SetSendLimits). The
// description of a throttle of a mailbox or of a domain ends with its limit, for example
// "cf-send-mailbox-200". SendThrottle is the start of all three.
const (
	SendThrottle        = "cf-send-"
	SendMailboxThrottle = SendThrottle + "mailbox-"
	SendDomainThrottle  = SendThrottle + "domain-"
	SendServerThrottle  = SendThrottle + "server"
)

// inboundThrottle is the start of the name of an inbound throttle in an event, before its ID.
const inboundThrottle = "MtaInboundThrottle with id "

// ExtraEvents are the events that the delivery log needs and that the mail server writes only
// at a level below "info". The agent sets the level "info" for them (stalwart.Client.Configure).
var ExtraEvents = []string{"sieve.action-reject", "smtp.mail-from-unauthorized", "smtp.rset", "spam.classify"}

// session is the state of one SMTP connection: the mailbox that signed in, and the sender
// and the recipients of the message that the client sends now.
type session struct {
	seen    time.Time
	account string
	// ehlo is true after EHLO, or after a command that comes after EHLO: the connection is
	// past its start.
	ehlo bool
	// mail is true after MAIL FROM: the session has all recipients of the message.
	mail       bool
	sender     string
	recipients []string
	// limit is the entry of the first line of a refusal of a throttle, until its second line
	// (Builder.rateLimit).
	limit *Entry
}

// reset forgets the message that the client sends now.
func (s *session) reset() {
	s.mail, s.sender, s.recipients = false, "", nil
}

// maxSessions is the largest number of SMTP connections that a Builder keeps.
const maxSessions = 5000

// maxQueued is the largest number of messages in the queue that a Builder keeps.
const maxQueued = 20000

// sessionAge is the time after which a Builder forgets an SMTP connection with no new line.
const sessionAge = 15 * time.Minute

// Builder reads the lines of the log in the sequence of their times, and gives the entries.
// An event of an SMTP connection, for example a refusal of the spam filter, often does not
// have the sender: the Builder keeps the state of each connection from the earlier lines.
//
// The Builder also keeps the addresses of RCPT TO for each message in the queue (Entry.sent).
//
// A message from the webmail goes through JMAP: its SMTP events have no connection. They share
// one state, webmail. When two messages from the webmail mix their lines (overlap), the state
// does not tell which message a line is of. Then the entry of the queue has the recipients of
// its own line, as for a message with no known start, and a refusal at RCPT TO has no sender.
type Builder struct {
	// Throttle gives the description of an inbound throttle from its ID, or "" when the
	// description is not known. It can be nil. The detail of a refusal of a throttle of the
	// sending limits tells which limit refused (SendThrottle).
	Throttle func(id string) string

	sessions map[string]*session
	webmail  session
	mix      overlap
	queued   map[string][]string
}

// Add reads one event, at the time of its line in the journal, and gives its entries. Most
// events give no entry or one entry. The first line of a refusal of a throttle waits for its
// second line (rateLimit). When the next event of the connection is not that line, the entry of
// the first line comes before the entry of the event.
func (b *Builder) Add(at time.Time, e Event) []Entry {
	b.mix.see(at)
	s := b.session(at, e)
	var out []Entry
	if s != nil && s.limit != nil && (e.Name != "smtp.rate-limit-exceeded" || !limitAddress(e)) {
		out = append(out, *s.limit)
		s.limit = nil
	}
	if entry, ok := b.add(at, e, s); ok {
		out = append(out, entry)
	}
	return out
}

// Flush gives the entries of the first lines of refusals that wait for their second line, at
// the end of the input. Search does not use it: the second line can come after its last read.
func (b *Builder) Flush() []Entry {
	var out []Entry
	for _, s := range append(slices.Collect(maps.Values(b.sessions)), &b.webmail) {
		if s.limit != nil {
			out = append(out, *s.limit)
			s.limit = nil
		}
	}
	slices.SortStableFunc(out, func(x, y Entry) int { return x.At.Compare(y.At) })
	return out
}

// add reads one event of the connection s, or of no connection when s is nil.
func (b *Builder) add(at time.Time, e Event, s *session) (Entry, bool) {
	switch e.Name {
	case "auth.success":
		if s != nil {
			s.account, s.ehlo = address(e.Keys["accountName"]), true
		}
		return Entry{}, false
	case "smtp.ehlo", "smtp.rset":
		if s != nil {
			s.reset()
			s.ehlo = true
		}
		return Entry{}, false
	case "smtp.mail-from":
		if s == &b.webmail {
			b.mix.mailFrom(at)
		}
		if s != nil {
			s.reset()
			s.mail, s.sender, s.ehlo = true, sender(e.Keys["from"]), true
		}
		return Entry{}, false
	case "smtp.rcpt-to":
		if s != nil {
			s.recipients, s.ehlo = append(s.recipients, addresses(e.Keys["to"])...), true
		}
		return Entry{}, false
	case "smtp.rate-limit-exceeded":
		return b.rateLimit(at, e, s)
	}
	r, ok := rules[e.Name]
	if !ok {
		return Entry{}, false
	}
	webmail := s == &b.webmail
	state := s
	if webmail && b.mix.mixed {
		// The state can be of a different message from the webmail.
		state = nil
	}
	out := Entry{At: at.UTC(), Status: r.status, Event: e.Name, QueueID: text(e.Keys["queueId"])}
	out.Recipients = addresses(e.Keys["to"])
	if v, ok := e.Keys["from"]; ok {
		out.Sender = sender(v)
	}
	if code, ok := e.Keys["code"].(int64); ok && code > 0 && code < 1000 {
		out.Code = int(code)
	}
	if size, ok := e.Keys["size"].(int64); ok && size > 0 {
		out.Size = size
	}
	if r.remote != "" {
		out.Remote = text(e.Keys[r.remote])
	}
	out.Detail = r.detail
	if out.Detail == "" {
		out.Detail = detail(e)
	}
	switch e.Name {
	case "spam.classify":
		// The spam filter writes this event for each message, also with the result of the
		// classifier: only a refusal is an entry.
		result, _ := e.Keys["result"].(string)
		if result != "reject" && result != "discard" {
			return Entry{}, false
		}
	case "smtp.mail-from-unauthorized":
		out.Sender = address(e.Keys["from"])
	case "sieve.action-reject":
		// A refusal of a recipient by a sender rule. A different trusted script gives no entry.
		m := blocked.FindStringSubmatch(text(e.Keys["details"]))
		if text(e.Keys["script"]) != BlockScript || m == nil {
			return Entry{}, false
		}
		out.Recipients = []string{address(m[1])}
	}
	if r.byCode && out.Code >= 500 || r.byText && strings.HasPrefix(out.Detail, "Permanent Failure") {
		return Entry{}, false
	}
	if _, ok := e.Keys[r.need]; r.need != "" && !ok {
		// For example delivery.mx-lookup-failed with no causedBy: the domain has no MX record,
		// and the mail server tries the domain itself.
		return Entry{}, false
	}
	if state != nil {
		if r.session {
			if _, ok := e.Keys["from"]; !ok {
				// An event with "from" is of the MAIL FROM command: the sender and the
				// recipients of the connection are of the message before it.
				if out.Sender == "" {
					out.Sender = state.sender
				}
				if len(out.Recipients) == 0 {
					out.Recipients = slices.Clone(state.recipients)
				}
			}
			out.Account = state.account
		}
		listener, _ := e.Keys["listenerId"].(string)
		out.client = state.account != "" || listener != "smtp"
		out.addressed, out.known = slices.Clone(out.Recipients), true
	}
	if e.Name == "queue.authenticated-message-queued" {
		out.client = true
	}
	switch {
	case strings.HasPrefix(e.Name, "queue.") && strings.HasSuffix(e.Name, "-queued"):
		out.addressed, out.known = nil, false
		switch {
		case e.Name == "queue.autogenerated-queued":
			// A message of a Sieve script, for example a redirect: the client of the sender
			// did not send the recipients.
			out.known = true
		case state != nil && state.mail && len(state.recipients) > 0 && (!webmail || state.sender == out.Sender):
			// The event has the destinations of the aliases and the forwarders: the entry has
			// the addresses of RCPT TO. A line of the queue of the webmail with a different
			// sender than the state is of a different message.
			out.Recipients = slices.Clone(state.recipients)
			out.addressed, out.known = slices.Clone(state.recipients), true
		}
		if out.known && out.QueueID != "" {
			b.queue(out.QueueID, out.addressed)
		}
		if webmail {
			b.mix.queued()
		}
	case s == nil && out.QueueID != "":
		out.addressed, out.known = b.queued[out.QueueID]
	}
	if r.ends && s != nil {
		s.reset()
	}
	return out, true
}

// queue keeps the addresses of RCPT TO of a message in the queue.
func (b *Builder) queue(id string, addressed []string) {
	if b.queued == nil || len(b.queued) >= maxQueued {
		b.queued = map[string][]string{}
	}
	if addressed == nil {
		addressed = []string{}
	}
	b.queued[id] = addressed
}

// session gives the state of the SMTP connection of an event, or nil for an event with no
// connection, for example a delivery from the queue. An SMTP event of a message from the
// webmail has no connection: it gives the state webmail.
func (b *Builder) session(at time.Time, e Event) *session {
	key := sessionKey(e)
	if key == "" {
		if !webmailEvent(e) {
			return nil
		}
		if at.Sub(b.webmail.seen) > sessionAge {
			b.webmail = session{}
		}
		b.webmail.seen = at
		return &b.webmail
	}
	if b.sessions == nil {
		b.sessions = map[string]*session{}
	}
	s := b.sessions[key]
	if s != nil && at.Sub(s.seen) > sessionAge {
		s = nil
	}
	if s == nil {
		if len(b.sessions) >= maxSessions {
			b.forget(at)
		}
		s = &session{}
		b.sessions[key] = s
	}
	s.seen = at
	return s
}

// forget removes the connections with no new line for sessionAge, or all connections when
// all are newer.
func (b *Builder) forget(at time.Time) {
	for key, s := range b.sessions {
		if at.Sub(s.seen) > sessionAge {
			delete(b.sessions, key)
		}
	}
	if len(b.sessions) >= maxSessions {
		clear(b.sessions)
	}
}

// sessionKey gives the key of the SMTP connection of an event, or "" for an event with no
// connection.
func sessionKey(e Event) string {
	listener, _ := e.Keys["listenerId"].(string)
	ip, port := text(e.Keys["remoteIp"]), text(e.Keys["remotePort"])
	if listener == "" || ip == "" || port == "" {
		return ""
	}
	return listener + " " + ip + " " + port
}

// webmailEvent reports whether an event with no connection is a step of a message from the
// webmail: an SMTP event, or the queue of a message of a mailbox.
func webmailEvent(e Event) bool {
	_, listener := e.Keys["listenerId"]
	return !listener && (strings.HasPrefix(e.Name, "smtp.") || e.Name == "queue.authenticated-message-queued")
}

// rateLimit reads a line of a refusal of an inbound throttle. A refusal at MAIL FROM or at
// RCPT TO writes two lines: first the throttle (with its name, limit and period), then the
// refused address (from or to). The second line gives one entry, with the detail of the first
// line. Its recipient is only the refused address: the recipients of the connection before it
// are accepted. A refusal at the start of a connection, before EHLO, writes only the first
// line, and that line gives the entry.
func (b *Builder) rateLimit(at time.Time, e Event, s *session) (Entry, bool) {
	out := Entry{At: at.UTC(), Status: Refused, Event: e.Name, Remote: text(e.Keys[remoteClient])}
	if s != nil {
		out.Sender, out.Account = s.sender, s.account
		if s == &b.webmail && b.mix.mixed {
			// The sender of the state can be of a different message from the webmail.
			out.Sender = ""
		}
		listener, _ := e.Keys["listenerId"].(string)
		out.client = s.account != "" || listener != "smtp"
		out.known = true
	}
	if !limitAddress(e) {
		out.Detail = limitDetail(e, b.Throttle)
		if s == nil || s != &b.webmail && !s.ehlo {
			return out, true
		}
		s.limit = &out
		return Entry{}, false
	}
	out.Detail = clean(e.Text)
	if s != nil && s.limit != nil {
		out.Detail = s.limit.Detail
		s.limit = nil
	}
	if _, ok := e.Keys["from"]; ok {
		out.Sender = sender(e.Keys["from"])
	}
	out.Recipients = addresses(e.Keys["to"])
	if out.known {
		out.addressed = slices.Clone(out.Recipients)
	}
	return out, true
}

// limitAddress reports whether a line of a refusal of a throttle is the second line, with the
// refused address.
func limitAddress(e Event) bool {
	_, from := e.Keys["from"]
	_, to := e.Keys["to"]
	return from || to
}

// throttleID gives the ID of the inbound throttle of the first line of a refusal, or "".
func throttleID(e Event) string {
	name, _ := e.Keys["name"].(string)
	id, ok := strings.CutPrefix(name, inboundThrottle)
	if !ok {
		return ""
	}
	return id
}

// limitDetail gives the text of a refusal of a throttle, with its limit and its period. For a
// throttle of the sending limits, the text tells which limit refused. throttle can be nil.
func limitDetail(e Event, throttle func(id string) string) string {
	limit, ok := e.Keys["limit"].(int64)
	if !ok {
		return clean(e.Text)
	}
	description := ""
	if id := throttleID(e); id != "" && throttle != nil {
		description = throttle(id)
	}
	every := period(e.Keys["period"])
	switch {
	case strings.HasPrefix(description, SendMailboxThrottle):
		return fmt.Sprintf("Sending limit of the mailbox: %d emails%s", limit, every)
	case strings.HasPrefix(description, SendDomainThrottle):
		return fmt.Sprintf("Sending limit of the domain: %d emails%s", limit, every)
	case description == SendServerThrottle:
		return fmt.Sprintf("Sending limit of the server: %d emails%s", limit, every)
	}
	return fmt.Sprintf("Rate limit: %d%s", limit, every)
}

// period gives the text of the period of a throttle, for example " each hour" for "3600000ms",
// or "" when the value is not a period.
func period(v any) string {
	s, _ := v.(string)
	d, err := time.ParseDuration(s)
	if err != nil || d <= 0 {
		return ""
	}
	for _, u := range []struct {
		size      time.Duration
		one, many string
	}{{24 * time.Hour, "day", "days"}, {time.Hour, "hour", "hours"}, {time.Minute, "minute", "minutes"}, {time.Second, "second", "seconds"}} {
		if d%u.size == 0 {
			if n := d / u.size; n > 1 {
				return fmt.Sprintf(" each %d %s", n, u.many)
			}
			return " each " + u.one
		}
	}
	return " each " + d.String()
}

// detail gives the text of an entry: the reply of the other side, the reason of the event,
// or the description of the event.
func detail(e Event) string {
	for _, key := range []string{"details", "reason", "causedBy"} {
		switch v := e.Keys[key].(type) {
		case string:
			if v != "" {
				return clean(v)
			}
		case *Event:
			if d, ok := v.Keys["details"].(string); ok && d != "" {
				return clean(v.Text + ": " + d)
			}
			return clean(v.Text)
		case []any:
			var parts []string
			for _, item := range v {
				if s, ok := item.(string); ok && s != "" {
					parts = append(parts, s)
				}
			}
			if len(parts) > 0 {
				return clean(strings.Join(parts, "; "))
			}
		}
	}
	if e.Name == "queue.rate-limit-exceeded" {
		return limitDetail(e, nil)
	}
	return clean(e.Text)
}

// text gives a value as a text: a string, a number or an IP address.
func text(v any) string {
	switch t := v.(type) {
	case string:
		return clean(t)
	case int64:
		return fmt.Sprint(t)
	}
	return ""
}

// sender gives the address of MAIL FROM: "" for the null sender "<>" of a bounce message.
func sender(v any) string {
	s := address(v)
	if s == "<>" {
		return ""
	}
	return s
}

// address gives a mail address in lower case. The mail server writes the recipient of a
// double bounce as "<name@domain> (the error)".
func address(v any) string {
	s, ok := v.(string)
	if !ok {
		return ""
	}
	s = strings.TrimSpace(s)
	if strings.HasPrefix(s, "<") {
		if end := strings.IndexByte(s, '>'); end > 1 && (end == len(s)-1 || strings.HasPrefix(s[end+1:], " (")) {
			s = s[1:end]
		}
	}
	if len(s) > 320 {
		return ""
	}
	return strings.ToLower(clean(s))
}

// addresses gives the addresses of a value that is one address or a list.
func addresses(v any) []string {
	switch t := v.(type) {
	case string:
		if a := address(t); a != "" {
			return []string{a}
		}
	case []any:
		var out []string
		for _, item := range t {
			if a := address(item); a != "" && a != "<>" {
				out = append(out, a)
			}
		}
		return out
	}
	return nil
}

// clean gives a text with no control character and no invalid UTF-8, at most maxDetail bytes.
// The sender and the other mail server control the text, and a person with more rights reads
// it, also in a terminal (adversarial review, finding G5-09).
func clean(s string) string {
	s = strings.ToValidUTF8(s, "�")
	s = strings.Map(func(r rune) rune {
		switch {
		case r == '\t' || r == '\n' || r == '\r':
			return ' '
		case r < 0x20 || r == 0x7f || r >= 0x80 && r < 0xa0 || r == 0x2028 || r == 0x2029:
			return '�'
		}
		return r
	}, s)
	s = strings.TrimSpace(s)
	if len(s) <= maxDetail {
		return s
	}
	cut := maxDetail
	for cut > 0 && !utf8.RuneStart(s[cut]) {
		cut--
	}
	return s[:cut] + "…"
}
