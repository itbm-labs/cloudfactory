package main

import (
	"bytes"
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// teamPanel answers like the panel API for the team. Each call is "METHOD path body".
func teamPanel(t *testing.T, role string) (*app, *bytes.Buffer, *[]string) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		calls = append(calls, strings.TrimSpace(r.Method+" "+strings.TrimPrefix(r.URL.Path, "/api/v1")+" "+string(body)))
		w.Header().Set("Content-Type", "application/json")
		switch r.Method + " " + strings.TrimPrefix(r.URL.Path, "/api/v1") {
		case "GET /me":
			w.Write([]byte(`{"id":1,"email":"me@acme.example","role":"` + role + `"}`))
		case "GET /team":
			w.Write([]byte(`{"data":[{"id":1,"name":"Me","email":"me@acme.example","teamRole":"manager"},{"id":4,"name":"Dev","email":"dev@acme.example","teamRole":"collaborator"}],"roles":[]}`))
		case "POST /team":
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"id":5,"email":"kim@acme.example","teamRole":"viewer","temporaryPassword":"TempPassword12345678"}`))
		case "PATCH /team/4":
			w.Write([]byte(`{"id":4,"teamRole":"viewer"}`))
		case "DELETE /team/4":
			w.WriteHeader(http.StatusNoContent)
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	var out bytes.Buffer
	return &app{out: &out, err: &out, api: client.New(srv.URL, "cft_test"), poll: time.Millisecond}, &out, &calls
}

func TestTeamAddShowsTheTemporaryPassword(t *testing.T) {
	a, out, calls := teamPanel(t, "owner")
	if err := a.dispatch(context.Background(), []string{"team", "add", "--name", "Kim", "--email", "kim@acme.example", "--role", "viewer"}); err != nil {
		t.Fatal(err)
	}
	if got := last(calls); got != `POST /team {"email":"kim@acme.example","name":"Kim","teamRole":"viewer"}` {
		t.Fatalf("call = %s", got)
	}
	if !strings.Contains(out.String(), "TempPassword12345678") {
		t.Fatalf("output = %s", out.String())
	}
	if err := a.dispatch(context.Background(), []string{"team", "add", "--name", "Kim", "--email", "kim@acme.example"}); err == nil {
		t.Fatal("add with no role passed")
	}
}

func TestTeamFindsTheMemberByEmail(t *testing.T) {
	a, _, calls := teamPanel(t, "owner")
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"team", "set-role", "Dev@Acme.example", "viewer"}); err != nil {
		t.Fatal(err)
	}
	if got := last(calls); got != `PATCH /team/4 {"teamRole":"viewer"}` {
		t.Fatalf("call = %s", got)
	}
	if err := a.dispatch(ctx, []string{"team", "remove", "4"}); err != nil {
		t.Fatal(err)
	}
	if got := last(calls); got != `DELETE /team/4` {
		t.Fatalf("call = %s", got)
	}
	if err := a.dispatch(ctx, []string{"team", "remove", "nobody@acme.example"}); err == nil {
		t.Fatal("remove of an unknown member passed")
	}
}

// Audit finding F09: a change to the administrators sends the password and the code.
func TestTeamSendsThePasswordForAdministrators(t *testing.T) {
	t.Setenv("CF_PASSWORD", "my-password")
	a, _, calls := teamPanel(t, "administrator")
	if err := a.dispatch(context.Background(), []string{"team", "set-role", "4", "support", "--totp", "123456"}); err != nil {
		t.Fatal(err)
	}
	if got := last(calls); got != `PATCH /team/4 {"password":"my-password","teamRole":"support","totp":"123456"}` {
		t.Fatalf("call = %s", got)
	}
}

// Team roles: a collaborator of a website owner sees only the websites of its list.
func TestTeamSetsTheWebsitesOfAMember(t *testing.T) {
	a, _, calls := teamPanel(t, "owner")
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"team", "set-websites", "4", "--all"}); err != nil {
		t.Fatal(err)
	}
	if got := last(calls); got != `PATCH /team/4 {"websiteIds":null}` {
		t.Fatalf("call = %s", got)
	}
	if err := a.dispatch(ctx, []string{"team", "set-websites", "4"}); err == nil {
		t.Fatal("set-websites with no --all and no --website passed")
	}
}
