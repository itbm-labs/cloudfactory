package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestWebsitesTransfer(t *testing.T) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		}
		switch {
		case r.URL.Path == "/api/v1/websites" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running","serverId":"S1","customerId":"C1","unixUser":"shop_a1b2","runtime":{"image":"ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1"}}]}`))
		case r.URL.Path == "/api/v1/websites/W1/transfer":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"website":{"id":"W1","name":"shop.example","status":"running","serverId":"S1","customerId":"C2"},` +
				`"moved":{"websites":["shop.example","staging.shop.example"],"databaseServers":[{"id":"D1","name":"mariadb-2","port":3307,"previousName":"shop-db","previousPort":3306}],"mailDomains":["shop.example"],"dnsZones":[]},` +
				`"jobs":[{"id":"J1","title":"Give database server mariadb-2 to Harbour Books","state":"queued","steps":["Check the database server"],"step":0},` +
				`{"id":"J2","title":"Give website shop.example to Harbour Books","state":"queued","steps":["Write the units"],"step":0}]}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	defer srv.Close()
	a, out := testApp(srv)
	a.noWait = true

	if err := a.dispatch(context.Background(), []string{"websites", "transfer", "shop.example"}); err == nil || !strings.Contains(err.Error(), "--customer") {
		t.Errorf("a transfer with no customer: %v", err)
	}
	if err := a.dispatch(context.Background(), []string{"websites", "transfer", "shop.example", "--customer", "C2"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(context.Background(), []string{"websites", "transfer", "shop.example", "--customer", "C2", "--plan", "P2"}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(calls, ", "); got != `POST /api/v1/websites/W1/transfer {"customerId":"C2"}, POST /api/v1/websites/W1/transfer {"customerId":"C2","planId":"P2"}` {
		t.Errorf("calls = %s", got)
	}
	for _, want := range []string{
		"Website shop.example is a website of the customer C2 now.",
		"Websites that went with it: shop.example, staging.shop.example",
		"Mail domains that went with it: shop.example",
		"Database server shop-db went with it. It is mariadb-2 on port 3307 now, not shop-db on port 3306.",
		"Job J1 is in the queue: Give database server mariadb-2 to Harbour Books",
		"Job J2 is in the queue: Give website shop.example to Harbour Books",
	} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("the output has no %q:\n%s", want, out.String())
		}
	}
	if strings.Contains(out.String(), "DNS zones") {
		t.Errorf("the output names DNS zones that did not go:\n%s", out.String())
	}
}
