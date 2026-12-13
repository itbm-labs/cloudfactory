package stalwart

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/textproto"
	"os"
	"reflect"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"
)

// fakeMilters is a management API with the milters of the mail server. It adds the defaults of
// the real server to a new milter, and it records each change.
type fakeMilters struct {
	mu      sync.Mutex
	ids     []string
	milters map[string]object
	changes []string
	// refuse makes the server refuse the reload of the settings.
	refuse bool
}

func newFakeMilters(milters ...object) *fakeMilters {
	f := &fakeMilters{milters: map[string]object{}}
	for _, m := range milters {
		f.add(m)
	}
	f.changes = nil
	return f
}

// add keeps a new milter, as the server keeps it, and gives its ID.
func (f *fakeMilters) add(m object) string {
	id := fmt.Sprintf("m%d", len(f.ids)+1)
	stored := object{"allowInvalidCerts": false, "maxResponseSize": 52428800.0, "connectTimeout": 30000.0, "flagsAction": nil, "flagsProtocol": nil}
	for k, v := range jsonObject(m) {
		stored[k] = v
	}
	stored["id"] = id
	f.ids = append(f.ids, id)
	f.milters[id] = stored
	f.changes = append(f.changes, "create "+id)
	return id
}

// jsonObject gives an object as the server gives it: the numbers are float64.
func jsonObject(o object) object {
	b, _ := json.Marshal(o)
	var out object
	_ = json.Unmarshal(b, &out)
	return out
}

func (f *fakeMilters) ServeHTTP(w http.ResponseWriter, r *http.Request) {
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
	var args object
	_ = json.Unmarshal(req.MethodCalls[0][0], &method)
	_ = json.Unmarshal(req.MethodCalls[0][1], &args)
	var result object
	switch method {
	case "x:MtaMilter/get":
		list := []any{}
		for _, id := range f.ids {
			if m, ok := f.milters[id]; ok {
				list = append(list, m)
			}
		}
		result = object{"list": list}
	case "x:MtaMilter/set":
		result = f.set(args)
	case "x:Action/set":
		create, _ := args["create"].(object)
		if action, _ := create["new"].(object); action["@type"] != "ReloadSettings" {
			result, method = object{"type": "invalidArguments"}, "error"
		} else if f.refuse {
			result = object{"notCreated": object{"new": object{"type": "validationFailed", "description": "Unable to resolve milter hostname"}}}
		} else {
			f.changes = append(f.changes, "reload")
			result = object{"created": object{"new": object{"id": "a1"}}}
		}
	default:
		result, method = object{"type": "unknownMethod"}, "error"
	}
	_ = json.NewEncoder(w).Encode(object{"methodResponses": []any{[]any{method, result, "0"}}})
}

// set applies one x:MtaMilter/set call.
func (f *fakeMilters) set(args object) object {
	result := object{}
	if create, ok := args["create"].(object); ok {
		created := object{}
		for key, v := range create {
			created[key] = object{"id": f.add(v.(object))}
		}
		result["created"] = created
	}
	if update, ok := args["update"].(object); ok {
		notUpdated := object{}
		for id, v := range update {
			m, ok := f.milters[id]
			if !ok {
				notUpdated[id] = object{"type": "notFound"}
				continue
			}
			for k, value := range v.(object) {
				m[k] = value
			}
			f.changes = append(f.changes, "update "+id)
		}
		result["notUpdated"] = notUpdated
	}
	if destroy, ok := args["destroy"].([]any); ok {
		notDestroyed := object{}
		for _, v := range destroy {
			id := v.(string)
			if _, ok := f.milters[id]; !ok {
				notDestroyed[id] = object{"type": "notFound"}
				continue
			}
			delete(f.milters, id)
			f.changes = append(f.changes, "destroy "+id)
		}
		result["notDestroyed"] = notDestroyed
	}
	return result
}

// The milter of the scanner in the tests.
const (
	scanHost = "169.254.77.1"
	scanPort = 19028
)

// wantMilter is the milter of the scanner, as the server gives it.
var wantMilter = object{
	"host":            scanHost,
	"port":            19028.0,
	"stages":          object{"data": true},
	"enable":          object{"match": object{"0": object{"if": "is_empty(authenticated_as)", "then": "true"}}, "else": "false"},
	"tempFailOnError": true,
	"protocolVersion": "v6",
	"useTls":          false,
	"commandTimeout":  30000.0,
	"dataTimeout":     60000.0,
}

// setVirusScan calls SetVirusScan on the fake server, and gives the changes of the call.
func (f *fakeMilters) setVirusScan(t *testing.T, enable bool) []string {
	t.Helper()
	srv := httptest.NewServer(f)
	defer srv.Close()
	c := &Client{URL: srv.URL, Password: "secret"}
	f.changes = nil
	if err := c.SetVirusScan(context.Background(), scanHost, scanPort, enable); err != nil {
		t.Fatal(err)
	}
	return f.changes
}

// milter gives the milter with the ID, with no ID and no defaults of the server.
func (f *fakeMilters) milter(id string) object {
	out := object{}
	for k := range wantMilter {
		if v, ok := f.milters[id][k]; ok {
			out[k] = v
		}
	}
	return out
}

func TestSetVirusScanMakesTheMilterOneTime(t *testing.T) {
	f := newFakeMilters()
	if got := f.setVirusScan(t, true); !slices.Equal(got, []string{"create m1", "reload"}) {
		t.Fatalf("changes %v", got)
	}
	if got := f.milter("m1"); !reflect.DeepEqual(got, wantMilter) {
		t.Fatalf("milter %v", got)
	}
	// The server keeps the milter with more fields: they are not a change. With no change,
	// the agent does not reload the settings.
	if got := f.setVirusScan(t, true); len(got) != 0 {
		t.Fatalf("the second time changed %v", got)
	}
}

func TestSetVirusScanChangesOnlyTheMilterOfTheScanner(t *testing.T) {
	other := object{"host": "milter.example.net", "port": 11332, "stages": object{"rcpt": true}}
	otherPort := object{"host": scanHost, "port": 19029, "stages": object{"data": true}}
	// A milter of the scanner with different fields, for example from an earlier version of
	// the agent, and a second milter of the scanner.
	old := object{"host": scanHost, "port": scanPort, "stages": object{"data": true, "rcpt": true}, "tempFailOnError": false, "protocolVersion": "v2", "dataTimeout": 120000}
	second := object{"host": scanHost, "port": scanPort, "stages": object{"data": true}}
	f := newFakeMilters(other, old, otherPort, second)
	if got := f.setVirusScan(t, true); !slices.Equal(got, []string{"destroy m4", "update m2", "reload"}) {
		t.Fatalf("changes %v", got)
	}
	if got := f.milter("m2"); !reflect.DeepEqual(got, wantMilter) {
		t.Fatalf("milter %v", got)
	}
	if f.milters["m1"]["host"] != "milter.example.net" || f.milters["m3"]["port"] != 19029.0 || len(f.milters) != 3 {
		t.Fatalf("the other milters changed: %v", f.milters)
	}
	if got := f.setVirusScan(t, true); len(got) != 0 {
		t.Fatalf("the second time changed %v", got)
	}

	// Two milters of the scanner that are the same: the agent keeps the first.
	f = newFakeMilters(other, wantMilter, wantMilter)
	if got := f.setVirusScan(t, true); !slices.Equal(got, []string{"destroy m3", "reload"}) {
		t.Fatalf("changes %v", got)
	}
}

func TestSetVirusScanRemovesOnlyTheMilterOfTheScanner(t *testing.T) {
	otherHost := object{"host": "127.0.0.1", "port": scanPort, "stages": object{"data": true}}
	otherPort := object{"host": scanHost, "port": 11332, "stages": object{"data": true}}
	f := newFakeMilters(wantMilter, otherHost, wantMilter, otherPort)
	if got := f.setVirusScan(t, false); !slices.Equal(got, []string{"destroy m1", "destroy m3", "reload"}) {
		t.Fatalf("changes %v", got)
	}
	if _, ok := f.milters["m2"]; !ok || len(f.milters) != 2 {
		t.Fatalf("milters %v", f.milters)
	}
	if got := f.setVirusScan(t, false); len(got) != 0 {
		t.Fatalf("the second time changed %v", got)
	}
}

func TestSetVirusScanGivesTheErrorOfTheReload(t *testing.T) {
	f := newFakeMilters()
	f.refuse = true
	srv := httptest.NewServer(f)
	defer srv.Close()
	c := &Client{URL: srv.URL, Password: "secret"}
	var refused *SetError
	if err := c.SetVirusScan(context.Background(), scanHost, scanPort, true); !errors.As(err, &refused) || refused.Type != "validationFailed" {
		t.Fatalf("err %v", err)
	}
}

// testVirusScan adds the milter of a virus scanner that does not listen, and removes it again.
// With CF_TEST_STALWART_SMTP, it sends a message from the internet to the mailbox info of the
// domain: the server must answer 451 at the end of DATA, and accept the message again after the
// removal. The test removes the milter also when it fails, because each message from the
// internet gets 451 while the server has it.
func testVirusScan(ctx context.Context, t *testing.T, c *Client, domain string) {
	t.Helper()
	// Nothing listens on port 1 of the mail server.
	const host, port = "127.0.0.1", 1
	ours := func() []object {
		t.Helper()
		milters, err := c.get(ctx, "x:MtaMilter", nil)
		if err != nil {
			t.Fatal(err)
		}
		var out []object
		for _, m := range milters {
			if m["host"] == host && samePort(m["port"], port) {
				out = append(out, m)
			}
		}
		return out
	}
	defer func() {
		ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
		defer cancel()
		if err := c.SetVirusScan(ctx, host, port, false); err != nil {
			t.Errorf("the milter stays on the server: %v", err)
		}
	}()
	if err := c.SetVirusScan(ctx, host, port, true); err != nil {
		t.Fatal(err)
	}
	milters := ours()
	if len(milters) != 1 || !hasFields(milters[0], virusScan(host, port)) {
		// SetVirusScan compares the milter of the server with these fields. If the server
		// gives a field in a different form, each call changes the milter and reloads the
		// settings.
		t.Fatalf("milters %v", milters)
	}
	// The second time changes nothing.
	if err := c.SetVirusScan(ctx, host, port, true); err != nil {
		t.Fatal(err)
	}
	if again := ours(); len(again) != 1 || !reflect.DeepEqual(again[0], milters[0]) {
		t.Fatalf("the second time gave %v", again)
	}

	smtpAddress := os.Getenv("CF_TEST_STALWART_SMTP")
	send := func(subject string) error {
		t.Helper()
		// The server accepts at most 5 connections in a second from one address.
		time.Sleep(250 * time.Millisecond)
		errs, err := sendMail(smtpAddress, "bob@sender.example.org", subject, []string{"info@" + domain})
		if err == nil && errs[0] != nil {
			t.Fatalf("%s: the server refused the recipient: %v", subject, errs[0])
		}
		return err
	}
	if smtpAddress != "" {
		var reply *textproto.Error
		if err := send("Virus scan down"); !errors.As(err, &reply) || reply.Code != 451 || !strings.HasPrefix(reply.Msg, "4.3.5 ") {
			t.Fatalf("a message with no scanner: %v", err)
		}
	}
	for range 2 {
		if err := c.SetVirusScan(ctx, host, port, false); err != nil {
			t.Fatal(err)
		}
	}
	if milters := ours(); len(milters) != 0 {
		t.Fatalf("milters after the removal %v", milters)
	}
	if smtpAddress != "" {
		if err := send("Virus scan off"); err != nil {
			t.Fatalf("a message after the removal: %v", err)
		}
		if headers := waitFor(ctx, t, c, domain, "info", "Virus scan off", true); strings.Contains(headers, "X-Virus") {
			t.Errorf("a message with no virus scan has the headers of the scanner:\n%s", headers)
		}
	}
}
