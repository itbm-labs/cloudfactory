package logship

import (
	"bytes"
	"context"
	"encoding/json"
	"log/slog"
	"strings"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
)

// maxFollowedLine is the largest line of "cf-agent log-follow" that the worker reads. The
// command cuts each text to sitelogs.MaxLineBytes, and JSON can make a text up to 6 times
// longer.
const maxFollowedLine = 6*sitelogs.MaxLineBytes + 256

// followSite reads the new lines of the log of the containers of a website until ctx ends. It
// starts the reader again when it ends, with a longer time after each failure.
func (m *Manager) followSite(ctx context.Context, websiteID, unixUser string, done chan struct{}) {
	defer close(done)
	opts := m.options()
	backoff := opts.minBackoff
	lastWarn := time.Time{}
	for ctx.Err() == nil {
		start := time.Now()
		w := &lineWriter{fn: func(e Entry) { m.route(websiteID, e) }}
		err := m.Follow(ctx, unixUser, w)
		if ctx.Err() != nil {
			return
		}
		// A reader that ran for some time is not a failure of its start.
		if time.Since(start) > time.Minute {
			backoff = opts.minBackoff
		}
		if err != nil && time.Since(lastWarn) > 10*time.Minute {
			lastWarn = time.Now()
			slog.Warn("the reader of the log of the containers of a website stopped; the agent starts it again", "website", websiteID, "err", err)
		}
		t := time.NewTimer(backoff)
		select {
		case <-ctx.Done():
			t.Stop()
			return
		case <-t.C:
		}
		backoff = min(backoff*2, opts.maxBackoff)
	}
}

// lineWriter reads the JSON lines of "cf-agent log-follow". The website user runs that command,
// so the worker checks each line again and drops a line that is not valid.
type lineWriter struct {
	fn   func(Entry)
	buf  []byte
	skip bool
}

func (w *lineWriter) Write(p []byte) (int, error) {
	n := len(p)
	for len(p) > 0 {
		i := bytes.IndexByte(p, '\n')
		if i < 0 {
			if !w.skip {
				w.buf = append(w.buf, p...)
				if len(w.buf) > maxFollowedLine {
					w.buf, w.skip = w.buf[:0], true
				}
			}
			break
		}
		line := p[:i]
		p = p[i+1:]
		if w.skip {
			w.skip = false
			continue
		}
		if len(w.buf) > 0 {
			line = append(w.buf, line...)
			w.buf = w.buf[:0]
		}
		if len(line) <= maxFollowedLine {
			w.line(line)
		}
	}
	return n, nil
}

func (w *lineWriter) line(b []byte) {
	var f sitelogs.Followed
	if json.Unmarshal(b, &f) != nil || (f.Source != sitelogs.SourceOutput && f.Source != sitelogs.SourceError) {
		return
	}
	if f.At.IsZero() {
		f.At = time.Now()
	}
	text := sitelogs.Clean(f.Text)
	if len(text) > sitelogs.MaxLineBytes {
		text = strings.ToValidUTF8(text[:sitelogs.MaxLineBytes], "")
	}
	w.fn(Entry{At: f.At.UTC(), Source: f.Source, Text: text})
}
