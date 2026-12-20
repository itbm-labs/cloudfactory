package stalwart

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/http/httptest"
	"net/smtp"
	"net/textproto"
	"os"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

// fakeLimits is a management API that keeps the objects of each kind in the order in which it
// made them, as the real server does. It makes the objects of one call in the order of the keys
// of the call. It records each change of a rate limit and of a lookup entry, and each reload.
// Like the real server, it gives at most getLimit objects for a /get with no IDs, it refuses a
// call with too many objects, and it refuses to remove a domain that has DKIM keys.
type fakeLimits struct {
	mu      sync.Mutex
	next    int
	objects map[string][]object
	changes []string
	// refuse has the reloads that the server refuses.
	refuse map[string]bool
}

func newFakeLimits() *fakeLimits {
	return &fakeLimits{objects: map[string][]object{}, refuse: map[string]bool{}}
}

// client gives a client of the fake server.
func (f *fakeLimits) client(t *testing.T) *Client {
	t.Helper()
	srv := httptest.NewServer(f)
	t.Cleanup(srv.Close)
	return &Client{URL: srv.URL, Password: "secret"}
}

// take gives the changes since the last call.
func (f *fakeLimits) take() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	out := f.changes
	f.changes = nil
	return out
}

// add keeps a new object and gives its ID.
func (f *fakeLimits) add(kind string, o object) string {
	f.next++
	id := "i" + strconv.Itoa(f.next)
	o = jsonObject(o)
	o["id"] = id
	f.objects[kind] = append(f.objects[kind], o)
	return id
}

// throttles gives the descriptions of the rate limits, in their order.
func (f *fakeLimits) throttles() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, o := range f.objects[inboundThrottle] {
		out = append(out, o["description"].(string))
	}
	return out
}

// throttle gives the rate limit with the description.
func (f *fakeLimits) throttle(description string) object {
	f.mu.Lock()
	defer f.mu.Unlock()
	for _, o := range f.objects[inboundThrottle] {
		if o["description"] == description {
			return o
		}
	}
	return nil
}

// entries gives the entries of the lookups, as "namespace key=value", in alphabetical order.
func (f *fakeLimits) entries() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, o := range f.objects["x:MemoryLookupKeyValue"] {
		out = append(out, fmt.Sprintf("%s %s=%s", o["namespace"], o["key"], o["value"]))
	}
	slices.Sort(out)
	return out
}

// describe gives the text of a change of an object.
func describe(kind, change string, o object) string {
	switch kind {
	case inboundThrottle:
		return fmt.Sprintf("%s %s", change, o["description"])
	case "x:MemoryLookupKeyValue":
		return fmt.Sprintf("%s %s %s=%s", change, o["namespace"], o["key"], o["value"])
	}
	return change + " " + kind
}

// orderedKeys gives the keys of a JSON object in the order of the text.
func orderedKeys(raw json.RawMessage) []string {
	d := json.NewDecoder(bytes.NewReader(raw))
	if t, err := d.Token(); err != nil || t != json.Delim('{') {
		return nil
	}
	var keys []string
	for d.More() {
		t, err := d.Token()
		if err != nil {
			return nil
		}
		keys = append(keys, t.(string))
		var skip json.RawMessage
		if err := d.Decode(&skip); err != nil {
			return nil
		}
	}
	return keys
}

func (f *fakeLimits) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	defer f.mu.Unlock()
	var req struct {
		MethodCalls [][]json.RawMessage `json:"methodCalls"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || len(req.MethodCalls) != 1 {
		http.Error(w, "bad request", http.StatusBadRequest)
		return
	}
	var method string
	var args map[string]json.RawMessage
	_ = json.Unmarshal(req.MethodCalls[0][0], &method)
	_ = json.Unmarshal(req.MethodCalls[0][1], &args)
	kind, verb, _ := strings.Cut(method, "/")
	result := object{}
	switch verb {
	case "get":
		var ids []string
		_ = json.Unmarshal(args["ids"], &ids)
		if len(ids) > getLimit {
			result, method = object{"type": "requestTooLarge"}, "error"
			break
		}
		list := []any{}
		for _, o := range f.objects[kind] {
			if (ids == nil && len(list) < getLimit) || slices.Contains(ids, o["id"].(string)) {
				list = append(list, o)
			}
		}
		result["list"] = list
	case "query":
		var filter object
		_ = json.Unmarshal(args["filter"], &filter)
		var position, limit int
		_ = json.Unmarshal(args["position"], &position)
		_ = json.Unmarshal(args["limit"], &limit)
		ids := []any{}
	next:
		for _, o := range f.objects[kind] {
			for k, v := range filter {
				if o[k] != v {
					continue next
				}
			}
			ids = append(ids, o["id"])
		}
		ids = ids[min(position, len(ids)):]
		if limit > 0 {
			ids = ids[:min(limit, len(ids))]
		}
		result["ids"] = ids
	case "set":
		var destroy []string
		_ = json.Unmarshal(args["destroy"], &destroy)
		if len(destroy)+len(orderedKeys(args["create"]))+len(orderedKeys(args["update"])) > setLimit {
			result, method = object{"type": "requestTooLarge"}, "error"
			break
		}
		result = f.set(kind, args)
	default:
		result, method = object{"type": "unknownMethod"}, "error"
	}
	_ = json.NewEncoder(w).Encode(object{"methodResponses": []any{[]any{method, result, "0"}}})
}

// set applies one /set call: the removals, the changes, and then the new objects in the order
// of the call.
func (f *fakeLimits) set(kind string, args map[string]json.RawMessage) object {
	result := object{}
	var destroy []string
	_ = json.Unmarshal(args["destroy"], &destroy)
	notDestroyed := object{}
	for _, id := range destroy {
		i := slices.IndexFunc(f.objects[kind], func(o object) bool { return o["id"] == id })
		if i < 0 {
			notDestroyed[id] = object{"type": "notFound"}
			continue
		}
		if kind == "x:Domain" && slices.ContainsFunc(f.objects["x:DkimSignature"], func(o object) bool { return o["domainId"] == id }) {
			notDestroyed[id] = object{"type": "objectIsLinked"}
			continue
		}
		f.changes = append(f.changes, describe(kind, "destroy", f.objects[kind][i]))
		f.objects[kind] = slices.Delete(f.objects[kind], i, i+1)
	}
	result["notDestroyed"] = notDestroyed
	var update map[string]object
	_ = json.Unmarshal(args["update"], &update)
	for id, changes := range update {
		for _, o := range f.objects[kind] {
			if o["id"] == id {
				for k, v := range changes {
					o[k] = v
				}
				f.changes = append(f.changes, describe(kind, "update", o))
			}
		}
	}
	var create map[string]object
	_ = json.Unmarshal(args["create"], &create)
	created, notCreated := object{}, object{}
	for _, key := range orderedKeys(args["create"]) {
		o := create[key]
		if kind == "x:Action" {
			action := map[string]string{"ReloadSettings": "reload settings", "ReloadLookupStores": "reload lookups"}[fmt.Sprint(o["@type"])]
			if action == "" || f.refuse[action] {
				notCreated[key] = object{"type": "validationFailed", "description": "the reload failed"}
				continue
			}
			f.changes = append(f.changes, action)
			created[key] = object{"id": "a1"}
			continue
		}
		created[key] = object{"id": f.add(kind, o)}
		f.changes = append(f.changes, describe(kind, "create", o))
	}
	result["created"], result["notCreated"] = created, notCreated
	return result
}

func TestTheSendLimitsHaveTheirRateLimitsAndEntries(t *testing.T) {
	f := newFakeLimits()
	c := f.client(t)
	ctx := context.Background()
	limits := SendLimits{Server: 5000, Domains: []DomainLimits{
		{Domain: "Shop.example", Mailbox: 200, Total: 1000},
		{Domain: "blog.example", Mailbox: 50},
		{Domain: "news.example", Total: 1000},
	}}
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	if got := f.take(); !slices.Equal(got, []string{
		"create cf-send-mailbox-50", "create cf-send-mailbox-200", "create cf-send-domain-1000", "create cf-send-server",
		"reload settings",
		"create cf-send-domain @news.example=1000", "create cf-send-domain @shop.example=1000",
		"create cf-send-mailbox @blog.example=50", "create cf-send-mailbox @shop.example=200",
		"reload lookups",
		"reload settings",
	}) {
		t.Fatalf("changes %q", got)
	}
	want := map[string]object{
		"cf-send-mailbox-200": {"description": "cf-send-mailbox-200", "enable": true, "key": object{"authenticatedAs": true},
			"match": object{"match": object{}, "else": "!is_empty(authenticated_as) && !is_empty(rcpt) && key_get('cf-send-mailbox', '@' + email_part(authenticated_as, 'domain')) == '200'"},
			"rate":  object{"count": 200.0, "period": 3600000.0}},
		"cf-send-domain-1000": {"description": "cf-send-domain-1000", "enable": true, "key": object{"senderDomain": true},
			"match": object{"match": object{}, "else": "!is_empty(authenticated_as) && !is_empty(rcpt) && key_get('cf-send-domain', '@' + email_part(authenticated_as, 'domain')) == '1000'"},
			"rate":  object{"count": 1000.0, "period": 3600000.0}},
		"cf-send-server": {"description": "cf-send-server", "enable": true, "key": object{},
			"match": object{"match": object{}, "else": "!is_empty(authenticated_as) && !is_empty(rcpt)"},
			"rate":  object{"count": 5000.0, "period": 3600000.0}},
	}
	for description, w := range want {
		got := f.throttle(description)
		delete(got, "id")
		if !reflect.DeepEqual(got, w) {
			t.Errorf("%s:\n got %v\nwant %v", description, got, w)
		}
	}
	// A second run changes nothing, and still reloads: an earlier run can have stopped before a
	// reload.
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	if got := f.take(); !slices.Equal(got, []string{"reload settings", "reload lookups", "reload settings"}) {
		t.Fatalf("the second run: %q", got)
	}
}

// The mail server checks the rate limits in the order in which it made them. The tiers of the
// mailboxes come first, then the tiers of the domains, then the limit of the server.
func TestTheSendLimitsKeepTheOrderOfTheRateLimits(t *testing.T) {
	ctx := context.Background()
	domain := func(name string, mailbox, total int) DomainLimits {
		return DomainLimits{Domain: name, Mailbox: mailbox, Total: total}
	}
	f := newFakeLimits()
	other := f.add(inboundThrottle, object{"description": "Sender IP throttle", "enable": true, "key": object{"remoteIp": true}, "match": object{"match": object{}, "else": "true"}, "rate": object{"count": 5, "period": 1000}})
	c := f.client(t)
	run := func(l SendLimits, wantChanges []string, wantOrder ...string) {
		t.Helper()
		if err := c.SetSendLimits(ctx, l); err != nil {
			t.Fatal(err)
		}
		var throttles []string
		for _, change := range f.take() {
			if !strings.Contains(change, "@") && change != "reload lookups" {
				throttles = append(throttles, change)
			}
		}
		if !slices.Equal(throttles, wantChanges) {
			t.Errorf("changes %q\nwant %q", throttles, wantChanges)
		}
		if got := f.throttles(); !slices.Equal(got, append([]string{"Sender IP throttle"}, wantOrder...)) {
			t.Fatalf("order %q", got)
		}
	}
	// A domain tier and the limit of the server, then a mailbox tier: the mail server must
	// check the new mailbox tier before them, so they are made again after it.
	run(SendLimits{Server: 900, Domains: []DomainLimits{domain("a.example", 0, 500)}},
		[]string{"create cf-send-domain-500", "create cf-send-server", "reload settings", "reload settings"},
		"cf-send-domain-500", "cf-send-server")
	run(SendLimits{Server: 900, Domains: []DomainLimits{domain("a.example", 100, 500)}},
		[]string{"destroy cf-send-domain-500", "destroy cf-send-server", "create cf-send-mailbox-100", "create cf-send-domain-500", "create cf-send-server", "reload settings", "reload settings"},
		"cf-send-mailbox-100", "cf-send-domain-500", "cf-send-server")
	// A new mailbox tier with a larger limit comes after the first one: only the domain tiers and
	// the server come again.
	run(SendLimits{Server: 900, Domains: []DomainLimits{domain("a.example", 100, 500), domain("b.example", 300, 0)}},
		[]string{"destroy cf-send-domain-500", "destroy cf-send-server", "create cf-send-mailbox-300", "create cf-send-domain-500", "create cf-send-server", "reload settings", "reload settings"},
		"cf-send-mailbox-100", "cf-send-mailbox-300", "cf-send-domain-500", "cf-send-server")
	// A new mailbox tier with a smaller limit: all the later rate limits come again.
	run(SendLimits{Server: 900, Domains: []DomainLimits{domain("a.example", 100, 500), domain("b.example", 300, 0), domain("c.example", 10, 0)}},
		[]string{"destroy cf-send-mailbox-100", "destroy cf-send-mailbox-300", "destroy cf-send-domain-500", "destroy cf-send-server",
			"create cf-send-mailbox-10", "create cf-send-mailbox-100", "create cf-send-mailbox-300", "create cf-send-domain-500", "create cf-send-server", "reload settings", "reload settings"},
		"cf-send-mailbox-10", "cf-send-mailbox-100", "cf-send-mailbox-300", "cf-send-domain-500", "cf-send-server")
	// A new domain tier: the larger domain tier and the server come again.
	run(SendLimits{Server: 900, Domains: []DomainLimits{domain("a.example", 100, 500), domain("b.example", 300, 0), domain("c.example", 10, 50)}},
		[]string{"destroy cf-send-domain-500", "destroy cf-send-server", "create cf-send-domain-50", "create cf-send-domain-500", "create cf-send-server", "reload settings", "reload settings"},
		"cf-send-mailbox-10", "cf-send-mailbox-100", "cf-send-mailbox-300", "cf-send-domain-50", "cf-send-domain-500", "cf-send-server")
	// A value that nobody has goes after the change of the entries. A different limit of the
	// server replaces the rate limit of the server.
	run(SendLimits{Server: 800, Domains: []DomainLimits{domain("a.example", 100, 500), domain("c.example", 10, 50)}},
		[]string{"destroy cf-send-server", "create cf-send-server", "reload settings", "destroy cf-send-mailbox-300", "reload settings"},
		"cf-send-mailbox-10", "cf-send-mailbox-100", "cf-send-domain-50", "cf-send-domain-500", "cf-send-server")
	// No limit of the server, then a limit of the server again: it comes last.
	run(SendLimits{Domains: []DomainLimits{domain("a.example", 100, 500), domain("c.example", 10, 50)}},
		[]string{"reload settings", "destroy cf-send-server", "reload settings"},
		"cf-send-mailbox-10", "cf-send-mailbox-100", "cf-send-domain-50", "cf-send-domain-500")
	run(SendLimits{Server: 800, Domains: []DomainLimits{domain("a.example", 100, 500), domain("c.example", 10, 50)}},
		[]string{"create cf-send-server", "reload settings", "reload settings"},
		"cf-send-mailbox-10", "cf-send-mailbox-100", "cf-send-domain-50", "cf-send-domain-500", "cf-send-server")
	if got := f.entries(); !slices.Equal(got, []string{
		"cf-send-domain @a.example=500", "cf-send-domain @c.example=50", "cf-send-mailbox @a.example=100", "cf-send-mailbox @c.example=10",
	}) {
		t.Fatalf("entries %q", got)
	}
	// No limits remove all the rate limits and the entries, but not the rate limits of others.
	run(SendLimits{}, []string{"reload settings", "destroy cf-send-mailbox-10", "destroy cf-send-mailbox-100", "destroy cf-send-domain-50", "destroy cf-send-domain-500", "destroy cf-send-server", "reload settings"})
	if got := f.entries(); len(got) != 0 {
		t.Fatalf("entries %q", got)
	}
	if f.objects[inboundThrottle][0]["id"] != other {
		t.Fatal("the rate limit of the mail server changed")
	}
}

func TestTheSendLimitsMakeAgainARateLimitThatChanged(t *testing.T) {
	ctx := context.Background()
	f := newFakeLimits()
	c := f.client(t)
	limits := SendLimits{Server: 900, Domains: []DomainLimits{{Domain: "a.example", Mailbox: 100, Total: 500}, {Domain: "b.example", Mailbox: 200}}}
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	f.take()
	// A person changed the condition of a tier, turned off a tier, and added a rate limit with
	// the start of the descriptions of the agent.
	f.throttle("cf-send-mailbox-200")["match"] = object{"match": object{}, "else": "true"}
	f.throttle("cf-send-server")["enable"] = false
	f.add(inboundThrottle, object{"description": "cf-send-old", "enable": true, "key": object{}, "match": object{"match": object{}, "else": "true"}, "rate": object{"count": 1, "period": 1000}})
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	if got := f.take(); !slices.Equal(got, []string{
		"destroy cf-send-mailbox-200", "destroy cf-send-domain-500", "destroy cf-send-server",
		"create cf-send-mailbox-200", "create cf-send-domain-500", "create cf-send-server",
		"reload settings", "reload lookups", "destroy cf-send-old", "reload settings",
	}) {
		t.Fatalf("changes %q", got)
	}
	if got := f.throttles(); !slices.Equal(got, []string{"cf-send-mailbox-100", "cf-send-mailbox-200", "cf-send-domain-500", "cf-send-server"}) {
		t.Fatalf("order %q", got)
	}
	// Two rate limits with the same description: the agent keeps the first one that is in its
	// place.
	f.add(inboundThrottle, jsonObject(f.throttle("cf-send-server")))
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	if got := f.take(); !slices.Equal(got, []string{"reload settings", "reload lookups", "destroy cf-send-server", "reload settings"}) {
		t.Fatalf("changes %q", got)
	}
}

// The mail server makes the objects of one call in the order of the keys in the text of the
// call, so the keys must be in alphabetical order also with more than ten new rate limits.
func TestTheSendLimitsMakeManyTiersInOrder(t *testing.T) {
	f := newFakeLimits()
	c := f.client(t)
	var limits SendLimits
	var want []string
	for i := range 12 {
		limits.Domains = append(limits.Domains, DomainLimits{Domain: fmt.Sprintf("d%d.example", i), Mailbox: i + 1})
		want = append(want, fmt.Sprintf("cf-send-mailbox-%d", i+1))
	}
	if err := c.SetSendLimits(context.Background(), limits); err != nil {
		t.Fatal(err)
	}
	if got := f.throttles(); !slices.Equal(got, want) {
		t.Fatalf("order %q", got)
	}
}

// A run after a failed reload repairs the state: it reloads again.
func TestTheSendLimitsReloadAfterAFailedRun(t *testing.T) {
	ctx := context.Background()
	f := newFakeLimits()
	c := f.client(t)
	limits := SendLimits{Domains: []DomainLimits{{Domain: "a.example", Mailbox: 100}}}
	f.refuse["reload settings"] = true
	var refused *SetError
	if err := c.SetSendLimits(ctx, limits); !errors.As(err, &refused) || refused.Type != "validationFailed" {
		t.Fatalf("err %v", err)
	}
	if got := f.take(); !slices.Equal(got, []string{"create cf-send-mailbox-100"}) {
		t.Fatalf("changes %q", got)
	}
	f.refuse["reload settings"] = false
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	if got := f.take(); !slices.Equal(got, []string{"reload settings", "create cf-send-mailbox @a.example=100", "reload lookups", "reload settings"}) {
		t.Fatalf("changes %q", got)
	}
	f.refuse["reload lookups"] = true
	if err := c.SetSendLimits(ctx, SendLimits{Domains: []DomainLimits{{Domain: "a.example", Mailbox: 200}}}); err == nil {
		t.Fatal("a failed reload of the lookups must fail")
	}
	// The old tier stays until the entries apply.
	if got := f.throttles(); !slices.Equal(got, []string{"cf-send-mailbox-100", "cf-send-mailbox-200"}) {
		t.Fatalf("order %q", got)
	}
}

func TestTheSendLimitsCheckTheirValues(t *testing.T) {
	many := SendLimits{}
	for i := range maxSendTiers + 1 {
		many.Domains = append(many.Domains, DomainLimits{Domain: fmt.Sprintf("d%d.example", i), Total: i + 1})
	}
	for name, l := range map[string]SendLimits{
		"a negative limit of the server":  {Server: -1},
		"a limit of the server too large": {Server: MaxSendLimit + 1},
		"a negative limit of a mailbox":   {Domains: []DomainLimits{{Domain: "a.example", Mailbox: -1}}},
		"a limit of a domain too large":   {Domains: []DomainLimits{{Domain: "a.example", Total: MaxSendLimit + 1}}},
		"no domain":                       {Domains: []DomainLimits{{Mailbox: 1}}},
		"a domain two times":              {Domains: []DomainLimits{{Domain: "a.example", Mailbox: 1}, {Domain: "A.example", Total: 1}}},
		"too many tiers":                  many,
	} {
		if err := l.Check(); err == nil {
			t.Errorf("%s: no error", name)
		}
		if err := newFakeLimits().client(t).SetSendLimits(context.Background(), l); err == nil {
			t.Errorf("%s: SetSendLimits accepted the limits", name)
		}
	}
	if err := (SendLimits{Server: MaxSendLimit, Domains: many.Domains[:maxSendTiers]}).Check(); err != nil {
		t.Errorf("the largest limits: %v", err)
	}
}

func TestThrottlesGivesTheDescriptionOfEachRateLimit(t *testing.T) {
	f := newFakeLimits()
	ip := f.add(inboundThrottle, object{"description": "Sender IP throttle"})
	c := f.client(t)
	if err := c.SetSendLimits(context.Background(), SendLimits{Server: 10}); err != nil {
		t.Fatal(err)
	}
	server := f.objects[inboundThrottle][1]["id"].(string)
	got, err := c.Throttles(context.Background())
	if want := map[string]string{ip: "Sender IP throttle", server: "cf-send-server"}; err != nil || !reflect.DeepEqual(got, want) {
		t.Fatalf("throttles %v, err %v", got, err)
	}
}

func TestDeleteDomainRemovesTheEntriesOfItsSendLimits(t *testing.T) {
	ctx := context.Background()
	f := newFakeLimits()
	domain := f.add("x:Domain", object{"name": "a.example"})
	f.add("x:DkimSignature", object{"domainId": domain})
	c := f.client(t)
	if err := c.SetSendLimits(ctx, SendLimits{Domains: []DomainLimits{{Domain: "a.example", Mailbox: 10, Total: 20}, {Domain: "b.example", Mailbox: 10}}}); err != nil {
		t.Fatal(err)
	}
	f.take()
	if err := c.DeleteDomain(ctx, "a.example"); err != nil {
		t.Fatal(err)
	}
	if got := f.entries(); !slices.Equal(got, []string{"cf-send-mailbox @b.example=10"}) {
		t.Fatalf("entries %q", got)
	}
	// The entries go before the domain.
	if got := f.take(); !slices.Equal(got, []string{
		"reload lookups", "destroy cf-send-domain @a.example=20", "destroy cf-send-mailbox @a.example=10", "reload lookups",
		"destroy x:DkimSignature", "destroy x:Domain",
	}) {
		t.Fatalf("changes %q", got)
	}
	// The tiers stay for the next job of the panel.
	if got := f.throttles(); len(got) != 2 {
		t.Fatalf("throttles %q", got)
	}
}

// testSendLimits tests the sending limits on the real server. It runs only with
// CF_TEST_STALWART_SUBMISSION, the address of the submission port of the server (Ports.Submission,
// with STARTTLS and a sign-in), for example 127.0.0.1:2587.
//
// The mail server keeps the counter of a rate limit for the whole UTC hour, also when the rate
// limit goes and comes again, and the key of the counter is the address or the domain of the
// sender. So each attempt uses a new domain, and the test can run again in the same hour. The
// test sets no limit of the server: all the users of the server would share its counter for the
// rest of the hour.
func testSendLimits(ctx context.Context, t *testing.T, c *Client) {
	t.Helper()
	submission := os.Getenv("CF_TEST_STALWART_SUBMISSION")
	if submission == "" {
		t.Log("CF_TEST_STALWART_SUBMISSION is not set: the test of the sending limits does not run")
		return
	}
	hour := time.Now().UTC().Truncate(time.Hour)
	err := sendLimitsAttempt(ctx, t, c, submission)
	if err != nil && !time.Now().UTC().Truncate(time.Hour).Equal(hour) {
		// The counters started again at the start of the hour, during the attempt.
		t.Logf("the UTC hour changed during the test, so it runs again: %v", err)
		err = sendLimitsAttempt(ctx, t, c, submission)
	}
	if err != nil {
		t.Fatal(err)
	}
}

// sendLimitsAttempt makes a new domain with three mailboxes, tests the limits of the mailboxes
// and of the domain, and removes all that it made. It gives an error when the answers of the
// mail server are wrong.
func sendLimitsAttempt(ctx context.Context, t *testing.T, c *Client, submission string) (failed error) {
	t.Helper()
	// hash is the bcrypt hash of password, in the form that the panel sends.
	const password, hash = "Testpass-123456", "$2y$12$Wlrsi0RSciVGEgjvW9gO5Od8pb68WpSyRgIWT2idZjFTm7JeR4AW2"
	domain := "cf-limits-" + strconv.FormatInt(time.Now().UnixNano(), 36) + ".example.com"
	// The domain has no DKIM keys: the test sends no message.
	if _, err := c.create(ctx, "x:Domain", object{"name": domain, "certificateManagement": object{"@type": "Manual"},
		"dnsManagement": object{"@type": "Manual"}, "dkimManagement": object{"@type": "Manual"}, "subAddressing": object{"@type": "Enabled"}}); err != nil {
		t.Fatal(err)
	}
	mailboxes := []string{"a1@" + domain, "a2@" + domain, "a3@" + domain}
	// cleanUp removes the mailboxes, the domain and the sending limits. With check, it also
	// checks that the removal of the domain removed its entries.
	cleaned := false
	cleanUp := func(ctx context.Context, check bool) {
		cleaned = true
		for _, m := range mailboxes {
			if err := c.DeleteMailbox(ctx, domain, strings.TrimSuffix(m, "@"+domain)); err != nil {
				t.Errorf("remove the mailbox %s: %v", m, err)
			}
		}
		if err := c.DeleteDomain(ctx, domain); err != nil {
			t.Errorf("remove the domain %s: %v", domain, err)
		}
		for _, lookup := range []string{sendDomainLookup, sendMailboxLookup} {
			entries, err := c.lookupEntries(ctx, lookup)
			if check && (err != nil || slices.ContainsFunc(entries, func(e lookupEntry) bool { return e.key == "@"+domain })) {
				t.Errorf("the entries of %s after the removal of the domain: %v, err %v", lookup, entries, err)
			}
		}
		if err := c.SetSendLimits(ctx, SendLimits{}); err != nil {
			t.Errorf("remove the sending limits: %v", err)
		}
	}
	defer func() {
		if !cleaned {
			ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
			defer cancel()
			cleanUp(ctx, false)
		}
	}()
	for _, m := range mailboxes {
		if err := c.SetMailbox(ctx, domain, strings.TrimSuffix(m, "@"+domain), 1<<30, hash); err != nil {
			t.Fatal(err)
		}
	}
	ours := func() (descriptions, ids []string) {
		t.Helper()
		all, err := c.inboundThrottles(ctx, "description")
		if err != nil {
			t.Fatal(err)
		}
		for _, o := range all {
			if d, _ := o["description"].(string); strings.HasPrefix(d, sendPrefix) {
				descriptions = append(descriptions, d)
				ids = append(ids, o["id"].(string))
			}
		}
		return descriptions, ids
	}

	// A domain tier first, then a mailbox tier: the mailbox tier must come first.
	if err := c.SetSendLimits(ctx, SendLimits{Domains: []DomainLimits{{Domain: domain, Total: 5}}}); err != nil {
		t.Fatal(err)
	}
	if got, _ := ours(); !slices.Equal(got, []string{"cf-send-domain-5"}) {
		t.Fatalf("rate limits %q", got)
	}
	limits := SendLimits{Domains: []DomainLimits{{Domain: domain, Mailbox: 2, Total: 5}}}
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	order, ids := ours()
	if !slices.Equal(order, []string{"cf-send-mailbox-2", "cf-send-domain-5"}) {
		t.Fatalf("rate limits %q", order)
	}
	// The second time changes nothing: the server gives the rate limits with the same fields.
	if err := c.SetSendLimits(ctx, limits); err != nil {
		t.Fatal(err)
	}
	if _, again := ours(); !slices.Equal(again, ids) {
		t.Fatalf("the second time made the rate limits again: %v, then %v", ids, again)
	}
	entries, err := c.lookupEntries(ctx, sendMailboxLookup)
	if err != nil || !slices.ContainsFunc(entries, func(e lookupEntry) bool { return e.key == "@"+domain && e.value == "2" }) {
		t.Fatalf("entries %v, err %v", entries, err)
	}

	// Each mailbox can send to 2 recipients. The limit of the domain is 5. A recipient that the
	// limit of the mailbox refuses does not count for the domain, because the mail server checks
	// the mailbox tier first: so the third mailbox gets 1 recipient, and then the domain is full.
	for i, want := range []int{2, 2, 1} {
		from := mailboxes[i]
		errs, err := submit(submission, from, password, mailboxes[:want+1])
		if err != nil {
			t.Fatal(err)
		}
		for j, e := range errs {
			var reply *textproto.Error
			switch {
			case j < want && e != nil:
				failed = errors.Join(failed, fmt.Errorf("%s: recipient %d: %v", from, j+1, e))
			case j == want && (!errors.As(e, &reply) || reply.Code != 452 || !strings.HasPrefix(reply.Msg, "4.4.5")):
				failed = errors.Join(failed, fmt.Errorf("%s: recipient %d: %v, want 452 4.4.5", from, j+1, e))
			}
		}
	}

	cleanUp(ctx, true)
	if got, _ := ours(); len(got) != 0 {
		t.Errorf("rate limits after the removal: %q", got)
	}
	return failed
}

// submit signs in to the submission port as a mailbox, and sends MAIL FROM and a RCPT TO for
// each recipient, with no message. It gives the answer of the server to each recipient.
func submit(address, from, password string, to []string) ([]error, error) {
	// The server accepts at most 5 connections in a second from one address.
	time.Sleep(250 * time.Millisecond)
	host, _, err := net.SplitHostPort(address)
	if err != nil {
		return nil, err
	}
	s, err := smtp.Dial(address)
	if err != nil {
		return nil, err
	}
	defer s.Close()
	if err := s.Hello("client.example.org"); err != nil {
		return nil, err
	}
	// The certificate of the test server is for its host name, and no CA signed it.
	if err := s.StartTLS(&tls.Config{ServerName: "mail.host.example.com", InsecureSkipVerify: true}); err != nil {
		return nil, err
	}
	if err := s.Auth(smtp.PlainAuth("", from, password, host)); err != nil {
		return nil, err
	}
	if err := s.Mail(from); err != nil {
		return nil, err
	}
	var errs []error
	for _, r := range to {
		errs = append(errs, s.Rcpt(r))
	}
	if err := s.Reset(); err != nil {
		return nil, err
	}
	return errs, s.Quit()
}
