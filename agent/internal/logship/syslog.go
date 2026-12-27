package logship

import (
	"bytes"
	"context"
	"crypto/tls"
	"errors"
	"net"
	"net/url"
	"os"
	"strconv"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
)

// The syslog sender: RFC 5424 messages over TCP with TLS (RFC 5425), with octet-counting
// framing (RFC 6587). Each message has the facility "user". The severity is "info" for the
// access log and the output, and "err" for the errors.
const (
	syslogFacility = 1
	severityInfo   = 6
	severityError  = 3
	// maxAppName is the largest APP-NAME of RFC 5424.
	maxAppName = 48
)

type syslogSender struct {
	host, port string
	site       siteInfo
	conn       net.Conn
}

func newSyslogSender(f *Forwarder, site siteInfo) (*syslogSender, error) {
	u, err := url.Parse(f.URL)
	if err != nil || u.Port() == "" {
		return nil, errors.New("the address of the syslog server is not valid")
	}
	return &syslogSender{host: u.Hostname(), port: u.Port(), site: site}, nil
}

// connect opens a TLS connection, or checks that the open connection did not close. A syslog
// server closes a connection with no answer, so a write to a closed connection can succeed
// and lose the entries.
func (s *syslogSender) connect(ctx context.Context) error {
	if s.conn != nil {
		_ = s.conn.SetReadDeadline(time.Now().Add(time.Millisecond))
		var b [1]byte
		_, err := s.conn.Read(b[:])
		var ne net.Error
		if err == nil || !errors.As(err, &ne) || !ne.Timeout() {
			s.close()
		} else {
			_ = s.conn.SetReadDeadline(time.Time{})
		}
	}
	if s.conn != nil {
		return nil
	}
	raw, err := dialPublic(ctx, s.host, s.port)
	if err != nil {
		return err
	}
	conn := tls.Client(raw, tlsConfig(s.host))
	hctx, cancel := context.WithTimeout(ctx, dialTimeout)
	defer cancel()
	if err := conn.HandshakeContext(hctx); err != nil {
		raw.Close()
		return err
	}
	s.conn = conn
	return nil
}

func (s *syslogSender) send(ctx context.Context, batch []Entry) error {
	if err := s.connect(ctx); err != nil {
		return err
	}
	var buf bytes.Buffer
	for i := range batch {
		frame(&buf, s.site, &batch[i])
	}
	_ = s.conn.SetWriteDeadline(time.Now().Add(sendTimeout))
	stop := context.AfterFunc(ctx, func() { _ = s.conn.SetWriteDeadline(time.Unix(1, 0)) })
	_, err := s.conn.Write(buf.Bytes())
	stop()
	if err != nil {
		s.close()
		return err
	}
	return nil
}

func (s *syslogSender) close() {
	if s.conn != nil {
		s.conn.Close()
		s.conn = nil
	}
}

// frame adds one message with its length: "LEN SP MSG" (RFC 6587, octet counting).
//
//	<PRI>1 TIMESTAMP HOSTNAME APP-NAME PROCID MSGID STRUCTURED-DATA MSG
func frame(buf *bytes.Buffer, site siteInfo, e *Entry) {
	severity := severityInfo
	if e.Source == sitelogs.SourceError {
		severity = severityError
	}
	var m bytes.Buffer
	m.WriteString("<" + strconv.Itoa(syslogFacility*8+severity) + ">1 ")
	m.WriteString(e.At.UTC().Format("2006-01-02T15:04:05.000000Z07:00"))
	m.WriteByte(' ')
	m.WriteString(header(site.hostname, 255))
	m.WriteByte(' ')
	app := site.websiteName
	if len(app) > maxAppName {
		app = site.websiteID
	}
	m.WriteString(header(app, maxAppName))
	m.WriteString(" - ")
	m.WriteString(header(e.Source, 32))
	m.WriteString(" - ")
	m.WriteString(e.line())
	buf.WriteString(strconv.Itoa(m.Len()))
	buf.WriteByte(' ')
	buf.Write(m.Bytes())
}

// header gives a field of the header of a message: printable ASCII with no space, at most max
// bytes, or "-" (the NILVALUE).
func header(s string, max int) string {
	b := make([]byte, 0, min(len(s), max))
	for i := 0; i < len(s) && len(b) < max; i++ {
		if c := s[i]; c > ' ' && c < 0x7f {
			b = append(b, c)
		}
	}
	if len(b) == 0 {
		return "-"
	}
	return string(b)
}

// hostname gives the host name of the server for the entries.
func hostname() string {
	h, err := os.Hostname()
	if err != nil {
		return ""
	}
	return h
}
