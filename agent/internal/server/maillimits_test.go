package server

import (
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

// The panel sends the sending limits with the hash of the limits. The agent does not know the
// field of the hash, and the codec drops it.
func TestTheSendingLimitsJobAcceptsTheRequestOfThePanel(t *testing.T) {
	dir := t.TempDir()
	ev := &events{got: map[string][]panel.Event{}}
	runner := &jobs.Runner{Dir: filepath.Join(dir, "jobs"), Reporter: ev}
	// The server has no mail server.
	svc := &Service{Deps: &actions.Deps{MailConfigDir: filepath.Join(dir, "mail")}, Runner: runner}
	srv := httptest.NewServer(Handler(svc))
	defer srv.Close()
	post := func(body string) (int, string) {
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
