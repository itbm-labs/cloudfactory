package server

import (
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strings"
	"testing"

	"github.com/itbm/cloudfactory/agent/internal/actions"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/panel"
)

// limitsService gives a function that posts a SetMailLimits request in JSON, as the panel does,
// to a service with no mail server.
func limitsService(t *testing.T) (post func(body string) (int, string), runner *jobs.Runner, ev *events) {
	t.Helper()
	dir := t.TempDir()
	ev = &events{got: map[string][]panel.Event{}}
	runner = &jobs.Runner{Dir: filepath.Join(dir, "jobs"), Reporter: ev}
	svc := &Service{Deps: &actions.Deps{MailConfigDir: filepath.Join(dir, "mail")}, Runner: runner}
	srv := httptest.NewServer(Handler(svc))
	t.Cleanup(srv.Close)
	post = func(body string) (int, string) {
		t.Helper()
		req, _ := http.NewRequest(http.MethodPost, srv.URL+"/cloudfactory.agent.v1.AgentService/SetMailLimits", strings.NewReader(body))
		req.Header.Set("Content-Type", "application/json")
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		defer resp.Body.Close()
		b, _ := io.ReadAll(resp.Body)
		return resp.StatusCode, string(b)
	}
	return post, runner, ev
}

// The panel sends the sending limits with the hash of the limits. The agent does not know the
// field of the hash, and the codec drops it.
func TestTheSendingLimitsJobAcceptsTheRequestOfThePanel(t *testing.T) {
	post, runner, ev := limitsService(t)

	status, body := post(`{"jobId":"01JBQ3Z5K8N6T4W2X9Y7R5P3L1","serverPerHour":5000,"domains":[{"domain":"acme.example.com","mailboxPerHour":200,"domainPerHour":1000}],"limitsHash":"9f86d081884c7d65"}`)
	if status != http.StatusOK || !strings.Contains(body, `"jobId":"01JBQ3Z5K8N6T4W2X9Y7R5P3L1"`) {
		t.Fatalf("status %d: %s", status, body)
	}
	runner.Wait()
	got := ev.got["01JBQ3Z5K8N6T4W2X9Y7R5P3L1"]
	if len(got) == 0 || got[len(got)-1].State != "failed" || !strings.HasSuffix(got[len(got)-1].Error, actions.ErrNoMail.Error()) {
		t.Errorf("events = %+v", got)
	}

	// A bad value gets "invalid_argument" and no job.
	status, body = post(`{"jobId":"01JBQ3Z5K8N6T4W2X9Y7R5P3L2","domains":[{"domain":"acme.example.com"}]}`)
	if status != http.StatusBadRequest || !strings.Contains(body, "invalid_argument") {
		t.Errorf("status %d: %s", status, body)
	}
	if _, ok := ev.got["01JBQ3Z5K8N6T4W2X9Y7R5P3L2"]; ok || strings.Contains(body, "jobId") {
		t.Errorf("a bad request made a job: %s", body)
	}
}

// A request with the largest number of domains, each with the longest name and the largest
// limits, fits in the largest request of the agent server. A request with one more domain gets
// "invalid_argument", and not "resource_exhausted": the panel sends a request with that error
// again later.
func TestTheSendingLimitsOfTheLargestNumberOfDomainsFitInARequest(t *testing.T) {
	post, runner, ev := limitsService(t)
	request := func(jobID string, domains int) string {
		var b strings.Builder
		fmt.Fprintf(&b, `{"jobId":%q,"serverPerHour":1000000,"limitsHash":"%064d","domains":[`, jobID, 0)
		for i := range domains {
			if i > 0 {
				b.WriteByte(',')
			}
			// Labels of 63, 63, 63 and 61 characters: 253 characters with the dots.
			fmt.Fprintf(&b, `{"domain":"d%062d.%s.%s.%s","mailboxPerHour":1000000,"domainPerHour":1000000}`, i, strings.Repeat("a", 63), strings.Repeat("b", 63), strings.Repeat("c", 61))
		}
		b.WriteString("]}")
		if domains > 0 && b.Len() > maxRequest*4/5 {
			t.Fatalf("the request has %d bytes: it is not well under the largest request", b.Len())
		}
		return b.String()
	}

	status, body := post(request("01JBQ3Z5K8N6T4W2X9Y7R5P3M1", actions.MaxMailLimitDomains))
	if status != http.StatusOK || !strings.Contains(body, `"jobId":"01JBQ3Z5K8N6T4W2X9Y7R5P3M1"`) {
		t.Fatalf("status %d: %.300s", status, body)
	}
	runner.Wait()
	got := ev.got["01JBQ3Z5K8N6T4W2X9Y7R5P3M1"]
	if len(got) == 0 || got[len(got)-1].State != "failed" || !strings.HasSuffix(got[len(got)-1].Error, actions.ErrNoMail.Error()) {
		t.Errorf("events = %+v", got)
	}

	status, body = post(request("01JBQ3Z5K8N6T4W2X9Y7R5P3M2", actions.MaxMailLimitDomains+1))
	if status != http.StatusBadRequest || !strings.Contains(body, "invalid_argument") || !strings.Contains(body, fmt.Sprintf("at most %d mail domains", actions.MaxMailLimitDomains)) {
		t.Errorf("status %d: %.300s", status, body)
	}
}
