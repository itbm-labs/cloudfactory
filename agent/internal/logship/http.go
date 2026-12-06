package logship

import (
	"bytes"
	"context"
	"encoding/json"
	"net/http"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
)

// The HTTP sender: one POST of NDJSON for each batch, one JSON object for each entry. An entry
// of the access log has the fields of the access log. A line of a container has "text".
type httpSender struct {
	url    string
	creds  Credentials
	site   siteInfo
	client *http.Client
}

func newHTTPSender(f *Forwarder, site siteInfo) *httpSender {
	return &httpSender{url: f.URL, creds: f.Credentials, site: site, client: newHTTPClient()}
}

// httpEntry is one line of the NDJSON. The fields of Access come after "source". Its field
// "at" is the field of httpEntry.
type httpEntry struct {
	At        time.Time `json:"at"`
	Website   string    `json:"website"`
	WebsiteID string    `json:"websiteId"`
	Server    string    `json:"server,omitempty"`
	Source    string    `json:"source"`
	Text      string    `json:"text,omitempty"`
	*sitelogs.Access
}

// ndjson gives the body of a batch.
func ndjson(site siteInfo, batch []Entry) ([]byte, error) {
	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false)
	for i := range batch {
		e := &batch[i]
		if err := enc.Encode(httpEntry{At: e.At.UTC(), Website: site.label(), WebsiteID: site.websiteID, Server: site.hostname, Source: e.Source, Text: e.Text, Access: e.Access}); err != nil {
			return nil, err
		}
	}
	return buf.Bytes(), nil
}

func (s *httpSender) send(ctx context.Context, batch []Entry) error {
	body, err := ndjson(s.site, batch)
	if err != nil {
		return err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, s.url, bytes.NewReader(body))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/x-ndjson")
	req.Header.Set("User-Agent", userAgent)
	if s.creds.HeaderName != "" {
		req.Header.Set(s.creds.HeaderName, s.creds.HeaderValue)
	}
	return post(s.client, req)
}

func (s *httpSender) close() { s.client.CloseIdleConnections() }
