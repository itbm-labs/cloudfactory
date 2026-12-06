package mcp

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// apiCall is one request that the fake panel got.
type apiCall struct {
	Method, Path, Query string
	Body                map[string]any
}

// panel is a fake panel API for one owner or administrator.
type panel struct {
	mu     sync.Mutex
	role   string
	scopes []string
	calls  []apiCall
}

func newPanel(t *testing.T, role string, scopes ...string) (*panel, *client.Client) {
	p := &panel{role: role, scopes: scopes}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer cft_test" {
			w.WriteHeader(http.StatusUnauthorized)
			w.Write([]byte(`{"message":"Unauthenticated."}`))
			return
		}
		c := apiCall{Method: r.Method, Path: strings.TrimPrefix(r.URL.EscapedPath(), "/api/v1"), Query: r.URL.RawQuery}
		json.NewDecoder(r.Body).Decode(&c.Body)
		p.mu.Lock()
		if c.Path != "/me" {
			p.calls = append(p.calls, c)
		}
		p.mu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		switch r.Method + " " + c.Path {
		case "GET /me":
			json.NewEncoder(w).Encode(map[string]any{"id": 4, "role": p.role, "scopes": p.scopes, "brand": map[string]any{"name": "Cloudfactory"}})
		case "GET /websites":
			w.Write([]byte(`{"data":[{"id":"01m7cqzs80jjfnwd0000000001","name":"acme.example","status":"running"}],"meta":{"total":1},"links":{"next":null}}`))
		case "GET /websites/01m7cqzs80jjfnwd0000000001":
			w.Write([]byte(`{"data":{"id":"01m7cqzs80jjfnwd0000000001","name":"acme.example","status":"running","note":"café → ok","url":"https:\/\/acme.example\/","path":"C:\\\/"}}`))
		case "GET /websites/01m7cqzs80jjfnwd0000000001/snapshots":
			// An answer of more than MaxText bytes.
			var rows []string
			for i := range 2000 {
				rows = append(rows, fmt.Sprintf(`{"id":"snap-%04d","kind":"scheduled","sizeBytes":%d,"note":"é"}`, i, i*1000))
			}
			w.Write([]byte(`{"data":[` + strings.Join(rows, ",") + `]}`))
		case "GET /websites/01m7cqzs80jjfnwd0000000001/logs":
			// A large answer with spaces between the tokens, and the cursor after the entries.
			var rows []string
			for i := range 1000 {
				rows = append(rows, fmt.Sprintf(`{"at": "2026-11-01T10:00:%02dZ", "source": "access", "message": "GET /page-%04d %s"}`, i%60, i, strings.Repeat("x", 100)))
			}
			w.Write([]byte(`{"entries": [ ` + strings.Join(rows, ", ") + ` ], "next": "cursor-of-entry-1000", "summary": {"total": 4321}}`))
		case "GET /websites/01m7cqzs80jjfnwd0000000002":
			// A large answer with no list.
			w.Write([]byte(`{"data":{"id":"01m7cqzs80jjfnwd0000000002","note":"` + strings.Repeat("é", MaxText) + `"}}`))
		case "GET /websites/01m7cqzs80jjfnwd0000000001/deploy":
			w.Write([]byte(`{"source":{"repository":"git@example.com:acme/site.git","branch":"main","deployKey":"ssh-ed25519 AAAAkey","webhookUrl":"https:\/\/panel.example\/api\/v1\/hooks\/deploy\/HOOKTOKEN","webhookSecret":"HOOKSECRET","deployQueued":false},"releases":[{"id":"01relrelrelrelrelrelrel001","state":"ready"}]}`))
		case "POST /websites/01m7cqzs80jjfnwd0000000001/power":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":{"id":"01jobjobjobjobjobjobjob001","title":"Restart acme.example","state":"queued","steps":["Restart"],"step":0}}`))
		case "POST /dns-zones/01zonezonezonezonezone0001/records":
			if c.Body["value"] == "not an address" {
				w.WriteHeader(http.StatusUnprocessableEntity)
				w.Write([]byte(`{"message":"The value is not an IPv4 address.","errors":{"value":["The value is not an IPv4 address."]}}`))
				return
			}
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"record":{"id":"01recrecrecrecrecrecrec001","type":"A"},"jobs":[{"id":"01jobdnsdnsdnsdnsdnsdns001","title":"Change zone example.com","state":"queued"},{"id":"01jobdnsdnsdnsdnsdnsdns002","title":"Change zone example.com","state":"queued"}]}`))
		case "DELETE /dns-zones/01zonezonezonezonezone0001/records/01recrecrecrecrecrecrec001":
			w.WriteHeader(http.StatusNoContent)
		case "GET /servers":
			w.WriteHeader(http.StatusInternalServerError)
			w.Write([]byte(`{"message":"Server Error"}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return p, client.New(srv.URL, "cft_test")
}

func (p *panel) Calls() []apiCall {
	p.mu.Lock()
	defer p.mu.Unlock()
	return slices.Clone(p.calls)
}

func request(id int, method string, params any) string {
	m := map[string]any{"jsonrpc": "2.0", "id": id, "method": method}
	if params != nil {
		m["params"] = params
	}
	b, _ := json.Marshal(m)
	return string(b)
}

func initialize(version string) string {
	return request(0, "initialize", map[string]any{"protocolVersion": version, "capabilities": map[string]any{}, "clientInfo": map[string]any{"name": "test", "version": "1"}})
}

func callTool(id int, name string, args any) string {
	return request(id, "tools/call", map[string]any{"name": name, "arguments": args})
}

// serve runs a session with the lines and gives each line of the output.
func serve(t *testing.T, s *Server, lines ...string) []string {
	t.Helper()
	var out bytes.Buffer
	if err := s.Serve(context.Background(), strings.NewReader(strings.Join(lines, "\n")+"\n"), &out); err != nil {
		t.Fatal(err)
	}
	if out.Len() == 0 {
		return nil
	}
	return strings.Split(strings.TrimSuffix(out.String(), "\n"), "\n")
}

type answer struct {
	JSONRPC string          `json:"jsonrpc"`
	ID      json.RawMessage `json:"id"`
	Result  json.RawMessage `json:"result"`
	Error   *rpcError       `json:"error"`
}

func decode(t *testing.T, line string) answer {
	t.Helper()
	var a answer
	if err := json.Unmarshal([]byte(line), &a); err != nil || a.JSONRPC != "2.0" {
		t.Fatalf("not a JSON-RPC answer: %s", line)
	}
	return a
}

type result struct {
	Content           []content      `json:"content"`
	StructuredContent map[string]any `json:"structuredContent"`
	IsError           bool           `json:"isError"`
}

func toolResultOf(t *testing.T, line string) result {
	t.Helper()
	a := decode(t, line)
	if a.Error != nil {
		t.Fatalf("a JSON-RPC error, not a tool result: %+v", a.Error)
	}
	var r result
	if err := json.Unmarshal(a.Result, &r); err != nil || len(r.Content) == 0 || r.Content[0].Type != "text" {
		t.Fatalf("not a tool result: %s", a.Result)
	}
	return r
}

func newServer(t *testing.T, api *client.Client, opts Options) *Server {
	t.Helper()
	opts.API, opts.Version = api, "1.2.3"
	s, err := New(opts)
	if err != nil {
		t.Fatal(err)
	}
	return s
}

func TestInitializeNegotiatesTheVersion(t *testing.T) {
	_, api := newPanel(t, "owner", "websites:read")
	for asked, want := range map[string]string{"2025-11-25": "2025-11-25", "2025-06-18": "2025-06-18", "2025-03-26": "2025-03-26", "2024-11-05": "2024-11-05", "2099-01-01": "2025-11-25", "1.0": "2025-11-25"} {
		out := serve(t, newServer(t, api, Options{}), initialize(asked))
		var r struct {
			ProtocolVersion string `json:"protocolVersion"`
			Capabilities    struct {
				Tools *struct {
					ListChanged *bool `json:"listChanged"`
				} `json:"tools"`
			} `json:"capabilities"`
			ServerInfo   map[string]string `json:"serverInfo"`
			Instructions string            `json:"instructions"`
		}
		a := decode(t, out[0])
		if string(a.ID) != "0" || json.Unmarshal(a.Result, &r) != nil {
			t.Fatalf("%s: %s", asked, out[0])
		}
		if r.ProtocolVersion != want || r.ServerInfo["name"] != "cloudfactory" || r.ServerInfo["version"] != "1.2.3" || r.Instructions == "" {
			t.Errorf("%s: %s", asked, out[0])
		}
		if r.Capabilities.Tools == nil || r.Capabilities.Tools.ListChanged == nil || *r.Capabilities.Tools.ListChanged {
			t.Errorf("%s: capabilities %s", asked, a.Result)
		}
		if _, title := r.ServerInfo["title"]; title != (want >= "2025-06-18") {
			t.Errorf("%s: serverInfo %v", asked, r.ServerInfo)
		}
	}
	out := serve(t, newServer(t, api, Options{}), request(1, "initialize", map[string]any{}), request(2, "initialize", []int{1}))
	for _, line := range out {
		if a := decode(t, line); a.Error == nil || a.Error.Code != codeInvalidParams {
			t.Errorf("initialize with no version: %s", line)
		}
	}
}

func TestNotificationsGetNoAnswer(t *testing.T) {
	p, api := newPanel(t, "owner", "websites:read", "websites:write")
	out := serve(t, newServer(t, api, Options{AllowWrites: true}),
		`{"jsonrpc":"2.0","method":"notifications/initialized"}`,
		`{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":7}}`,
		`{"jsonrpc":"2.0","method":"notifications/unknown"}`,
		// A request with no id is a notification: the server does not run the tool.
		`{"jsonrpc":"2.0","method":"tools/call","params":{"name":"set_website_power","arguments":{"websiteId":"01m7cqzs80jjfnwd0000000001","action":"stop"}}}`,
		// An answer of the client to a request: the server sends no requests.
		`{"jsonrpc":"2.0","id":5,"result":{}}`,
		"",
		"   ",
	)
	if len(out) != 0 || len(p.Calls()) != 0 {
		t.Errorf("out = %q, calls = %v", out, p.Calls())
	}
}

func TestPing(t *testing.T) {
	_, api := newPanel(t, "owner")
	out := serve(t, newServer(t, api, Options{}), request(1, "ping", nil), `{"jsonrpc":"2.0","id":"a-string","method":"ping","params":{}}`)
	if len(out) != 2 || out[0] != `{"jsonrpc":"2.0","id":1,"result":{}}` || out[1] != `{"jsonrpc":"2.0","id":"a-string","result":{}}` {
		t.Errorf("out = %q", out)
	}
}

func listed(t *testing.T, line string) map[string]ToolInfo {
	t.Helper()
	var r struct {
		Tools      []ToolInfo `json:"tools"`
		NextCursor *string    `json:"nextCursor"`
	}
	a := decode(t, line)
	if a.Error != nil || json.Unmarshal(a.Result, &r) != nil || r.NextCursor != nil {
		t.Fatalf("tools/list: %s", line)
	}
	names := map[string]ToolInfo{}
	for _, tool := range r.Tools {
		names[tool.Name] = tool
	}
	return names
}

func TestToolsListShowsOnlyTheToolsOfTheToken(t *testing.T) {
	cases := []struct {
		name   string
		role   string
		scopes []string
		opts   Options
		want   []string
		absent []string
	}{
		{"a read-only token", "owner", []string{"websites:read", "dns:read"}, Options{},
			[]string{"list_websites", "get_website", "search_website_logs", "list_uptime_checks", "list_dns_zones", "get_dns_zone", "list_jobs", "get_job"},
			[]string{"list_backups", "list_databases", "list_notifications", "list_servers", "set_website_power", "create_dns_record"}},
		{"write tools need --allow-writes", "owner", []string{"websites:read", "websites:write", "dns:read", "dns:write"}, Options{},
			[]string{"list_websites", "get_dns_zone"},
			[]string{"set_website_power", "start_deploy", "create_dns_record", "delete_dns_record", "run_uptime_check"}},
		{"--allow-writes with write scopes", "owner", []string{"websites:read", "websites:write", "dns:read"}, Options{AllowWrites: true},
			[]string{"set_website_power", "start_deploy", "run_uptime_check", "start_wordpress_updates"},
			[]string{"create_dns_record", "delete_dns_record", "start_backup"}},
		{"--tools", "owner", []string{"websites:read", "websites:write", "dns:read"}, Options{AllowWrites: true, Tools: []string{"list_websites", " get_job", "set_website_power", "list_backups"}},
			[]string{"list_websites", "get_job", "set_website_power"},
			[]string{"get_website", "list_jobs", "list_backups", "run_uptime_check"}},
		{"servers for an administrator", "administrator", []string{"servers:read"}, Options{},
			[]string{"list_servers", "get_server", "list_jobs"},
			[]string{"list_websites"}},
		{"no servers for an owner with the scope", "owner", []string{"servers:read", "websites:read"}, Options{},
			[]string{"list_websites"},
			[]string{"list_servers", "get_server"}},
	}
	for _, c := range cases {
		_, api := newPanel(t, c.role, c.scopes...)
		out := serve(t, newServer(t, api, c.opts), initialize("2025-06-18"), request(1, "tools/list", nil))
		names := listed(t, out[1])
		for _, n := range c.want {
			if _, ok := names[n]; !ok {
				t.Errorf("%s: %s is not in the list", c.name, n)
			}
		}
		for _, n := range c.absent {
			if _, ok := names[n]; ok {
				t.Errorf("%s: %s is in the list", c.name, n)
			}
		}
	}

	// The fields of a tool depend on the version.
	_, api := newPanel(t, "owner", "websites:read")
	old := listed(t, serve(t, newServer(t, api, Options{}), initialize("2024-11-05"), request(1, "tools/list", map[string]any{}))[1])
	if tool := old["list_websites"]; tool.Annotations != nil || tool.Title != "" || tool.InputSchema["type"] != "object" {
		t.Errorf("2024-11-05: %+v", tool)
	}
	tool := listed(t, serve(t, newServer(t, api, Options{}), initialize("2025-11-25"), request(1, "tools/list", map[string]any{"cursor": ""}))[1])["list_websites"]
	if tool.Title != "List the websites" || tool.Annotations == nil || !tool.Annotations.ReadOnlyHint || tool.Annotations.OpenWorldHint {
		t.Errorf("2025-11-25: %+v", tool)
	}
	// All tools are on one page.
	out := serve(t, newServer(t, api, Options{}), request(1, "tools/list", map[string]any{"cursor": "2"}))
	if a := decode(t, out[0]); a.Error == nil || a.Error.Code != codeInvalidParams {
		t.Errorf("a cursor: %s", out[0])
	}
}

func TestToolsCallSendsTheRequestOfTheTool(t *testing.T) {
	p, api := newPanel(t, "owner", "websites:read", "websites:write", "dns:read", "dns:write")
	s := newServer(t, api, Options{AllowWrites: true})
	out := serve(t, s, initialize("2025-06-18"),
		callTool(1, "list_websites", map[string]any{"q": "acme", "status": "running", "page": 2}),
		callTool(2, "get_website", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001"}),
		callTool(3, "search_website_logs", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001", "status": "404,5xx", "summary": false, "limit": 20}),
		callTool(4, "create_dns_record", map[string]any{"zoneId": "01zonezonezonezonezone0001", "type": "A", "name": "www", "value": "203.0.113.10", "ttl": 300}),
		callTool(5, "delete_dns_record", map[string]any{"zoneId": "01zonezonezonezonezone0001", "recordId": "01recrecrecrecrecrecrec001"}),
		callTool(6, "start_wordpress_updates", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001", "all": true}),
		callTool(7, "list_jobs", map[string]any{"dnsZoneId": "01zonezonezonezonezone0001", "page": 2}),
	)
	want := []apiCall{
		{Method: "GET", Path: "/websites", Query: "page=2&q=acme&status=running"},
		{Method: "GET", Path: "/websites/01m7cqzs80jjfnwd0000000001"},
		{Method: "GET", Path: "/websites/01m7cqzs80jjfnwd0000000001/logs", Query: "limit=20&status=404%2C5xx&summary=0"},
		{Method: "POST", Path: "/dns-zones/01zonezonezonezonezone0001/records", Body: map[string]any{"type": "A", "name": "www", "value": "203.0.113.10", "ttl": 300.0}},
		{Method: "DELETE", Path: "/dns-zones/01zonezonezonezonezone0001/records/01recrecrecrecrecrecrec001"},
		{Method: "POST", Path: "/websites/01m7cqzs80jjfnwd0000000001/wordpress/updates", Body: map[string]any{"all": true}},
		{Method: "GET", Path: "/jobs", Query: "dnsZoneId=01zonezonezonezonezone0001&page=2"},
	}
	got := p.Calls()
	if len(got) != len(want) {
		t.Fatalf("calls = %+v", got)
	}
	for i := range want {
		a, _ := json.Marshal(got[i])
		b, _ := json.Marshal(want[i])
		if string(a) != string(b) {
			t.Errorf("call %d = %s, want %s", i+1, a, b)
		}
	}

	r := toolResultOf(t, out[2])
	if r.IsError || !strings.Contains(r.Content[0].Text, "\n  \"data\": {") || r.StructuredContent["data"].(map[string]any)["note"] != "café → ok" {
		t.Errorf("get_website = %+v", r)
	}
	// The text has no escaped slashes. An escaped backslash stays.
	if !strings.Contains(r.Content[0].Text, `"url": "https://acme.example/"`) || !strings.Contains(r.Content[0].Text, `"path": "C:\\/"`) || r.StructuredContent["data"].(map[string]any)["path"] != `C:\/` {
		t.Errorf("get_website = %s", r.Content[0].Text)
	}
	// A DNS change has a job for each DNS server.
	r = toolResultOf(t, out[4])
	if r.IsError || len(r.Content) != 2 || !strings.Contains(r.Content[1].Text, "01jobdnsdnsdnsdnsdnsdns002: Change zone example.com (queued)") {
		t.Errorf("create_dns_record = %+v", r)
	}
	// 204: no data.
	if r = toolResultOf(t, out[5]); r.IsError || r.StructuredContent != nil || !strings.Contains(r.Content[0].Text, "no data") {
		t.Errorf("delete_dns_record = %+v", r)
	}
	// The fake panel has no WordPress: the 404 of the panel is a tool error.
	if r = toolResultOf(t, out[6]); !r.IsError || r.Content[0].Text != "The panel answered with status 404: Not found." {
		t.Errorf("start_wordpress_updates = %+v", r)
	}
}

func TestAJobAnswerShowsTheJob(t *testing.T) {
	_, api := newPanel(t, "owner", "websites:write")
	for _, version := range []string{"2025-06-18", "2025-03-26"} {
		out := serve(t, newServer(t, api, Options{AllowWrites: true}), initialize(version),
			callTool(1, "set_website_power", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001", "action": "restart"}))
		r := toolResultOf(t, out[1])
		if r.IsError || len(r.Content) != 2 || !strings.Contains(r.Content[0].Text, `"id": "01jobjobjobjobjobjobjob001"`) || !strings.Contains(r.Content[1].Text, "get_job") {
			t.Errorf("%s: %+v", version, r)
		}
		structured := r.StructuredContent != nil && r.StructuredContent["job"].(map[string]any)["state"] == "queued"
		if structured != (version == "2025-06-18") {
			t.Errorf("%s: structuredContent = %v", version, r.StructuredContent)
		}
	}
}

func TestAnErrorOfThePanelIsAToolError(t *testing.T) {
	_, api := newPanel(t, "administrator", "dns:write", "servers:read")
	out := serve(t, newServer(t, api, Options{AllowWrites: true}),
		callTool(1, "create_dns_record", map[string]any{"zoneId": "01zonezonezonezonezone0001", "type": "A", "value": "not an address"}),
		callTool(2, "list_servers", nil),
		callTool(3, "get_job", map[string]any{"jobId": "01unknownjob00000000000000"}),
	)
	r := toolResultOf(t, out[0])
	if !r.IsError || r.Content[0].Text != "The panel answered with status 422:\nvalue: The value is not an IPv4 address." {
		t.Errorf("422 = %+v", r)
	}
	if r = toolResultOf(t, out[1]); !r.IsError || !strings.Contains(r.Content[0].Text, "status 500") {
		t.Errorf("500 = %+v", r)
	}
	if r = toolResultOf(t, out[2]); !r.IsError || !strings.Contains(r.Content[0].Text, "status 404") {
		t.Errorf("404 = %+v", r)
	}
}

func TestAHiddenToolIsRefused(t *testing.T) {
	p, api := newPanel(t, "owner", "websites:read", "websites:write", "servers:read")
	s := newServer(t, api, Options{Tools: []string{"list_websites", "set_website_power", "list_servers"}})
	out := serve(t, s,
		callTool(1, "set_website_power", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001", "action": "stop"}),
		callTool(2, "get_website", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001"}),
		callTool(3, "list_servers", map[string]any{}),
		callTool(4, "list_backups", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001"}),
		callTool(5, "drop_database", map[string]any{}),
	)
	for i, want := range []string{"--allow-writes", "not in the --tools list", "Only an administrator", "not in the --tools list"} {
		if r := toolResultOf(t, out[i]); !r.IsError || !strings.Contains(r.Content[0].Text, want) {
			t.Errorf("call %d = %+v, want %q", i+1, r, want)
		}
	}
	if a := decode(t, out[4]); a.Error == nil || a.Error.Code != codeInvalidParams || !strings.Contains(a.Error.Message, "drop_database") {
		t.Errorf("unknown tool = %s", out[4])
	}

	// A token with no scope for the tool.
	_, api = newPanel(t, "owner", "websites:read")
	out = serve(t, newServer(t, api, Options{}), callTool(1, "list_backups", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001"}))
	if r := toolResultOf(t, out[0]); !r.IsError || r.Content[0].Text != "The token does not have the scope backups:read that the tool list_backups needs." {
		t.Errorf("no scope = %+v", r)
	}
	if len(p.Calls()) != 0 {
		t.Errorf("the panel got %v", p.Calls())
	}
}

func TestInvalidArgumentsAreAToolError(t *testing.T) {
	p, api := newPanel(t, "owner", "websites:read")
	out := serve(t, newServer(t, api, Options{}),
		callTool(1, "get_website", map[string]any{"websiteId": "../servers"}),
		callTool(2, "get_website", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001/power"}),
		callTool(3, "get_website", map[string]any{}),
		callTool(4, "list_websites", map[string]any{"perPage": 1000}),
		callTool(5, "list_websites", []string{"a"}),
	)
	for i, line := range out {
		if r := toolResultOf(t, line); !r.IsError || !strings.HasPrefix(r.Content[0].Text, "Invalid arguments: ") {
			t.Errorf("call %d = %+v", i+1, r)
		}
	}
	if len(p.Calls()) != 0 {
		t.Errorf("the panel got %v", p.Calls())
	}
}

func TestALongAnswerIsCut(t *testing.T) {
	_, api := newPanel(t, "owner", "backups:read", "websites:read")
	out := serve(t, newServer(t, api, Options{}), initialize("2025-11-25"),
		callTool(1, "list_backups", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001"}),
		callTool(2, "search_website_logs", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001"}),
		callTool(3, "get_website", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000002"}),
	)
	// A list answer keeps the first items of the list, and stays JSON.
	for i, want := range []string{`of the 2000 items of "data"`, `of the 1000 items of "entries"`} {
		r := toolResultOf(t, out[i+1])
		text := r.Content[0].Text
		if r.IsError || r.StructuredContent != nil || len(text) > MaxText || len(text) < MaxText*9/10 || !json.Valid([]byte(text)) || len(r.Content) != 2 || !strings.Contains(r.Content[1].Text, want) {
			t.Errorf("call %d: len %d, structured %v, content %d, end %q", i+1, len(text), r.StructuredContent != nil, len(r.Content), text[max(0, len(text)-200):])
		}
	}
	// The fields after the list are in the text.
	logs := toolResultOf(t, out[2]).Content[0].Text
	if !strings.Contains(logs, `"next": "cursor-of-entry-1000"`) || !strings.Contains(logs, `"total": 4321`) || !strings.HasPrefix(logs, "{\n  \"entries\": [\n    {\n      \"at\"") {
		t.Errorf("logs = %q ... %q", logs[:100], logs[len(logs)-200:])
	}
	// An answer with no list is cut at a character.
	r := toolResultOf(t, out[3])
	text := r.Content[0].Text
	if r.IsError || r.StructuredContent != nil || len(text) > MaxText || len(r.Content) != 2 || !strings.HasPrefix(r.Content[1].Text, "The answer is cut at ") || !strings.HasPrefix(text, "{\n  \"data\": {") {
		t.Errorf("len %d, structured %v, content %+v", len(text), r.StructuredContent != nil, r.Content[1:])
	}
	if !json.Valid([]byte(out[3])) || strings.ContainsRune(text, '�') {
		t.Error("the cut text is not valid UTF-8")
	}
}

// The webhook address and its secret start a deploy with no token, so the model never gets
// them, also with a write token and in each protocol version.
func TestListDeploysHasNoWebhookSecret(t *testing.T) {
	_, api := newPanel(t, "owner", "websites:read", "websites:write")
	for _, version := range []string{"2025-11-25", "2025-03-26"} {
		out := serve(t, newServer(t, api, Options{}), initialize(version), callTool(1, "list_deploys", map[string]any{"websiteId": "01m7cqzs80jjfnwd0000000001"}))
		for _, secret := range []string{"HOOKTOKEN", "HOOKSECRET", "webhook"} {
			if strings.Contains(out[1], secret) {
				t.Errorf("%s: the answer has %s: %s", version, secret, out[1])
			}
		}
		r := toolResultOf(t, out[1])
		text := r.Content[0].Text
		if r.IsError || !strings.Contains(text, `"deployKey": "ssh-ed25519 AAAAkey",`+"\n"+`    "deployQueued": false`) || strings.Index(text, "repository") > strings.Index(text, "releases") {
			t.Errorf("%s: %s", version, text)
		}
		if version == "2025-11-25" && r.StructuredContent["source"].(map[string]any)["branch"] != "main" {
			t.Errorf("structuredContent = %v", r.StructuredContent)
		}
	}
}

func TestRedactRemovesOnlyThePath(t *testing.T) {
	path := []string{"source", "webhookSecret"}
	for in, want := range map[string]string{
		`{"source":{"a":1,"webhookSecret":"s","b":[2]},"c":"d"}`:    `{"source":{"a":1,"b":[2]},"c":"d"}`,
		`{"source":{"webhook\u0053ecret":"s","webhookSecret":"t"}}`: `{"source":{}}`,
		`{"source": null, "webhookSecret": "top"}`:                  `{"source":null,"webhookSecret":"top"}`,
		`{"source":["webhookSecret"]}`:                              `{"source":["webhookSecret"]}`,
		`[{"source":{"webhookSecret":"s"}}]`:                        `[{"source":{"webhookSecret":"s"}}]`,
		``:                                                          ``,
	} {
		if got := string(redact(json.RawMessage(in), path)); got != want {
			t.Errorf("%s: %s, want %s", in, got, want)
		}
	}
}

func TestAMeErrorFailsTheListAndTheCalls(t *testing.T) {
	_, api := newPanel(t, "owner", "websites:read")
	api.Token = "cft_wrong"
	out := serve(t, newServer(t, api, Options{}), request(1, "tools/list", nil), callTool(2, "list_websites", nil))
	if a := decode(t, out[0]); a.Error == nil || a.Error.Code != codeInternal || !strings.Contains(a.Error.Message, "status 401: Unauthenticated.") {
		t.Errorf("tools/list = %s", out[0])
	}
	if r := toolResultOf(t, out[1]); !r.IsError || !strings.Contains(r.Content[0].Text, "status 401") {
		t.Errorf("tools/call = %+v", r)
	}
}

func TestBadMessages(t *testing.T) {
	_, api := newPanel(t, "owner")
	out := serve(t, newServer(t, api, Options{}),
		`{"jsonrpc":"2.0","id":1,"method":"ping"`,
		`42`,
		`{"jsonrpc":"2.0","id":{"a":1},"method":"ping"}`,
		`{"jsonrpc":"2.0","id":null,"method":"ping"}`,
		`{"jsonrpc":"1.0","id":3,"method":"ping"}`,
		`{"jsonrpc":"2.0","id":4,"method":7}`,
		`{"jsonrpc":"2.0","id":5}`,
		request(6, "resources/list", nil),
		request(7, "tools/call", "list_websites"),
		request(8, "tools/call", map[string]any{"arguments": map[string]any{}}),
		request(9, "ping", nil),
	)
	want := []struct {
		id   string
		code int
	}{{"null", codeParse}, {"null", codeInvalidRequest}, {"null", codeInvalidRequest}, {"null", codeInvalidRequest}, {"3", codeInvalidRequest}, {"4", codeInvalidRequest}, {"5", codeInvalidRequest}, {"6", codeMethodNotFound}, {"7", codeInvalidParams}, {"8", codeInvalidParams}}
	if len(out) != len(want)+1 {
		t.Fatalf("out = %q", out)
	}
	for i, w := range want {
		if a := decode(t, out[i]); string(a.ID) != w.id || a.Error == nil || a.Error.Code != w.code || a.Result != nil {
			t.Errorf("line %d = %s, want id %s and code %d", i+1, out[i], w.id, w.code)
		}
	}
	// The server continues after the errors.
	if out[len(out)-1] != `{"jsonrpc":"2.0","id":9,"result":{}}` {
		t.Errorf("last = %s", out[len(out)-1])
	}
}

func TestAMessageThatIsTooLargeIsRefused(t *testing.T) {
	_, api := newPanel(t, "owner")
	big := `{"jsonrpc":"2.0","id":1,"method":"ping","params":{"x":"` + strings.Repeat("a", maxMessage) + `"}}`
	out := serve(t, newServer(t, api, Options{}), big, request(2, "ping", nil))
	if len(out) != 2 || decode(t, out[0]).Error.Code != codeInvalidRequest || out[1] != `{"jsonrpc":"2.0","id":2,"result":{}}` {
		t.Errorf("out = %.300q", out)
	}
}

func TestBatchesOnlyWithTheirVersion(t *testing.T) {
	_, api := newPanel(t, "owner")
	batch := "[" + request(1, "ping", nil) + `,{"jsonrpc":"2.0","method":"notifications/initialized"},` + request(2, "nothing", nil) + "]"
	out := serve(t, newServer(t, api, Options{}), initialize("2025-03-26"), batch, "[]", `[{"jsonrpc":"2.0","method":"notifications/initialized"}]`)
	if len(out) != 3 {
		t.Fatalf("out = %q", out)
	}
	var answers []answer
	if err := json.Unmarshal([]byte(out[1]), &answers); err != nil || len(answers) != 2 || string(answers[0].ID) != "1" || answers[1].Error.Code != codeMethodNotFound {
		t.Errorf("batch = %s", out[1])
	}
	if a := decode(t, out[2]); a.Error == nil || a.Error.Code != codeInvalidRequest {
		t.Errorf("empty batch = %s", out[2])
	}
	for _, version := range []string{"2025-06-18", "2025-11-25"} {
		out = serve(t, newServer(t, api, Options{}), initialize(version), batch)
		if a := decode(t, out[1]); a.Error == nil || a.Error.Code != codeInvalidRequest || !strings.Contains(a.Error.Message, version) {
			t.Errorf("%s: %s", version, out[1])
		}
	}
}

func TestTheServerEndsAtTheEndOfTheInputOrOfTheContext(t *testing.T) {
	_, api := newPanel(t, "owner")
	s := newServer(t, api, Options{})
	// The last line has no new line.
	var out bytes.Buffer
	if err := s.Serve(context.Background(), strings.NewReader(request(1, "ping", nil)), &out); err != nil || out.String() != `{"jsonrpc":"2.0","id":1,"result":{}}`+"\n" {
		t.Errorf("err = %v, out = %q", err, out.String())
	}

	r, w := io.Pipe()
	defer w.Close()
	ctx, cancel := context.WithCancel(context.Background())
	ended := make(chan error, 1)
	go func() { ended <- s.Serve(ctx, r, io.Discard) }()
	cancel()
	select {
	case err := <-ended:
		if !errors.Is(err, context.Canceled) {
			t.Errorf("err = %v", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("the server did not stop at the end of the context")
	}
}

func TestNewRefusesAnUnknownTool(t *testing.T) {
	if _, err := New(Options{Tools: []string{"list_websites", "drop_database"}}); err == nil || !strings.Contains(err.Error(), `no tool "drop_database"`) || !strings.Contains(err.Error(), "list_websites") {
		t.Errorf("err = %v", err)
	}
}
