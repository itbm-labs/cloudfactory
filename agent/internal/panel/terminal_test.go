package panel

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"strconv"
	"sync/atomic"
	"testing"
	"time"
)

func TestOpenSSHSessionSendsTheFactsAndGivesTheSession(t *testing.T) {
	var body map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost || r.URL.Path != "/api/agent/v1/ssh-sessions" || r.Header.Get("Authorization") != "Bearer cfa_x" {
			t.Errorf("request %s %s %s", r.Method, r.URL.Path, r.Header.Get("Authorization"))
		}
		raw, _ := io.ReadAll(r.Body)
		body = nil
		if err := json.Unmarshal(raw, &body); err != nil {
			t.Errorf("body %s: %v", raw, err)
		}
		w.WriteHeader(http.StatusCreated)
		w.Write([]byte(`{"sessionId":"01JF0000000000000000000SSH"}`))
	}))
	defer srv.Close()
	c := New(srv.URL, "cfa_x", nil, "", "")

	id, err := c.OpenSSHSession(context.Background(), SSHSession{WebsiteID: "01JF0000000000000000000WEB", UnixUser: "acme_x7k2",
		Mode: "command", Command: "rsync --server .", Term: "xterm", Cols: 120, Rows: 40, ClientAddress: "192.0.2.10"})
	if err != nil || id != "01JF0000000000000000000SSH" {
		t.Fatalf("id %q, err %v", id, err)
	}
	want := map[string]any{"websiteId": "01JF0000000000000000000WEB", "unixUser": "acme_x7k2", "mode": "command",
		"command": "rsync --server .", "term": "xterm", "cols": 120.0, "rows": 40.0, "clientAddress": "192.0.2.10"}
	if len(body) != len(want) {
		t.Fatalf("body %v", body)
	}
	for k, v := range want {
		if body[k] != v {
			t.Fatalf("body %v: %s is %v, want %v", body, k, body[k], v)
		}
	}
	// A session with no terminal and no command sends only the necessary fields.
	if _, err := c.OpenSSHSession(context.Background(), SSHSession{WebsiteID: "W", UnixUser: "acme_x7k2", Mode: "sftp"}); err != nil {
		t.Fatal(err)
	}
	if len(body) != 3 || body["mode"] != "sftp" {
		t.Fatalf("body %v", body)
	}
}

func TestOpenSSHSessionNeedsASessionID(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusCreated)
		w.Write([]byte(`{}`))
	}))
	defer srv.Close()
	if _, err := New(srv.URL, "", nil, "", "").OpenSSHSession(context.Background(), SSHSession{Mode: "shell"}); err == nil {
		t.Fatal("an answer with no session ID gave no error")
	}
}

// The panel refuses a list of commands that is null (422), also in the heartbeat with no
// command.
func TestTheReportsOfASessionSendAnEmptyListOfCommands(t *testing.T) {
	var bodies []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		bodies = append(bodies, string(raw))
		w.Write([]byte(`{"ok":true}`))
	}))
	defer srv.Close()
	c := New(srv.URL, "", nil, "", "")
	if err := c.TerminalCommands(context.Background(), "S1", nil); err != nil {
		t.Fatal(err)
	}
	if err := c.TerminalCommands(context.Background(), "S1", []TerminalCommand{}); err != nil {
		t.Fatal(err)
	}
	at := time.Date(2026, 12, 6, 10, 0, 0, 0, time.UTC)
	if err := c.TerminalCommands(context.Background(), "S1", []TerminalCommand{{Command: "ls", At: at}}); err != nil {
		t.Fatal(err)
	}
	if err := c.TerminalEnd(context.Background(), "S1", TerminalEnd{Reason: "The shell ended.", StartedAt: at, EndedAt: at}); err != nil {
		t.Fatal(err)
	}
	want := []string{
		`{"commands":[]}`,
		`{"commands":[]}`,
		`{"commands":[{"command":"ls","at":"2026-12-06T10:00:00Z"}]}`,
		`{"reason":"The shell ended.","exitCode":null,"commands":[],"recording":"","recordingCut":false,"startedAt":"2026-12-06T10:00:00Z","endedAt":"2026-12-06T10:00:00Z"}`,
	}
	if len(bodies) != len(want) {
		t.Fatalf("bodies %q", bodies)
	}
	for i := range want {
		if bodies[i] != want[i] {
			t.Errorf("body %d is %s, want %s", i, bodies[i], want[i])
		}
	}
}

// The client does not try a session again when the panel has too many requests: the SSH
// client gets the text of the panel at once.
func TestOpenSSHSessionDoesNotTryAgainAfter429(t *testing.T) {
	var calls atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls.Add(1)
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(http.StatusTooManyRequests)
		w.Write([]byte(`{"message":"Too many requests. Try again in 58 seconds."}`))
	}))
	defer srv.Close()
	c := New(srv.URL, "", nil, "", "")
	c.Backoff = time.Millisecond
	_, err := c.OpenSSHSession(context.Background(), SSHSession{WebsiteID: "W", UnixUser: "acme_x7k2", Mode: "shell"})
	var se *StatusError
	if !errors.As(err, &se) || se.Status != http.StatusTooManyRequests || se.Message != "Too many requests. Try again in 58 seconds." {
		t.Fatalf("err %#v", err)
	}
	if calls.Load() != 1 {
		t.Errorf("%d calls, want 1", calls.Load())
	}
	// The other reports still try a 429 again.
	calls.Store(0)
	c.Retries = 2
	if err := c.TerminalCommands(context.Background(), "S1", nil); err == nil || errors.As(err, &se) {
		t.Fatalf("err %v", err)
	}
	if calls.Load() != 3 {
		t.Errorf("%d calls, want 3", calls.Load())
	}
}

// A refusal of the panel is a StatusError with the text of the panel. Its text stays as it was
// before StatusError.
func TestARefusalOfThePanelIsAStatusError(t *testing.T) {
	for status, message := range map[int]string{
		http.StatusConflict:            "The SSH shell of this website is off.",
		http.StatusNotFound:            "The session does not exist.",
		http.StatusUnprocessableEntity: "The term field format is invalid.",
		http.StatusMultipleChoices:     "",
	} {
		var calls atomic.Int32
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			calls.Add(1)
			w.Header().Set("Content-Type", "application/json")
			w.WriteHeader(status)
			if message != "" {
				json.NewEncoder(w).Encode(map[string]string{"message": message})
			}
		}))
		c := New(srv.URL, "", nil, "", "")
		c.Backoff = time.Millisecond
		err := c.TerminalCommands(context.Background(), "S1", nil)
		srv.Close()
		var se *StatusError
		if !errors.As(err, &se) || se.Status != status || se.Message != message {
			t.Fatalf("status %d: err %#v", status, err)
		}
		if want := "panel: /api/agent/v1/terminal-sessions/S1/commands: status " + strconv.Itoa(status) + ": " + message; err.Error() != want {
			t.Errorf("status %d: err %q, want %q", status, err, want)
		}
		if calls.Load() != 1 {
			t.Errorf("status %d: %d calls, want 1", status, calls.Load())
		}
	}
	// The client tries a request with the status 429 or 5xx again, and its error is not a
	// StatusError.
	for _, status := range []int{http.StatusTooManyRequests, http.StatusBadGateway} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(status) }))
		c := New(srv.URL, "", nil, "", "")
		c.Backoff, c.Retries = time.Millisecond, 1
		err := c.TerminalCommands(context.Background(), "S1", nil)
		srv.Close()
		var se *StatusError
		if err == nil || errors.As(err, &se) {
			t.Fatalf("status %d: err %v", status, err)
		}
	}
}
