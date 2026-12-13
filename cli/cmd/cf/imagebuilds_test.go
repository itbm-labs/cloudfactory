package main

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// The builds of an image from a Dockerfile in the Git repository of a website.
func TestDeploysWithADockerfile(t *testing.T) {
	var last map[string]any
	canBuild := true
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch r.Method + " " + strings.TrimPrefix(r.URL.Path, "/api/v1") {
		case "GET /websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running"}]}`))
		case "GET /websites/W1/deploy", "PUT /websites/W1/deploy":
			if r.Method == http.MethodPut {
				b, _ := io.ReadAll(r.Body)
				last = nil
				json.Unmarshal(b, &last)
			}
			answer := map[string]any{
				"source": map[string]any{"repository": "git@github.com:acme/shop.git", "branch": "main", "webDirectory": ".", "trigger": "manual",
					"buildCommands": []string{"make"}, "buildMode": "dockerfile", "dockerfile": "docker/web.Dockerfile", "buildContext": "web", "containerPort": 8000,
					"deployKey": "ssh-ed25519 AAAA cloudfactory", "secrets": []string{}},
				"releases": []map[string]any{{"id": "R1", "createdAt": "2026-11-29T10:00:00Z", "state": "ready", "live": true, "trigger": "manual",
					"commit": "4f9a1c2d5e6f7a8b", "message": "Add the basket", "imageId": "sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"}},
				"canBuildImage": canBuild,
			}
			json.NewEncoder(w).Encode(answer)
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"deploys", "connect", "shop.example", "--build-mode", "dockerfile", "--dockerfile", "docker/web.Dockerfile", "--build-context", "web", "--container-port", "8000"}); err != nil {
		t.Fatal(err)
	}
	if last["buildMode"] != "dockerfile" || last["dockerfile"] != "docker/web.Dockerfile" || last["buildContext"] != "web" || last["containerPort"] != float64(8000) {
		t.Errorf("connect = %+v", last)
	}
	for _, want := range []string{"Build:          the image from docker/web.Dockerfile, directory web, port 8000", "0123456789ab"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("connect has no %q: %s", want, out)
		}
	}
	// The build commands stay in the settings, but a build of the image does not run them.
	if strings.Contains(out.String(), "make") {
		t.Errorf("connect shows the build commands: %s", out)
	}

	// A change of a different setting sends no setting of the build.
	if err := a.dispatch(ctx, []string{"deploys", "connect", "shop.example", "--trigger", "webhook"}); err != nil {
		t.Fatal(err)
	}
	for _, key := range []string{"buildMode", "dockerfile", "buildContext", "containerPort"} {
		if _, has := last[key]; has {
			t.Errorf("a change of the trigger sent %s: %+v", key, last)
		}
	}

	canBuild = false
	out.Reset()
	if err := a.dispatch(ctx, []string{"deploys", "show", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "does not include own container images") {
		t.Errorf("show has no plan warning: %s", out)
	}
}
