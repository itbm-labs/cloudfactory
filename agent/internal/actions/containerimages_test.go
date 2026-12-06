package actions

import (
	"encoding/base64"
	"encoding/json"
	"errors"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// containerWebsite gives a website with an image of the customer, pinned by its digest.
func containerWebsite(login *agentv1.ContainerImage) *agentv1.Website {
	w := website("ghcr.io/acme/shop:1.4")
	w.Runtime, w.ImageDigest, w.ContainerPort = "custom", sharedDigest, 3000
	w.Extensions, w.PhpIni = nil, nil
	w.ContainerImage = login
	return w
}

func TestTheImageOfACustomerIsAPullByDigestWithItsOwnPolicy(t *testing.T) {
	d, f := sharedDeps(t)
	both(d, func(d *Deps) { d.ContainerImagePolicy = "/etc/cloudfactory/container-images-policy.json" })
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: containerWebsite(&agentv1.ContainerImage{})})); err != nil {
		t.Fatal(err)
	}
	// The website user pulls the image by digest, with no shared stores and with the policy of
	// the images of the customers. Root does not pull it into the shared store.
	want := userPodman + "--storage-opt overlay.mount_program=/usr/bin/fuse-overlayfs pull --quiet --signature-policy=/etc/cloudfactory/container-images-policy.json ghcr.io/acme/shop:1.4@" + sharedDigest
	if !f.Called(want) || f.Called("podman pull") {
		t.Errorf("calls = %v", f.Calls)
	}
	// A public image needs no sign-in file.
	if f.Called(userPodman + "--storage-opt overlay.mount_program=/usr/bin/fuse-overlayfs pull --quiet --signature-policy=/etc/cloudfactory/container-images-policy.json --authfile") {
		t.Errorf("a public image has a sign-in file: %v", f.Calls)
	}
}

func TestAPrivateImageUsesASignInFileThatTheAgentRemoves(t *testing.T) {
	d, f, _ := deps(t)
	login := &agentv1.ContainerImage{Username: "octocat", Password: "ghp_secret-token"}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: containerWebsite(login)})); err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(d.Host.Home("acme_x7k2"), ".cf-registry", "auth.json")
	pull := slices.IndexFunc(f.Calls, func(c string) bool {
		return strings.HasPrefix(c, userPodman+"pull --quiet --signature-policy="+DefaultContainerImagePolicy+" --authfile="+file+" ghcr.io/acme/shop:1.4@"+sharedDigest)
	})
	removed := slices.Index(f.Calls, "runuser -u acme_x7k2 -- rm -f -- "+file)
	if pull < 0 || removed < pull {
		t.Fatalf("calls = %v", f.Calls)
	}
	// The website user writes the file from the standard input: the password is not in a
	// command line.
	var auth string
	for i, c := range f.Calls {
		if strings.Contains(c, "ghp_secret-token") {
			t.Errorf("the password is in a command line: %s", c)
		}
		if strings.HasPrefix(c, "runuser -u acme_x7k2 -- sh -c umask 077") && strings.Contains(c, ".cf-registry auth.json") {
			auth = f.Inputs[i]
		}
	}
	var got struct {
		Auths map[string]struct{ Auth string } `json:"auths"`
	}
	if err := json.Unmarshal([]byte(auth), &got); err != nil {
		t.Fatalf("the sign-in file %q: %v", auth, err)
	}
	if want := base64.StdEncoding.EncodeToString([]byte("octocat:ghp_secret-token")); got.Auths["ghcr.io"].Auth != want || len(got.Auths) != 1 {
		t.Errorf("sign-in file = %s", auth)
	}
	// The state keeps that the image is an image of the customer, but not the sign-in.
	site, err := d.State.Get(websiteID)
	if err != nil {
		t.Fatal(err)
	}
	if ci := site.Website.GetContainerImage(); ci == nil || ci.GetUsername() != "" || ci.GetPassword() != "" {
		t.Errorf("the state has %v", ci)
	}
	raw, err := marshalWebsite(containerWebsite(login))
	if err != nil || strings.Contains(string(raw), "ghp_secret-token") || strings.Contains(string(raw), "octocat") {
		t.Errorf("the state of the website is %s (%v)", raw, err)
	}
	// The request keeps its values.
	if login.GetPassword() != "ghp_secret-token" {
		t.Error("the agent changed the request")
	}
}

func TestAFailedPullStillRemovesTheSignInFile(t *testing.T) {
	d, f, _ := deps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: userPodman + "pull", Err: errors.New("unauthorized: authentication required")})
	w := containerWebsite(&agentv1.ContainerImage{Username: "octocat", Password: "wrong"})
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err == nil || !strings.Contains(err.Error(), "unauthorized") {
		t.Fatalf("err = %v", err)
	}
	if !f.Called("runuser -u acme_x7k2 -- rm -f -- " + filepath.Join(d.Host.Home("acme_x7k2"), ".cf-registry", "auth.json")) {
		t.Errorf("calls = %v", f.Calls)
	}
}

func TestTheAgentChecksTheImageOfACustomer(t *testing.T) {
	for name, change := range map[string]func(w *agentv1.Website){
		"a PHP runtime": func(w *agentv1.Website) { w.Runtime = "frankenphp" },
		"no digest":     func(w *agentv1.Website) { w.ImageDigest = "" },
		"a user name with a colon": func(w *agentv1.Website) {
			w.ContainerImage = &agentv1.ContainerImage{Username: "a:b", Password: "secret"}
		},
		"a password on two lines": func(w *agentv1.Website) {
			w.ContainerImage = &agentv1.ContainerImage{Username: "octocat", Password: "a\nb"}
		},
		"a password with no user name": func(w *agentv1.Website) {
			w.ContainerImage = &agentv1.ContainerImage{Password: "secret"}
		},
	} {
		w := containerWebsite(&agentv1.ContainerImage{})
		change(w)
		if err := CheckWebsite(w); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
	if err := CheckWebsite(containerWebsite(&agentv1.ContainerImage{Username: "octocat", Password: "ghp_x"})); err != nil {
		t.Error(err)
	}
}

func TestTheSignInFileIsForTheRegistryOfTheImage(t *testing.T) {
	for image, registry := range map[string]string{
		"ghcr.io/acme/shop:1.4":             "ghcr.io",
		"registry.example:5000/team/api:v2": "registry.example:5000",
		"docker.io/library/nginx:1.29":      "docker.io",
	} {
		got, err := registryAuth(image, "u", "p")
		if err != nil || !strings.HasPrefix(got, `{"auths":{"`+registry+`":{"auth":"`) {
			t.Errorf("%s: %s (%v)", image, got, err)
		}
	}
	if _, err := registryAuth("shop:1.4", "u", "p"); err == nil {
		t.Error("an image with no registry has a sign-in file")
	}
}

func TestThePullOptionsComeBeforeTheReference(t *testing.T) {
	got := containerPull(false, "ghcr.io/acme/shop:1.4@"+sharedDigest, "/p.json", "/home/u/.cf-registry/auth.json")
	want := []string{"pull", "--quiet", "--signature-policy=/p.json", "--authfile=/home/u/.cf-registry/auth.json", "ghcr.io/acme/shop:1.4@" + sharedDigest}
	if !slices.Equal(got, want) {
		t.Errorf("arguments = %v", got)
	}
}
