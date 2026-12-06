package main

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// deletedPanel answers the requests of the deleted websites and mailboxes. A restore of the
// website shows two steps, then the panel removes the record.
func deletedPanel(t *testing.T, fail bool) (*httptest.Server, *[]string) {
	var calls []string
	reads := 0
	const blog = `{"id":"DW1","name":"blog.acme.example","deletedAt":"2026-11-27T16:12:00+00:00","backupAt":"2026-11-27T16:10:00+00:00","removeAfter":"2026-12-27T16:12:00+00:00","databases":["blog_wp"]`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		if r.Method != http.MethodGet {
			calls = append(calls, r.Method+" "+r.URL.Path)
		}
		switch r.URL.Path {
		case "/api/v1/deleted-websites":
			reads++
			switch {
			case reads == 1 || fail && reads == 2:
				w.Write([]byte(`{"data":[` + blog + `,"restore":null}]}`))
			case fail:
				w.Write([]byte(`{"data":[` + blog + `,"restore":{"step":"data","error":"Restore the files of blog.acme.example: the snapshot is not in the repository."}}]}`))
			case reads <= 3:
				w.Write([]byte(`{"data":[` + blog + `,"restore":{"step":"website","error":null}}]}`))
			case reads == 4:
				w.Write([]byte(`{"data":[` + blog + `,"restore":{"step":"data","error":null}}]}`))
			default:
				w.Write([]byte(`{"data":[]}`))
			}
		case "/api/v1/deleted-websites/DW1/restore":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"website":{"id":"DW1"},"job":null,"notes":["The backup has no password hash of the database user blog_wp."]}`))
		case "/api/v1/deleted-mailboxes":
			w.Write([]byte(`{"data":[{"id":"DM1","address":"press@acme.example","deletedAt":"2026-11-24T11:30:00+00:00","backupAt":"2026-11-24T11:29:00+00:00","messages":2300,"removeAfter":"2026-12-24T11:30:00+00:00","encrypted":true}]}`))
		case "/api/v1/deleted-mailboxes/DM1/restore":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"mailbox":{"id":"DM1"},"password":"Kp7-vX2q-Lm9w","job":null}`))
		default:
			t.Errorf("unexpected %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestADeletedWebsiteComesBack(t *testing.T) {
	srv, calls := deletedPanel(t, false)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"websites", "deleted"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 2 || !strings.HasPrefix(row(lines[1]), "blog.acme.example 2026-11-27T16:12:00+00:00 2026-11-27T16:10:00+00:00") {
		t.Errorf("output:\n%s", out)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"websites", "undelete", "blog.acme.example"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"no password hash of the database user blog_wp", "Step: website\nStep: data\n", "Website blog.acme.example is restored."} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("output does not have %q:\n%s", want, out)
		}
	}
	if strings.Join(*calls, "\n") != "POST /api/v1/deleted-websites/DW1/restore" {
		t.Errorf("calls: %v", *calls)
	}
	if err := a.dispatch(ctx, []string{"websites", "undelete", "nothing.example"}); err == nil || !strings.Contains(err.Error(), "no deleted website") {
		t.Errorf("err = %v", err)
	}
}

func TestARestoreThatFailsTellsHowToTryAgain(t *testing.T) {
	srv, _ := deletedPanel(t, true)
	a, _ := testApp(srv)
	err := a.dispatch(context.Background(), []string{"websites", "undelete", "DW1"})
	if err == nil || !strings.Contains(err.Error(), "the snapshot is not in the repository") || !strings.Contains(err.Error(), "cf websites undelete blog.acme.example again") {
		t.Errorf("err = %v", err)
	}
}

func TestADeletedMailboxComesBackWithANewPassword(t *testing.T) {
	srv, calls := deletedPanel(t, false)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"mail", "mailboxes", "deleted"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "press@acme.example") || !strings.Contains(out.String(), "2300") {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"mail", "mailboxes", "undelete", "press@acme.example"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Password: Kp7-vX2q-Lm9w", "restores the messages of the newest backup", "keeps the password from before the removal"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("output does not have %q:\n%s", want, out)
		}
	}
	if strings.Join(*calls, "\n") != "POST /api/v1/deleted-mailboxes/DM1/restore" {
		t.Errorf("calls: %v", *calls)
	}
}
