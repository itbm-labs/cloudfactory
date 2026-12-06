package main

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// shopImage is the image of a fake panel. Its digest is 64 times the digit.
func shopImage(digit string) string {
	return `{"id":"I1","customerId":"C1","customerName":"Acme Ltd","name":"Shop API","reference":"ghcr.io/acme/shop","tag":"1.4","digest":"sha256:` + strings.Repeat(digit, 64) + `","containerPort":3000,"command":[],"registryUsername":"octocat","websites":2}`
}

// containerImagePanel answers like the panel API for the container images of one customer.
// It records each change as "METHOD path body".
func containerImagePanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	shop, newer := shopImage("1"), shopImage("2")
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		}
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		switch {
		case path == "/container-images" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[` + shop + `],"canAdd":true}`))
		case path == "/container-images" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(shop))
		case path == "/container-images/I1" && r.Method == http.MethodPatch:
			if strings.Contains(string(body), `"tag"`) {
				w.WriteHeader(http.StatusAccepted)
				w.Write([]byte(`{"image":` + newer + `,"jobs":[{"id":"J1"},{"id":"J2"}]}`))
				return
			}
			w.Write([]byte(`{"image":` + shop + `,"jobs":[]}`))
		case path == "/container-images/I1" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusConflict)
			w.Write([]byte(`{"message":"A website uses this image. Change the runtime of the website first."}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	return srv, &calls
}

func TestContainerImagesListAndGet(t *testing.T) {
	srv, _ := containerImagePanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"container-images", "list"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 2 || row(lines[1]) != "Shop API ghcr.io/acme/shop:1.4 111111111111 3000 2 Acme Ltd I1" {
		t.Errorf("output:\n%s", out)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"container-images", "get", "shop api"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Image:         ghcr.io/acme/shop:1.4\n", "Sign-in:       user octocat\n", "Command:       the command of the image\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
}

func TestContainerImagesChanges(t *testing.T) {
	srv, calls := containerImagePanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	t.Setenv(registryPasswordEnv, "ghp_secret")

	for _, args := range [][]string{
		{"container-images", "add", "Shop API", "--image", "ghcr.io/acme/shop", "--tag", "1.4", "--port", "3000", "--arg", "node", "--arg", "server.js", "--user", "octocat"},
		{"container-images", "update", "Shop API"},
		{"container-images", "set", "I1", "--port", "8080", "--no-command"},
		{"container-images", "set", "I1", "--password"},
		{"container-images", "set", "I1", "--no-sign-in"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`POST /api/v1/container-images {"command":["node","server.js"],"containerPort":3000,"name":"Shop API","reference":"ghcr.io/acme/shop","registryPassword":"ghp_secret","registryUsername":"octocat","tag":"1.4"}`,
		`PATCH /api/v1/container-images/I1 {"tag":"1.4"}`,
		`PATCH /api/v1/container-images/I1 {"command":null,"containerPort":8080}`,
		`PATCH /api/v1/container-images/I1 {"registryPassword":"ghp_secret"}`,
		`PATCH /api/v1/container-images/I1 {"registryUsername":null}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
	if !strings.Contains(out.String(), "2 websites get the change now.") || !strings.Contains(out.String(), "Digest:        sha256:2222") {
		t.Errorf("output:\n%s", out)
	}

	// The API refuses to remove an image that a website uses. A change needs a flag.
	if err := a.dispatch(ctx, []string{"container-images", "remove", "I1"}); err == nil || !strings.Contains(err.Error(), "A website uses this image") {
		t.Errorf("error: %v", err)
	}
	if err := a.dispatch(ctx, []string{"container-images", "set", "I1"}); err == nil {
		t.Error("a change with no flag is not an error")
	}
	if err := a.dispatch(ctx, []string{"container-images", "add", "Shop"}); err == nil || !strings.Contains(err.Error(), "--image") {
		t.Errorf("error: %v", err)
	}
}

// The text after an update tells if the tag has a new digest. With no new digest, the websites
// that run an older version of the image get the current version again.
func TestContainerImagesUpdateText(t *testing.T) {
	for _, c := range []struct {
		digit string
		jobs  int
		want  string
	}{
		{"2", 2, "2 websites get the change now. See cf jobs list.\nName:"},
		{"1", 0, "The tag 1.4 has no new digest.\nName:"},
		{"1", 1, "The tag 1.4 has no new digest.\n1 website that runs an older version gets the current version now. See cf jobs list.\nName:"},
		{"1", 2, "The tag 1.4 has no new digest.\n2 websites that run an older version get the current version now. See cf jobs list.\nName:"},
	} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Content-Type", "application/json")
			if r.Method == http.MethodGet {
				w.Write([]byte(`{"data":[` + shopImage("1") + `],"canAdd":true}`))
				return
			}
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"image":` + shopImage(c.digit) + `,"jobs":[` + strings.TrimSuffix(strings.Repeat(`{"id":"J1"},`, c.jobs), ",") + `]}`))
		}))
		a, out := testApp(srv)
		err := a.dispatch(context.Background(), []string{"container-images", "update", "Shop API"})
		srv.Close()
		if err != nil {
			t.Fatal(err)
		}
		if !strings.HasPrefix(out.String(), c.want) {
			t.Errorf("digest %s and %d jobs, output:\n%s", c.digit, c.jobs, out)
		}
	}
}

// The command of an image has one meaning: an argument with a space, a quote or no text gets
// quotes.
func TestContainerImageCommandLine(t *testing.T) {
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"node", "server.js"}, "node server.js"},
		{[]string{"sh", "-c", "exec node server.js"}, `sh -c "exec node server.js"`},
		{[]string{"echo", "", "it's", `say "hi"`, "a\tb"}, `echo "" "it's" "say \"hi\"" "a\tb"`},
	} {
		if got := commandLine(c.args); got != c.want {
			t.Errorf("commandLine(%q) = %s, want %s", c.args, got, c.want)
		}
	}
}

// With --json, a change shows the whole answer of the API: the image and the jobs.
func TestContainerImagesChangeJSON(t *testing.T) {
	srv, _ := containerImagePanel(t)
	defer srv.Close()
	a, out := testApp(srv)

	if err := a.dispatch(context.Background(), []string{"container-images", "update", "Shop API", "--json"}); err != nil {
		t.Fatal(err)
	}
	var answer struct {
		Image map[string]any   `json:"image"`
		Jobs  []map[string]any `json:"jobs"`
	}
	if err := json.Unmarshal(out.Bytes(), &answer); err != nil {
		t.Fatalf("%v in:\n%s", err, out)
	}
	if !strings.HasPrefix(fmt.Sprint(answer.Image["digest"]), "sha256:2222") || len(answer.Jobs) != 2 || answer.Jobs[0]["id"] != "J1" {
		t.Errorf("output:\n%s", out)
	}
}
