package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// customersPanel answers like the panel API for customers. Each call is "METHOD path body".
func customersPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		calls = append(calls, strings.TrimSpace(r.Method+" "+strings.TrimPrefix(r.URL.Path, "/api/v1")+" "+string(body)))
		w.Header().Set("Content-Type", "application/json")
		switch r.Method + " " + strings.TrimPrefix(r.URL.Path, "/api/v1") {
		case "GET /customers":
			w.Write([]byte(`{"data":[{"id":"C1","name":"Northwind Agency","email":"ops@northwind.example.com","role":"reseller","resellerId":null,"resellerName":null,"planId":"P1","suspended":false},{"id":"C2","name":"Fjord Web Studio","email":"studio@fjordweb.example.net","role":"reseller","resellerId":"C1","resellerName":"Northwind Agency","planId":"P2","suspended":false}],"meta":{"total":2}}`))
		case "POST /customers":
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"id":"C3","name":"Birch Florist"}`))
		case "PATCH /customers/C2":
			w.Write([]byte(`{"data":{"id":"C2","name":"Fjord Web Studio"}}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

// A sub-reseller shows the name of its direct reseller (docs/resellers.md).
func TestCustomersListShowsTheReseller(t *testing.T) {
	srv, _ := customersPanel(t)
	a, out := usersApp(srv)
	if err := a.dispatch(context.Background(), []string{"customers", "list"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 3 || !strings.Contains(lines[0], "RESELLERNAME") {
		t.Fatalf("output:\n%s", out)
	}
	if !strings.Contains(lines[2], "Fjord Web Studio") || !strings.Contains(lines[2], "Northwind Agency") {
		t.Errorf("the sub-reseller does not show its reseller:\n%s", out)
	}
}

// A reseller adds a reseller directly below itself.
func TestCustomersCreateReseller(t *testing.T) {
	srv, calls := customersPanel(t)
	a, _ := usersApp(srv)
	if err := a.dispatch(context.Background(), []string{"customers", "create", "--name", "Birch Florist", "--email", "hello@birchflorist.example.org", "--plan", "P2", "--role", "reseller"}); err != nil {
		t.Fatal(err)
	}
	if got := last(calls); got != `POST /customers {"email":"hello@birchflorist.example.org","name":"Birch Florist","planId":"P2","role":"reseller"}` {
		t.Errorf("call = %s", got)
	}
}

// An administrator or the direct reseller sets the plans that a reseller can give. An empty
// value sends an empty list, which removes all.
func TestCustomersSetAllowedPlans(t *testing.T) {
	srv, calls := customersPanel(t)
	a, out := usersApp(srv)
	ctx := context.Background()
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"customers", "set", "C2", "--allowed-plans", "P1,P2"}, `PATCH /customers/C2 {"allowedPlanIds":["P1","P2"]}`},
		{[]string{"customers", "set", "C2", "--allowed-plans", " P1 , ,P2,"}, `PATCH /customers/C2 {"allowedPlanIds":["P1","P2"]}`},
		{[]string{"customers", "set", "C2", "--allowed-plans", ""}, `PATCH /customers/C2 {"allowedPlanIds":[]}`},
		{[]string{"customers", "set", "C2", "--allowed-plans="}, `PATCH /customers/C2 {"allowedPlanIds":[]}`},
		{[]string{"customers", "set", "C2", "--plan", "P3"}, `PATCH /customers/C2 {"planId":"P3"}`},
		{[]string{"customers", "set", "C2", "--plan", "P3", "--allowed-plans", "P1"}, `PATCH /customers/C2 {"allowedPlanIds":["P1"],"planId":"P3"}`},
	} {
		if err := a.dispatch(ctx, c.args); err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		if got := last(calls); got != c.want {
			t.Errorf("%v: call = %s", c.args, got)
		}
	}
	if !strings.Contains(out.String(), "The customer is changed.") {
		t.Errorf("output:\n%s", out)
	}
}

func TestCustomersSetNeedsAChange(t *testing.T) {
	srv, calls := customersPanel(t)
	a, _ := usersApp(srv)
	err := a.dispatch(context.Background(), []string{"customers", "set", "C2"})
	if err == nil || err.Error() != "give --plan, --allowed-plans, --suspend or --unsuspend" {
		t.Errorf("error = %v", err)
	}
	if len(*calls) != 0 {
		t.Errorf("an incorrect command sent a request: %v", *calls)
	}
}
