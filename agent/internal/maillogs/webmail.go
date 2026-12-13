package maillogs

import "time"

// webmailAge is the longest time from the MAIL FROM line of a message from the webmail to its
// line of the queue, by the times of the lines.
const webmailAge = 30 * time.Second

// maxOpen is the largest number of open messages that an overlap keeps.
const maxOpen = 1000

// overlap finds the messages from the webmail that the mail server sends at the same time. The
// SMTP lines of a message from the webmail have no connection (webmailEvent), so the lines of
// two messages at the same time can mix. Then a line with no sender of its own, for example
// RCPT TO, can be of either sender.
//
// A message is open from its MAIL FROM line until its line of the queue, or until it is
// webmailAge old. A message that a limit refused has no line of the queue. The lines are mixed
// from a MAIL FROM line that comes while a different message is open, until no message is
// open. The reader does not know the lines before its first line: a message can be open at
// that time. The first line thus opens a message with no MAIL FROM line.
type overlap struct {
	started bool
	// open are the times of the MAIL FROM lines of the open messages, the oldest first.
	open []time.Time
	// mixed is true while the lines of two or more messages can mix.
	mixed bool
}

// see reads the time of a line of the input, before the line itself.
func (o *overlap) see(at time.Time) {
	if !o.started {
		o.started = true
		o.open = append(o.open, at)
	}
	n := 0
	for n < len(o.open) && at.Sub(o.open[n]) >= webmailAge {
		n++
	}
	o.open = o.open[n:]
	if len(o.open) == 0 {
		o.mixed = false
	}
}

// mailFrom reads a MAIL FROM line of a message from the webmail.
func (o *overlap) mailFrom(at time.Time) {
	if len(o.open) > 0 {
		o.mixed = true
	}
	if len(o.open) >= maxOpen {
		o.open = o.open[1:]
	}
	o.open = append(o.open, at)
}

// queued reads the line of the queue of a message from the webmail, after the line itself. The
// line does not tell which open message it ends: it ends the oldest.
func (o *overlap) queued() {
	if len(o.open) > 0 {
		o.open = o.open[1:]
	}
	if len(o.open) == 0 {
		o.mixed = false
	}
}
