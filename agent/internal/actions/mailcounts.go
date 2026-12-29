package actions

import (
	"context"
	"log/slog"
	"maps"
	"sync"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/maillogs"
	"github.com/itbm/cloudfactory/agent/internal/panel"
)

// The counts of the mail that each mailbox sent (panel.MailReport.Senders). At each status
// report, the agent reads the new lines of the mail server from the journal (opMailJournal),
// and a maillogs.Counter counts the accepted recipients of each signed-in sender in each UTC
// hour, and the refusals by the sending limit of its mailbox and of its domain. The panel compares the counts with the sending limits
// (stalwart.Client.SetSendLimits).

const (
	// mailCountLimit is the time limit to read the new lines of the journal at each report.
	mailCountLimit = 15 * time.Second
	// throttleEvery is the shortest time between two reads of the throttles of the mail
	// server for an ID that the agent does not know.
	throttleEvery = time.Minute
	// maxThrottles is the largest number of descriptions of throttles that the agent keeps.
	maxThrottles = 10000
)

// throttleReader gives the description of each inbound throttle of the mail server, by its ID
// (stalwart.Client.Throttles).
type throttleReader interface {
	Throttles(ctx context.Context) (map[string]string, error)
}

// mailCounts is the state of the counts of the mail. The agent keeps it in memory: after a
// start, it reads the journal again from the start of the previous UTC hour.
type mailCounts struct {
	mu      sync.Mutex
	counter *maillogs.Counter
	// pos is the place in the journal of the next read: the read skips the pos.Same lines with
	// the time pos.At, because the counter has them.
	pos maillogs.Cursor
	// span is the time range of the next read, in microseconds, or 0 for a read up to the
	// time of the report. The agent estimates it from the last read that had all the lines of
	// its range, for about half of the lines of one read.
	span int64
	// current is true after the counter read up to the time of a report.
	current bool
	// throttles are the descriptions of the throttles. The delivery log uses them too.
	throttles throttleNames
}

// throttleNames keeps the descriptions of the inbound throttles of the mail server
// (maillogs.Builder.Throttle). It also keeps the descriptions of the throttles that the mail
// server removed: the journal still has their lines.
type throttleNames struct {
	mu    sync.Mutex
	names map[string]string
	read  time.Time
}

// lookup gives the description of a throttle from its ID. It reads the throttles of the mail
// server again when it does not know the ID, at most once each throttleEvery.
func (t *throttleNames) lookup(ctx context.Context, r throttleReader) func(id string) string {
	return func(id string) string {
		t.mu.Lock()
		if name, ok := t.names[id]; ok {
			t.mu.Unlock()
			return name
		}
		shouldRead := t.read.IsZero() || time.Since(t.read) >= throttleEvery
		t.mu.Unlock()
		if !shouldRead {
			return ""
		}
		names, err := r.Throttles(ctx)
		if err != nil {
			slog.Warn("read the throttles of the mail server", "err", err)
			return ""
		}
		t.mu.Lock()
		defer t.mu.Unlock()
		t.read = time.Now()
		if t.names == nil || len(t.names)+len(names) > maxThrottles {
			t.names = map[string]string{}
		}
		maps.Copy(t.names, names)
		return t.names[id]
	}
}

// mailSenders gives the counts of the mail of each sender in the current and in the previous
// UTC hour. It reads the new lines of the journal for at most mailCountLimit. It gives nil until
// it has read up to the time of a report once since the start of the agent.
func (d *Deps) mailSenders(ctx context.Context, r throttleReader) []panel.MailSenderCount {
	read := func(ctx context.Context, since, until int64, n int) (maillogs.Batch, error) {
		return d.mailJournal(ctx, mailJournalIn{Since: since, Until: until, Lines: n})
	}
	return d.obs.mail.senders(ctx, read, r, time.Now())
}

// senders reads the lines of the journal up to the time now, and gives the counts.
func (m *mailCounts) senders(ctx context.Context, read maillogs.Reader, r throttleReader, now time.Time) []panel.MailSenderCount {
	m.mu.Lock()
	defer m.mu.Unlock()
	ctx, cancel := context.WithTimeout(ctx, mailCountLimit)
	defer cancel()
	if m.counter == nil {
		m.counter = &maillogs.Counter{}
		m.pos = maillogs.Cursor{At: now.UTC().Truncate(time.Hour).Add(-time.Hour).UnixMicro()}
	}
	m.counter.Throttle = m.throttles.lookup(ctx, r)
	if err := m.readTo(ctx, read, now.UnixMicro()); err != nil {
		slog.Warn("read the log of the mail server for the counts of the mail", "err", err)
	} else {
		m.current = true
	}
	if !m.current {
		return nil
	}
	counts := m.counter.Counts(now)
	out := make([]panel.MailSenderCount, 0, len(counts))
	for _, c := range counts {
		out = append(out, panel.MailSenderCount{Address: c.Address, Hour: c.Hour, Sent: c.Sent, RefusedMailbox: c.RefusedMailbox, RefusedDomain: c.RefusedDomain})
	}
	return out
}

// readTo reads the lines of the journal from pos to the time end, the oldest first, and gives
// them to the counter. A read gives the newest lines of its range (maillogs.Reader). When the
// range has more lines than one read, the agent reads the first half of the range, and so on.
// It moves pos only after a read with all the lines of its range, to the last line of that
// read. It gives nil when it read up to end.
func (m *mailCounts) readTo(ctx context.Context, read maillogs.Reader, end int64) error {
	for {
		since, until := m.pos.At, end
		if since > end {
			return nil
		}
		if m.span > 0 && since+m.span < end {
			until = since + m.span
		}
		var batch maillogs.Batch
		for {
			var err error
			if batch, err = read(ctx, since, until, maillogs.MaxLines); err != nil {
				return err
			}
			if batch.Start || until == since {
				break
			}
			until = since + (until-since)/2
		}
		lines := skipCounted(batch.Lines, m.pos)
		for _, l := range lines {
			if e, ok := maillogs.Parse(l.Text); ok {
				m.counter.Add(time.UnixMicro(l.At), e)
			}
		}
		switch {
		case !batch.Start:
			// More lines than one read have the time pos.At: the counter skips the rest.
			m.pos = maillogs.Cursor{At: until + 1}
		case len(lines) > 0:
			m.pos = cursorAfter(lines, m.pos)
		case until < end:
			// The range has no new line.
			m.pos = maillogs.Cursor{At: until + 1}
		}
		if batch.Start {
			m.span = max((until-since)*maillogs.MaxLines/(2*max(int64(len(batch.Lines)), 1)), 1)
		}
		if until >= end {
			return nil
		}
		if err := ctx.Err(); err != nil {
			return err
		}
	}
}

// skipCounted removes the first lines with the time of pos that the counter has, and the lines
// before pos.
func skipCounted(lines []maillogs.Line, pos maillogs.Cursor) []maillogs.Line {
	n := pos.Same
	for len(lines) > 0 && (lines[0].At < pos.At || lines[0].At == pos.At && n > 0) {
		if lines[0].At == pos.At {
			n--
		}
		lines = lines[1:]
	}
	return lines
}

// cursorAfter gives the place after the last line of lines, which come after pos.
func cursorAfter(lines []maillogs.Line, pos maillogs.Cursor) maillogs.Cursor {
	at := lines[len(lines)-1].At
	c := maillogs.Cursor{At: at}
	for i := len(lines) - 1; i >= 0 && lines[i].At == at; i-- {
		c.Same++
	}
	if at == pos.At {
		c.Same += pos.Same
	}
	return c
}
