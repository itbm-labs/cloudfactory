// Package logship sends the logs of the websites to services of the customers
// (docs/log-forwarding.md): the access log of the edge proxy, and the output and the errors of
// the containers of each website. A destination is a syslog server over TLS (RFC 5425), the
// push API of Grafana Loki, or an HTTP log intake that accepts NDJSON.
//
// The worker of the agent sends the entries. It never blocks the receiver of the access log or
// the reader of the containers: each destination has a bounded queue, and the worker drops and
// counts the entries that do not fit. The worker connects only to public addresses.
package logship

import (
	"errors"
	"fmt"
	"net/netip"
	"net/url"
	"slices"
	"strings"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The kinds of a destination.
const (
	KindSyslog = "syslog"
	KindLoki   = "loki"
	KindHTTP   = "http"
)

// Sources are the logs that a forwarder can send.
var Sources = []string{sitelogs.SourceAccess, sitelogs.SourceOutput, sitelogs.SourceError}

// Credentials are the credentials of a forwarder. Only the worker of the agent reads them.
type Credentials struct {
	Username    string `json:"username,omitempty"`
	Password    string `json:"password,omitempty"`
	Token       string `json:"token,omitempty"`
	Tenant      string `json:"tenant,omitempty"`
	HeaderName  string `json:"headerName,omitempty"`
	HeaderValue string `json:"headerValue,omitempty"`
}

// secrets gives the values that an error text must not show.
func (c Credentials) secrets() []string {
	var out []string
	for _, s := range []string{c.Password, c.Token, c.HeaderValue} {
		if s != "" {
			out = append(out, s)
		}
	}
	return out
}

// Forwarder is one destination of the logs of a website.
type Forwarder struct {
	ID          string      `json:"id"`
	Kind        string      `json:"kind"`
	URL         string      `json:"url"`
	Sources     []string    `json:"sources"`
	Enabled     bool        `json:"enabled"`
	Credentials Credentials `json:"credentials,omitzero"`
}

// wants reports whether the forwarder sends a source.
func (f *Forwarder) wants(source string) bool { return slices.Contains(f.Sources, source) }

// Site is the log forwarding of one website: the content of its file.
type Site struct {
	WebsiteID   string      `json:"websiteId"`
	WebsiteName string      `json:"websiteName"`
	UnixUser    string      `json:"unixUser"`
	Forwarders  []Forwarder `json:"forwarders"`
}

// Check checks each value. The agent does not trust the panel, and it checks a file that it
// reads again.
func (s *Site) Check() error {
	errs := []error{validate.ID(s.WebsiteID), validate.WebsiteName(s.WebsiteName), validate.UnixUser(s.UnixUser)}
	if len(s.Forwarders) > validate.MaxLogForwarders {
		errs = append(errs, fmt.Errorf("a website can have %d log forwarders", validate.MaxLogForwarders))
	}
	seen := map[string]bool{}
	for i := range s.Forwarders {
		f := &s.Forwarders[i]
		if err := f.Check(); err != nil {
			errs = append(errs, err)
			continue
		}
		if seen[f.ID] {
			errs = append(errs, errors.New("two log forwarders have the same ID"))
		}
		seen[f.ID] = true
	}
	return errors.Join(errs...)
}

// Check checks the values of one forwarder.
func (f *Forwarder) Check() error {
	if err := validate.ID(f.ID); err != nil {
		return err
	}
	var urlErr error
	switch f.Kind {
	case KindSyslog:
		urlErr = validate.LogForwardSyslogURL(f.URL)
	case KindLoki:
		urlErr = validate.LogForwardLokiURL(f.URL)
	case KindHTTP:
		urlErr = validate.LogForwardHTTPURL(f.URL)
	default:
		return fmt.Errorf("the kind of log forwarder %q is not valid: use syslog, loki or http", f.Kind)
	}
	if urlErr != nil {
		return urlErr
	}
	if err := checkHost(f.URL); err != nil {
		return err
	}
	if len(f.Sources) == 0 {
		return errors.New("a log forwarder needs at least one source: access, output or error")
	}
	for i, s := range f.Sources {
		if !slices.Contains(Sources, s) {
			return fmt.Errorf("the log source %q is not valid: use access, output or error", s)
		}
		if slices.Contains(f.Sources[:i], s) {
			return fmt.Errorf("the log source %q is in the list two times", s)
		}
	}
	return f.Credentials.check(f.Kind)
}

// checkHost refuses an IP address that is not public in the address of a destination. The
// agent checks the addresses of a host name each time that it connects (dialPublic).
func checkHost(raw string) error {
	u, err := url.Parse(raw)
	if err != nil {
		return errors.New("the address of the log forwarder is not valid")
	}
	if ip, err := netip.ParseAddr(u.Hostname()); err == nil && !allowAddress(ip) {
		return fmt.Errorf("the address %s is not a public address", ip)
	}
	return nil
}

func (c *Credentials) check(kind string) error {
	given := func(values ...string) bool {
		return slices.ContainsFunc(values, func(v string) bool { return v != "" })
	}
	var errs []error
	switch kind {
	case KindSyslog:
		if given(c.Username, c.Password, c.Token, c.Tenant, c.HeaderName, c.HeaderValue) {
			return errors.New("a syslog forwarder has no credentials: the agent uses TLS with no client certificate")
		}
	case KindLoki:
		if given(c.HeaderName, c.HeaderValue) {
			return errors.New("a Loki forwarder has no header: use a user name and a password, or a token")
		}
		if (c.Username == "") != (c.Password == "") {
			return errors.New("give the user name and the password of the Loki server, or neither")
		}
		if c.Token != "" && c.Username != "" {
			return errors.New("give a user name and a password, or a token, not both")
		}
		if c.Username != "" {
			errs = append(errs, validate.LogForwardUser(c.Username), validate.LogForwardSecret(c.Password))
		}
		if c.Token != "" {
			errs = append(errs, validate.LogForwardSecret(c.Token))
		}
		if c.Tenant != "" {
			errs = append(errs, validate.LogForwardTenant(c.Tenant))
		}
	case KindHTTP:
		if given(c.Username, c.Password, c.Token, c.Tenant) {
			return errors.New("an HTTP forwarder has one header as its credential")
		}
		if (c.HeaderName == "") != (c.HeaderValue == "") {
			return errors.New("give the name and the value of the header, or neither")
		}
		if c.HeaderName != "" {
			errs = append(errs, validate.LogForwardHeader(c.HeaderName), validate.LogForwardSecret(c.HeaderValue))
		}
	}
	return errors.Join(errs...)
}

// Entry is one entry of a log of a website.
type Entry struct {
	At time.Time
	// Source is sitelogs.SourceAccess, SourceOutput or SourceError.
	Source string
	// Text is the line of a container. An entry of the access log has Access.
	Text   string
	Access *sitelogs.Access
}

// size is the approximate size of the entry in a batch.
func (e *Entry) size() int {
	if a := e.Access; a != nil {
		return 200 + len(a.Client) + len(a.Method) + len(a.Host) + len(a.URI) + len(a.Proto) + len(a.UserAgent) + len(a.Referer)
	}
	return 80 + len(e.Text)
}

// line gives the entry as one line: the JSON of an entry of the access log, or the text of a
// line of a container.
func (e *Entry) line() string {
	if e.Access != nil {
		a := *e.Access
		a.At = e.At
		return strings.TrimSuffix(string(a.Line()), "\n")
	}
	return e.Text
}

// State is the state of one forwarder since the start of the agent.
type State struct {
	ID         string
	Sent       int64
	Dropped    int64
	LastError  string
	LastSentAt time.Time
}
