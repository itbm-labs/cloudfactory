package actions

import (
	"bytes"
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/images"
)

// testBuilder is the builder image of the tests. The shared store of the tests has one image
// (sharedDeps), so the builder is that image.
const testBuilder = sharedRef

// ownStorageOpt is the storage option of a website user that does not use the shared store
// (ownStorage).
const ownStorageOpt = "--storage-opt overlay.mount_program=/usr/bin/fuse-overlayfs "

// builtID is the ID that "podman image inspect" gives for a built image in the tests.
const builtID = "5f2c0b8e9a7d6c4b3a291807f6e5d4c3b2a19087f6e5d4c3b2a19087f6e5d4c3"

// buildDeps gives deps with a shared image store and a builder image, and a website that runs
// a container image of the customer.
func buildDeps(t *testing.T) (*Deps, *execx.Fake) {
	t.Helper()
	d, f := sharedDeps(t)
	both(d, func(d *Deps) { d.BuilderImage = testBuilder })
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: containerWebsite(&agentv1.ContainerImage{})})); err != nil {
		t.Fatal(err)
	}
	f.Calls, f.Inputs = nil, nil
	f.Rules = append(f.Rules,
		execx.Rule{Prefix: buildStart, Output: "cf-commit:4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d feat: a Dockerfile\n"},
		execx.Rule{Prefix: userPodman + "image inspect --format {{.Id}} " + BuiltImageRepository + ":", Output: builtID + "\n"},
	)
	return d, f
}

// builtWebsite gives the website of a release with a built image.
func builtWebsite(release string) *agentv1.Website {
	w := containerWebsite(nil)
	w.Image, w.ImageDigest = builtImageRef(release), ""
	w.DocumentRoot = "releases/" + release
	return w
}

// buildRequest gives a deploy that builds the Dockerfile of the release.
func buildRequest() *agentv1.DeployRequest {
	return &agentv1.DeployRequest{
		JobId: jobID2, Website: builtWebsite(releaseID), ReleaseId: releaseID, Repository: "git@github.com:acme/shop.git", Branch: "main",
		DeployKey:  "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----\n",
		ImageBuild: &agentv1.ImageBuild{Dockerfile: "docker/web.Dockerfile", Context: "."},
	}
}

func TestADeployBuildsTheImageOfTheReleaseFromItsDockerfile(t *testing.T) {
	d, f := buildDeps(t)
	app, home := d.Host.AppDir("acme_x7k2"), d.Host.Home("acme_x7k2")
	f.Rules = append(f.Rules,
		execx.Rule{Prefix: asSite + "ls -1 -- " + app + "/releases", Output: releaseID + "\n" + oldID + "\n01JBQ3Z5K8N6T4W2X9Y7R5P3Q9\n"},
		// The owner removed the directory of the release ...Q8, but its image is still there.
		execx.Rule{Prefix: userPodman + "images --format {{.Repository}}:{{.Tag}}", Output: strings.Join([]string{
			"localhost/cf-build:" + releaseID,
			"localhost/cf-build:" + oldID,
			"localhost/cf-build:01JBQ3Z5K8N6T4W2X9Y7R5P3Q9",
			"localhost/cf-build:01JBQ3Z5K8N6T4W2X9Y7R5P3Q8",
			"localhost/cf-build:<none>",
			"ghcr.io/acme/shop:1.4",
		}, "\n")},
	)
	req := buildRequest()
	req.KeepReleases = []string{oldID}
	job, err := d.Deploy(req)
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	// The steps of a deploy do not change: the panel counts them.
	names := []string{}
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if got := strings.Join(names, "|"); got != "Get the code|Build|Migrate the database|Check image signature|Start new container on a copy|Health check|Switch traffic|Stop old container|Remove old releases" {
		t.Errorf("steps = %s", got)
	}

	var fetch, build string
	for _, c := range f.Calls {
		if strings.HasPrefix(c, buildStart) {
			if strings.Contains(c, "git init") {
				fetch = c
			} else {
				build = c
			}
		}
	}
	// Git runs in the builder: the image of the release does not exist yet.
	if !strings.Contains(fetch, "--userns=keep-id --cap-drop=all --security-opt=no-new-privileges --read-only") || !strings.Contains(fetch, " "+testBuilder+" sh -c set -e\nexport GIT_WORK_TREE") {
		t.Errorf("fetch = %s", fetch)
	}
	for _, want := range []string{
		"-p CPUQuota=100% -p MemoryMax=1073741824 -p MemorySwapMax=0 -p TasksMax=100 -- podman --runtime=/usr/local/bin/runsc",
		// gVisor keeps the changes of the root file system in a file on the disk of the
		// website, not in the home directory.
		" --runtime-flag=ignore-cgroups --runtime-flag=overlay2=root:dir=" + app + " run ",
		"run --rm --pull=never --network=pasta --image-volume=ignore --cap-drop=all --cap-add=CHOWN,DAC_OVERRIDE,FOWNER,FSETID,SETFCAP,SETGID,SETUID,SYS_CHROOT --security-opt=no-new-privileges --tmpfs=/tmp --env=HOME=/tmp",
		"--volume=" + home + "/.cf-build-src:/src:ro,Z --volume=" + home + "/.cf-build:/out:Z --workdir=/src " + testBuilder + " sh -c set -e\nexec 1>&2\nbuildah bud",
		" sh /src/docker/web.Dockerfile /src localhost/cf-build:" + releaseID,
	} {
		if !strings.Contains(build, want) {
			t.Errorf("the build has no %q:\n%s", want, build)
		}
	}
	if !f.Called(asSite + d.agentBinary() + " " + CopyReleaseCommand + " " + app + " " + releaseID + " " + home + "/.cf-build-src ") {
		t.Errorf("the agent did not stage the release: %v", f.Calls)
	}
	// Buildah is root only in the user namespace of the website user, and the release is
	// read-only.
	if strings.Contains(build, "--userns") || strings.Contains(build, "--read-only") || strings.Contains(build, "--volume="+app+":") {
		t.Errorf("build = %s", build)
	}
	// The user gets a full copy of the image, with no layer of the shared store.
	if !f.Called(userPodman + ownStorageOpt + "load --quiet --signature-policy=" + DefaultContainerImagePolicy + " --input=" + home + "/.cf-build/image.tar") {
		t.Errorf("no load: %v", f.Calls)
	}
	if !f.Called(asSite + "rm -rf -- " + home + "/.cf-build " + home + "/.cf-build-src") {
		t.Error("the agent did not remove the archive of the build")
	}
	// The agent checks the built image, and pulls nothing.
	if !f.Called(userPodman+"image exists localhost/cf-build:"+releaseID) || f.Called(userPodman+"pull") || f.Called(userPodman+"--storage-opt overlay.mount_program=/usr/bin/fuse-overlayfs pull") {
		t.Errorf("calls = %v", f.Calls)
	}
	unit := readFile(t, mustUnitDir(t, d)+"/cf-acme_x7k2-b.container")
	if !strings.Contains(unit, "Image=localhost/cf-build:"+releaseID+"\n") || !strings.Contains(unit, ":3000\n") {
		t.Errorf("unit = %s", unit)
	}
	// Each built image of a release that the panel does not keep goes, also when the owner
	// removed the directory of the release. The images of the kept releases and the images
	// that the agent did not build stay.
	var rmi []string
	for _, c := range f.Calls {
		if r, ok := strings.CutPrefix(c, userPodman+"rmi --ignore "); ok {
			rmi = append(rmi, r)
		}
	}
	if got := strings.Join(rmi, " "); got != "localhost/cf-build:01JBQ3Z5K8N6T4W2X9Y7R5P3Q9 localhost/cf-build:01JBQ3Z5K8N6T4W2X9Y7R5P3Q8" {
		t.Errorf("rmi = %s", got)
	}
	// The panel marks each of these releases removed: a release with no image cannot go live.
	if got := job.Result()["removed"]; !slices.Equal(got.([]string), []string{"01JBQ3Z5K8N6T4W2X9Y7R5P3Q9", "01JBQ3Z5K8N6T4W2X9Y7R5P3Q8"}) {
		t.Errorf("removed = %v", got)
	}
	if r := job.Result(); r["imageId"] != "sha256:"+builtID || r["commit"] != "4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d" {
		t.Errorf("result = %v", r)
	}
	site, _ := d.State.Get(websiteID)
	if site.Website.GetImage() != builtImageRef(releaseID) {
		t.Errorf("site = %+v", site)
	}
}

func TestAFailedImageBuildKeepsTheReleaseThatTheWebsiteHas(t *testing.T) {
	d, f := buildDeps(t)
	f.Rules = append([]execx.Rule{{Prefix: buildStart, Do: func() error {
		if strings.Contains(f.Calls[len(f.Calls)-1], "buildah bud") {
			return errors.New("runuser -u acme_x7k2 -- env …: exit status 1: Error: building at STEP \"RUN make\": the command failed")
		}
		return nil
	}}}, f.Rules...)
	job, err := d.Deploy(buildRequest())
	if err != nil {
		t.Fatal(err)
	}
	err = runSteps(t, job, nil)
	if err == nil || err.Error() != `the image build failed: exit status 1: Error: building at STEP "RUN make": the command failed` {
		t.Fatalf("err = %v", err)
	}
	site, _ := d.State.Get(websiteID)
	if site.Suffix != "" || site.Website.GetImage() != "ghcr.io/acme/shop:1.4" {
		t.Errorf("the website changed: %+v", site)
	}
	if f.Called(userPodman+ownStorageOpt+"load") || !f.Called(userPodman+"rmi --ignore localhost/cf-build:"+releaseID) || !f.Called(asSite+"rm -rf -- "+d.Host.AppDir("acme_x7k2")+"/releases/"+releaseID) {
		t.Errorf("calls = %v", f.Calls)
	}
}

func TestADeployRefusesABadImageBuild(t *testing.T) {
	d, _ := buildDeps(t)
	for name, change := range map[string]func(r *agentv1.DeployRequest){
		"Dockerfile outside the release": func(r *agentv1.DeployRequest) { r.ImageBuild.Dockerfile = "../Dockerfile" },
		"absolute Dockerfile":            func(r *agentv1.DeployRequest) { r.ImageBuild.Dockerfile = "/etc/passwd" },
		"no Dockerfile":                  func(r *agentv1.DeployRequest) { r.ImageBuild.Dockerfile = "" },
		"context outside the release":    func(r *agentv1.DeployRequest) { r.ImageBuild.Context = "../.." },
		"no context":                     func(r *agentv1.DeployRequest) { r.ImageBuild.Context = "" },
		"image of a different release":   func(r *agentv1.DeployRequest) { r.Website.Image = builtImageRef(oldID) },
		"image from a registry":          func(r *agentv1.DeployRequest) { r.Website.Image = "ghcr.io/acme/shop:1.4" },
		"build commands":                 func(r *agentv1.DeployRequest) { r.BuildCommands = []string{"make"} },
		"no build with a built image":    func(r *agentv1.DeployRequest) { r.ImageBuild = nil },
		"a runtime that is not custom":   func(r *agentv1.DeployRequest) { r.Website.Runtime = "frankenphp" },
	} {
		req := buildRequest()
		change(req)
		if _, err := d.Deploy(req); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
	// An agent with no builder image cannot build.
	both(d, func(d *Deps) { d.BuilderImage = "" })
	if _, err := d.Deploy(buildRequest()); err == nil || !strings.Contains(err.Error(), "no image builder") {
		t.Errorf("no builder: %v", err)
	}
}

func TestTheAgentChecksABuiltImage(t *testing.T) {
	if err := CheckWebsite(builtWebsite(releaseID)); err != nil {
		t.Fatal(err)
	}
	for name, change := range map[string]func(w *agentv1.Website){
		"a tag that is not a release": func(w *agentv1.Website) { w.Image = BuiltImageRepository + ":latest" },
		"a digest":                    func(w *agentv1.Website) { w.ImageDigest = sharedDigest },
		"a sign-in to a registry":     func(w *agentv1.Website) { w.ContainerImage = &agentv1.ContainerImage{} },
		"a PHP runtime":               func(w *agentv1.Website) { w.Runtime = "frankenphp" },
	} {
		w := builtWebsite(releaseID)
		change(w)
		if err := CheckWebsite(w); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
	if isBuiltImage("localhost/cf-builder:1.0") || builtRelease(builtImageRef("../x")) != "" || builtRelease(builtImageRef(releaseID)) != releaseID {
		t.Error("the name of a built image")
	}
}

func TestGitRunsInTheBuilderForACustomImage(t *testing.T) {
	d, f := buildDeps(t)
	req := deployRequest()
	req.Website = containerWebsite(&agentv1.ContainerImage{})
	req.Website.DocumentRoot = "releases/" + releaseID + "/public"
	req.Secrets = nil
	if err := run(t)(d.Deploy(req)); err != nil {
		t.Fatal(err)
	}
	// Git runs in the builder, and the build commands run in the image of the website, which
	// the agent pulled first.
	if fetch, _ := called(f, buildStart); !strings.Contains(fetch, " "+testBuilder+" sh -c set -e\nexport GIT_WORK_TREE") {
		t.Errorf("fetch = %s", fetch)
	}
	builds := buildCalls(f)
	if len(builds) != 1 || !strings.Contains(builds[0], " ghcr.io/acme/shop:1.4@"+sharedDigest+" sh -c set -e\nexec 1>&2\ncomposer install") {
		t.Errorf("builds = %v", builds)
	}
	if !f.Called(userPodman + "--storage-opt overlay.mount_program=/usr/bin/fuse-overlayfs pull --quiet --signature-policy=" + DefaultContainerImagePolicy + " ghcr.io/acme/shop:1.4@" + sharedDigest) {
		t.Errorf("no pull of the image of the website: %v", f.Calls)
	}

	// A PHP website gets the code in its own image, as before.
	d, f, _ = withSite(t)
	both(d, func(d *Deps) { d.BuilderImage = testBuilder })
	if err := run(t)(d.Deploy(deployRequest())); err != nil {
		t.Fatal(err)
	}
	if fetch, _ := called(f, buildStart); !strings.Contains(fetch, " "+siteImage+" sh -c set -e\nexport GIT_WORK_TREE") {
		t.Errorf("fetch = %s", fetch)
	}
}

func TestGoBackToAReleaseWithABuiltImage(t *testing.T) {
	d, f := buildDeps(t)
	w := builtWebsite(oldID)
	if err := run(t)(d.ActivateRelease(&agentv1.ActivateReleaseRequest{JobId: jobID2, Website: w, ReleaseId: oldID})); err != nil {
		t.Fatal(err)
	}
	site, _ := d.State.Get(websiteID)
	if site.Website.GetImage() != builtImageRef(oldID) || !f.Called(userPodman+"image exists localhost/cf-build:"+oldID) {
		t.Errorf("site = %+v, calls = %v", site, f.Calls)
	}
	// The image of a release is the image of that release only.
	if _, err := d.ActivateRelease(&agentv1.ActivateReleaseRequest{JobId: jobID2, Website: builtWebsite(releaseID), ReleaseId: oldID}); err == nil {
		t.Error("the image of a different release: no error")
	}

	// The image of the release is not on the server.
	d, f = buildDeps(t)
	f.Rules = append([]execx.Rule{{Prefix: userPodman + "image exists localhost/cf-build:", Err: errors.New("exit status 1")}}, f.Rules...)
	err := run(t)(d.ActivateRelease(&agentv1.ActivateReleaseRequest{JobId: jobID2, Website: w, ReleaseId: oldID}))
	if err == nil || !strings.Contains(err.Error(), "Deploy the website again") {
		t.Errorf("err = %v", err)
	}
}

// A runtime change from one built image to a different one keeps the old image: it is the
// image of a release that stays for "Go back".
func TestARuntimeChangeKeepsTheImageOfARelease(t *testing.T) {
	d, f := buildDeps(t)
	if err := run(t)(d.ActivateRelease(&agentv1.ActivateReleaseRequest{JobId: jobID2, Website: builtWebsite(oldID), ReleaseId: oldID})); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	if err := run(t)(d.ActivateRelease(&agentv1.ActivateReleaseRequest{JobId: jobID2, Website: builtWebsite(releaseID), ReleaseId: releaseID})); err != nil {
		t.Fatal(err)
	}
	if f.Called(userPodman+"image inspect --format {{.Id}} localhost/cf-build:"+oldID) || f.Called(userPodman+"rmi") {
		t.Errorf("the agent removed the image of a release: %v", f.Calls)
	}
}

func TestAStagingCopyGetsTheBuiltImageOfTheSource(t *testing.T) {
	d, f := buildDeps(t)
	if err := run(t)(d.ActivateRelease(&agentv1.ActivateReleaseRequest{JobId: jobID2, Website: builtWebsite(oldID), ReleaseId: oldID})); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	copyOf := builtWebsite(oldID)
	copyOf.Id, copyOf.UnixUser = "01JBQ3Z5K8N6T4W2X9Y7R5P3M9", "bravo_a1b2"
	copyOf.Domains = []*agentv1.Domain{{Name: "staging.acme.example", Kind: "primary"}}
	req := &agentv1.WebsiteRequest{JobId: jobID, Website: copyOf, CopyFrom: websiteID, CopyFromUnixUser: "acme_x7k2"}
	if err := run(t)(d.CreateWebsite(req)); err != nil {
		t.Fatal(err)
	}
	// The source user saves the image, and the user of the copy loads it.
	want := userPodman + ownStorageOpt + "save --format oci-archive localhost/cf-build:" + oldID + " | runuser -u bravo_a1b2 -- env XDG_RUNTIME_DIR=/run/user/20001 podman " + ownStorageOpt + "load --quiet --signature-policy=" + DefaultContainerImagePolicy
	if !f.Called(want) || !f.Called("runuser -u bravo_a1b2 -- env XDG_RUNTIME_DIR=/run/user/20001 podman image exists localhost/cf-build:"+oldID) {
		t.Errorf("calls = %v", f.Calls)
	}

	// The source must run that image.
	d, _ = buildDeps(t)
	err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID2, Website: copyOf, CopyFrom: websiteID, CopyFromUnixUser: "acme_x7k2"}))
	if err == nil || !strings.Contains(err.Error(), "does not run the image") {
		t.Errorf("err = %v", err)
	}
}

func TestAWebsiteMoveCarriesItsBuiltImage(t *testing.T) {
	from, to, fromRun, toRun := sitePair(t)
	if _, err := from.State.Reserve(&Site{ID: websiteID, UnixUser: "acme_x7k2", Website: builtWebsite(releaseID)}); err != nil {
		t.Fatal(err)
	}
	image := strings.Repeat("oci archive ", 200_000)
	fromRun.Rules = append(fromRun.Rules, execx.Rule{Prefix: userPodman + "save --format oci-archive localhost/cf-build:" + releaseID, Output: image})
	sent, ok, received := transfer(t, from, to)
	if sent != nil || !ok || received != nil {
		t.Fatalf("send: %v, receive: %v %v", sent, ok, received)
	}
	load := userPodman + "load --quiet --signature-policy=" + DefaultContainerImagePolicy
	for i, c := range toRun.Calls {
		if c == load && toRun.Inputs[i] != image {
			t.Errorf("podman load got %d bytes of the image", len(toRun.Inputs[i]))
		}
	}
	if !toRun.Called(load) {
		t.Errorf("no load: %q", toRun.Calls)
	}

	// The image cannot be read: the move fails, and the new server does not accept it.
	from, to, fromRun, _ = sitePair(t)
	if _, err := from.State.Reserve(&Site{ID: websiteID, UnixUser: "acme_x7k2", Website: builtWebsite(releaseID)}); err != nil {
		t.Fatal(err)
	}
	fromRun.Rules = append(fromRun.Rules, execx.Rule{Prefix: userPodman + "save", Err: errors.New("exit status 125")})
	sent, ok, received = transfer(t, from, to)
	if sent == nil || !ok || received == nil {
		t.Errorf("send: %v, receive: %v %v", sent, ok, received)
	}
}

// The new server loads an image part only for a website that runs a built image, and only up
// to a limit.
func TestAWebsiteMoveRefusesAnImagePartThatTheWebsiteDoesNotHave(t *testing.T) {
	image := strings.Repeat("oci archive ", 200_000)
	sender := func(t *testing.T) (*Deps, *Deps, *execx.Fake) {
		from, to, fromRun, toRun := sitePair(t)
		if _, err := from.State.Reserve(&Site{ID: websiteID, UnixUser: "acme_x7k2", Website: builtWebsite(releaseID)}); err != nil {
			t.Fatal(err)
		}
		fromRun.Rules = append(fromRun.Rules, execx.Rule{Prefix: userPodman + "save --format oci-archive localhost/cf-build:" + releaseID, Output: image})
		return from, to, toRun
	}
	load := userPodman + "load --quiet --signature-policy=" + DefaultContainerImagePolicy

	// The website on the new server runs no built image, for example because a go back failed
	// after the change on the old server. The new server does not load the image, and the move
	// continues.
	from, to, toRun := sender(t)
	_, ok, received := transferAs(t, from, to, containerWebsite(nil))
	if !ok || received != nil || toRun.Called(load) {
		t.Errorf("receive: %v %v, calls %q", ok, received, toRun.Calls)
	}

	// The image is larger than the limit.
	_, to, _ = sender(t)
	frames := func(data string) io.Reader {
		var b bytes.Buffer
		w := frameWriter{w: &b}
		if _, err := io.WriteString(w, data); err != nil || w.end() != nil {
			t.Fatal(err)
		}
		return &frameReader{r: &b}
	}
	for _, want := range []string{builtImageRef(releaseID), ""} {
		err := to.readBuiltImage(context.Background(), frames(image), "acme_x7k2", want, int64(len(image)-1))
		if !errors.Is(err, errTooLargeImage) {
			t.Errorf("want %q: err = %v", want, err)
		}
		// An image of exactly the limit arrives.
		if err := to.readBuiltImage(context.Background(), frames(image), "acme_x7k2", want, int64(len(image))); err != nil {
			t.Errorf("want %q: err = %v", want, err)
		}
	}
	// The limit is the disk limit of the website only when it is larger than maxBuiltImage: a
	// server with no disk limits builds an image of any size.
	small := builtWebsite(releaseID)
	small.Limits.DiskBytes = 1 << 30
	if got := builtImageLimit(small); got != maxBuiltImage {
		t.Errorf("limit = %d", got)
	}
	small.Limits.DiskBytes = maxBuiltImage + 1
	if got := builtImageLimit(small); got != maxBuiltImage+1 {
		t.Errorf("limit = %d", got)
	}

	// The archive does not have the image of the website.
	from, to, toRun = sender(t)
	toRun.Rules = append(toRun.Rules, execx.Rule{Prefix: userPodman + "image exists localhost/cf-build:" + releaseID, Err: errors.New("exit status 1")})
	if _, ok, received = transfer(t, from, to); !ok || received == nil || !strings.Contains(received.Error(), "does not have the image") {
		t.Errorf("receive: %v %v", ok, received)
	}

	// The old server sends no image for a website that runs a built image.
	from, to, _, _ = sitePair(t)
	if _, ok, received = transferAs(t, from, to, builtWebsite(releaseID)); !ok || received == nil || !strings.Contains(received.Error(), "did not send the image") {
		t.Errorf("receive: %v %v", ok, received)
	}
}

// A branch check waits builderWait at most for the builder image: the panel waits for the
// answer to all the checks. The pull goes on after the request, and a later check uses the image.
func TestABranchCheckDoesNotWaitForASlowPullOfTheBuilder(t *testing.T) {
	d, f := buildDeps(t)
	old := builderWait
	builderWait = 50 * time.Millisecond
	t.Cleanup(func() { builderWait = old })
	store := rootOf(d).Images.(*images.Store)
	if err := os.RemoveAll(filepath.Join(store.Root, images.StoreName(testBuilder))); err != nil {
		t.Fatal(err)
	}
	release := make(chan struct{})
	f.Rules = append([]execx.Rule{{Prefix: "podman pull --quiet " + testBuilder, Do: func() error {
		<-release
		return os.MkdirAll(filepath.Join(store.Root, ".pull-"+images.StoreName(testBuilder)), 0o700)
	}}}, f.Rules...)
	f.Rules = append([]execx.Rule{{Prefix: lsRemoteStart, Output: "4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d\trefs/heads/main\n"}}, f.Rules...)
	check := &agentv1.CheckBranchesRequest{Checks: []*agentv1.BranchCheck{{WebsiteId: websiteID, Repository: "https://github.com/acme/shop.git", Branch: "main"}}}
	// A later request waits for the same pull, and does not start a new one.
	running := func() *builderRun {
		d.builderRuns.mu.Lock()
		defer d.builderRuns.mu.Unlock()
		return d.builderRuns.run
	}
	var first *builderRun
	for i := range 2 {
		heads, err := d.CheckBranches(context.Background(), check)
		if err != nil || !strings.Contains(heads.GetHeads()[0].GetError(), "getting the builder image") {
			t.Fatalf("heads = %v, err = %v", heads, err)
		}
		if i == 0 {
			first = running()
		}
		if first == nil || running() != first {
			t.Fatalf("request %d: a different pull", i)
		}
	}

	// The pull is complete. The next check runs Git in the builder image.
	close(release)
	builderWait = 5 * time.Second
	heads, err := d.CheckBranches(context.Background(), check)
	if err != nil || heads.GetHeads()[0].GetCommit() == "" {
		t.Fatalf("heads = %v, err = %v", heads, err)
	}
	pulls := 0
	for _, c := range f.Calls {
		if strings.HasPrefix(c, "podman pull --quiet "+testBuilder) {
			pulls++
		}
	}
	if pulls != 1 {
		t.Errorf("%d pulls of the builder", pulls)
	}
	if call, _ := called(f, lsRemoteStart); !strings.Contains(call, " "+testBuilder+" sh -c set -e\ngit ls-remote") {
		t.Errorf("check = %s", call)
	}
}

// A pull of the builder that failed stays for builderRetry: the checks give its error and do
// not start a new pull each minute. After builderRetry, the next check starts a new pull.
func TestAFailedPullOfTheBuilderWaitsBeforeTheNextPull(t *testing.T) {
	old := builderRetry
	builderRetry = 100 * time.Millisecond
	t.Cleanup(func() { builderRetry = old })
	var b builderRuns
	pulls := 0
	fail := func() error { pulls++; return errors.New("the registry refused the pull") }
	first := b.start(fail)
	<-first.done
	if again := b.start(fail); again != first || pulls != 1 || again.err == nil {
		t.Fatalf("a new pull before builderRetry: %d pulls, err = %v", pulls, again.err)
	}
	time.Sleep(3 * builderRetry)
	next := b.start(func() error { pulls++; return nil })
	<-next.done
	if next == first || pulls != 2 || next.err != nil {
		t.Fatalf("no new pull after builderRetry: %d pulls, err = %v", pulls, next.err)
	}
	// A pull that is complete does not stay.
	if last := b.start(func() error { pulls++; return nil }); last == next {
		t.Fatal("a complete pull stays")
	}
}

// "podman save" sends nothing until it has the full archive. The new server has the end of
// the files and the known hosts before the save starts, so that it waits for the image with the
// idle limit of the image part.
func TestAWebsiteMoveSendsTheFilesBeforeTheImage(t *testing.T) {
	from, to, fromRun, toRun := sitePair(t)
	if _, err := from.State.Reserve(&Site{ID: websiteID, UnixUser: "acme_x7k2", Website: builtWebsite(releaseID)}); err != nil {
		t.Fatal(err)
	}
	hosts := "runuser -u acme_x7k2 -- tar --extract --file=- --directory=" + filepath.Dir(to.knownHosts("acme_x7k2"))
	fromRun.Rules = append(fromRun.Rules, execx.Rule{Prefix: userPodman + "save --format oci-archive localhost/cf-build:" + releaseID, Output: "oci archive", Do: func() error {
		for range 200 {
			if toRun.Called(hosts) {
				return nil
			}
			time.Sleep(10 * time.Millisecond)
		}
		return errors.New("the new server did not get the known hosts before the save")
	}})
	if sent, ok, received := transfer(t, from, to); sent != nil || !ok || received != nil {
		t.Errorf("send: %v, receive: %v %v", sent, ok, received)
	}
}

// The migration command runs with sh in the built image, not with the ENTRYPOINT of the image.
func TestTheMigrationOfABuiltImageRunsWithNoEntrypoint(t *testing.T) {
	d, f := buildDeps(t)
	req := buildRequest()
	req.MigrationCommand = "cd /srv/app && php artisan migrate --force"
	job, err := d.Deploy(req)
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	var migrate string
	for _, c := range f.Calls {
		if strings.HasPrefix(c, buildStart) && strings.Contains(c, "php artisan migrate") {
			migrate = c
		}
	}
	if !strings.Contains(migrate, " --entrypoint= ") || !strings.Contains(migrate, "--workdir=/app/releases/"+releaseID+" ") || !strings.Contains(migrate, " localhost/cf-build:"+releaseID+" sh -c set -e") {
		t.Errorf("migrate = %s", migrate)
	}
}
