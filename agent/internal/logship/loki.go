package logship

import (
	"bytes"
	"context"
	"encoding/json"
	"net/http"
	"slices"
	"strconv"
)

// The Loki sender: the push API of Grafana Loki, with JSON. Each source of a website is one
// stream, with the labels website, source and server. The agent uses basic authentication or
// a bearer token, and the header X-Scope-OrgID for a tenant.
type lokiSender struct {
	url    string
	creds  Credentials
	site   siteInfo
	client *http.Client
}

func newLokiSender(f *Forwarder, site siteInfo) *lokiSender {
	return &lokiSender{url: f.URL, creds: f.Credentials, site: site, client: newHTTPClient()}
}

type lokiStream struct {
	Stream map[string]string `json:"stream"`
	Values [][2]string       `json:"values"`
}

// lokiBody gives the body of a push: one stream for each source, the oldest entry first.
func lokiBody(site siteInfo, batch []Entry) ([]byte, error) {
	sorted := slices.Clone(batch)
	slices.SortStableFunc(sorted, func(a, b Entry) int { return a.At.Compare(b.At) })
	streams := map[string]*lokiStream{}
	var order []string
	for i := range sorted {
		e := &sorted[i]
		st := streams[e.Source]
		if st == nil {
			labels := map[string]string{"website": site.label(), "source": e.Source}
			if site.hostname != "" {
				labels["server"] = site.hostname
			}
			st = &lokiStream{Stream: labels}
			streams[e.Source] = st
			order = append(order, e.Source)
		}
		st.Values = append(st.Values, [2]string{strconv.FormatInt(e.At.UnixNano(), 10), e.line()})
	}
	body := struct {
		Streams []*lokiStream `json:"streams"`
	}{}
	for _, source := range order {
		body.Streams = append(body.Streams, streams[source])
	}
	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false)
	err := enc.Encode(body)
	return buf.Bytes(), err
}

func (s *lokiSender) send(ctx context.Context, batch []Entry) error {
	body, err := lokiBody(s.site, batch)
	if err != nil {
		return err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, s.url, bytes.NewReader(body))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("User-Agent", userAgent)
	switch {
	case s.creds.Username != "":
		req.SetBasicAuth(s.creds.Username, s.creds.Password)
	case s.creds.Token != "":
		req.Header.Set("Authorization", "Bearer "+s.creds.Token)
	}
	if s.creds.Tenant != "" {
		req.Header.Set("X-Scope-OrgID", s.creds.Tenant)
	}
	return post(s.client, req)
}

func (s *lokiSender) close() { s.client.CloseIdleConnections() }
