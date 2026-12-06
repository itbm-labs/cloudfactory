package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func channelPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		}
		switch path := strings.TrimPrefix(r.URL.Path, "/api/v1"); {
		case path == "/notification-channels" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[{"id":"C1","scope":"personal","type":"slack","name":"#alerts","events":["job.failed"],"enabled":true,"target":"hooks.slack.com/…/a1B2","lastError":null,"lastSentAt":null},` +
				`{"id":"C2","scope":"panel","type":"discord","name":"Operations","events":["server.offline"],"enabled":false,"target":"discord.com/…/Ops7","lastError":"Discord answered with HTTP status 404.","lastSentAt":"2026-11-08T10:00:00Z"}],` +
				`"scopes":[{"scope":"personal","events":[{"event":"job.failed"},{"event":"uptime.down"}]},{"scope":"panel","events":[{"event":"server.offline"}]}],"limit":10}`))
		case path == "/notification-channels":
			if strings.Contains(string(body), `"type":"webhook"`) {
				w.WriteHeader(http.StatusCreated)
				w.Write([]byte(`{"id":"C3","type":"webhook","name":"Pager","target":"hooks.example.net/…/x1y2","secret":"s3cr3t"}`))
				return
			}
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"id":"C4","type":"telegram","name":"On-call","target":"chat -100223…66"}`))
		case path == "/notification-channels/C1/test":
			w.Write([]byte(`{"ok":true}`))
		case path == "/notification-channels/C2/test":
			w.WriteHeader(http.StatusUnprocessableEntity)
			w.Write([]byte(`{"ok":false,"message":"Discord answered with HTTP status 404. The answer is \"Unknown Webhook\"."}`))
		case path == "/notification-channels/C2" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusNoContent)
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	return srv, &calls
}

func TestNotificationChannels(t *testing.T) {
	srv, calls := channelPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"notifications", "channels", "list"}); err != nil {
		t.Fatal(err)
	}
	if lines := strings.Split(strings.TrimSpace(out.String()), "\n"); len(lines) != 3 || row(lines[1]) != "C1 personal slack #alerts on hooks.slack.com/…/a1B2 - -" ||
		!strings.Contains(lines[2], "off") || !strings.Contains(lines[2], "Discord answered with HTTP status 404.") {
		t.Errorf("output:\n%s", out)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"notifications", "channels", "test", "C1"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "The channel accepted the test message.") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"notifications", "channels", "test", "C2"}); err == nil || err.Error() != `the test message failed: Discord answered with HTTP status 404. The answer is "Unknown Webhook".` {
		t.Errorf("error: %v", err)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"notifications", "channels", "remove", "C2"}); err != nil {
		t.Fatal(err)
	}
	if (*calls)[len(*calls)-1] != "DELETE /api/v1/notification-channels/C2" || !strings.Contains(out.String(), "Removed the channel.") {
		t.Errorf("calls: %v\noutput:\n%s", *calls, out)
	}
}

func TestAddNotificationChannel(t *testing.T) {
	srv, calls := channelPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	// The URL comes from the environment, not from an argument. A webhook shows its secret one time.
	t.Setenv("CF_CHANNEL_URL", "https://hooks.example.net/in")
	if err := a.dispatch(ctx, []string{"notifications", "channels", "add", "--type", "webhook", "--name", "Pager", "--all-events"}); err != nil {
		t.Fatal(err)
	}
	want := `POST /api/v1/notification-channels {"enabled":true,"events":["job.failed","uptime.down"],"name":"Pager","scope":"personal","type":"webhook","url":"https://hooks.example.net/in"}`
	if (*calls)[len(*calls)-1] != want {
		t.Errorf("call:\n%s\nwant:\n%s", (*calls)[len(*calls)-1], want)
	}
	if !strings.Contains(out.String(), "Signing secret: s3cr3t\nCopy it now.") || !strings.Contains(out.String(), "cf notifications channels test C3") {
		t.Errorf("output:\n%s", out)
	}

	// The bot token of Telegram comes from the prompt.
	out.Reset()
	a.in = strings.NewReader("123456789:AAHtoken\n")
	if err := a.dispatch(ctx, []string{"notifications", "channels", "add", "--type", "telegram", "--name", "On-call", "--scope", "panel", "--event", "server.offline", "--chat-id", "-1002233445566", "--off"}); err != nil {
		t.Fatal(err)
	}
	want = `POST /api/v1/notification-channels {"botToken":"123456789:AAHtoken","chatId":"-1002233445566","enabled":false,"events":["server.offline"],"name":"On-call","scope":"panel","type":"telegram"}`
	if (*calls)[len(*calls)-1] != want {
		t.Errorf("call:\n%s\nwant:\n%s", (*calls)[len(*calls)-1], want)
	}
	if strings.Contains(out.String(), "AAHtoken") || strings.Contains(out.String(), "Signing secret") {
		t.Errorf("output:\n%s", out)
	}

	n := len(*calls)
	for _, args := range [][]string{
		{"--type", "slack", "--name", "x"},
		{"--type", "slack", "--name", "x", "--event", "job.failed", "--all-events"},
		{"--type", "telegram", "--name", "x", "--event", "job.failed"},
		{"--type", "slack", "--name", "x", "--scope", "account", "--all-events"},
	} {
		if err := a.dispatch(ctx, append([]string{"notifications", "channels", "add"}, args...)); err == nil {
			t.Errorf("%v: no error", args)
		}
	}
	if len(*calls) != n {
		t.Errorf("calls: %v", (*calls)[n:])
	}
}
