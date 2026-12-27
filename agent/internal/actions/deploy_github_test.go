package actions

import (
	"errors"
	"fmt"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

const (
	// testGitToken is an installation token of a GitHub App, in the format of GitHub.
	testGitToken = "ghs_16C7e42F292c6912E7710c838347Ae178B4a"
	// testGitAuth is the base64 of "x-access-token:" and testGitToken.
	testGitAuth = "eC1hY2Nlc3MtdG9rZW46Z2hzXzE2QzdlNDJGMjkyYzY5MTJFNzcxMGM4MzgzNDdBZTE3OEI0YQ=="
	// testCommit is the output of the step "Get the code".
	testCommit = "cf-commit:4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d fix: the checkout page\n"
)

// githubDeployRequest is a deploy from a GitHub repository with a token of the GitHub App.
func githubDeployRequest() *agentv1.DeployRequest {
	req := deployRequest()
	req.Repository = "https://github.com/acme/shop.git"
	req.DeployKey = ""
	req.GitToken = testGitToken
	return req
}

// fetchCall gives the command of the build container that gets the code.
func fetchCall(t *testing.T, f *execx.Fake) string {
	t.Helper()
	for _, c := range f.Calls {
		if strings.HasPrefix(c, buildStart) && strings.Contains(c, fetchScript) {
			return c
		}
	}
	t.Fatalf("no command gets the code: %v", f.Calls)
	return ""
}

// fetchOptions gives the options of the command that gets the code: the options after the
// working directory and the addresses of the database servers, and before the image.
func fetchOptions(t *testing.T, f *execx.Fake) string {
	t.Helper()
	fetch := fetchCall(t, f)
	_, rest, ok := strings.Cut(fetch, " --workdir=/app/releases/"+releaseID+" ")
	options, _, ok2 := strings.Cut(rest, " "+siteImage+" sh -c "+fetchScript)
	// Remove the options of the private Git directory of the deploy. Other tests check them.
	gitDir := strings.LastIndex(options, " --volume=")
	if !ok || !ok2 || gitDir < 0 || !strings.HasSuffix(options, ".git:"+gitDirPath+":Z --env=GIT_DIR="+gitDirPath) {
		t.Fatalf("the fetch command has an unknown form:\n%s", fetch)
	}
	options = options[:gitDir]
	// Remove the options for the names of the hosts. Other tests check them.
	for {
		first, rest, _ := strings.Cut(options, " ")
		if !strings.HasPrefix(first, "--add-host=") && first != "--no-hosts" && !strings.HasSuffix(first, ":/etc/hosts:ro") {
			return options
		}
		options = rest
	}
}

// gitConfigWrite is the command that writes the Git configuration with the token.
func gitConfigWrite(home string) string {
	return asSite + "sh -c umask 077 && mkdir -p \"$1\" && cat > \"$1/$2\" sh " + home + "/.cf-deploy " + releaseID + ".gitconfig"
}

func TestDeployWithAGitTokenGivesGitAConfigFile(t *testing.T) {
	d, f, _ := withSite(t)
	home := d.Host.Home("acme_x7k2")
	f.Rules = append(f.Rules, execx.Rule{Prefix: buildStart, Output: testCommit})
	job, err := d.Deploy(githubDeployRequest())
	if err := runSteps(t, job, err); err != nil {
		t.Fatal(err)
	}

	// The configuration sends the token to github.com only. Only the website user can read
	// the file, and the token is on the standard input.
	if _, in := called(f, gitConfigWrite(home)); in != "[http \"https://github.com/\"]\n\textraHeader = AUTHORIZATION: basic "+testGitAuth+"\n" {
		t.Errorf("Git configuration = %q", in)
	}
	// The container gets the file read-only, and its environment has only the path.
	// A token replaces the deploy key: no key, no SSH command, no list of known hosts.
	if got, want := fetchOptions(t, f), "--volume="+home+"/.cf-deploy/"+releaseID+".gitconfig:/run/cf-git-config:ro,Z --env=GIT_CONFIG_GLOBAL=/run/cf-git-config --env=GIT_TERMINAL_PROMPT=0"; got != want {
		t.Errorf("fetch options = %q, want %q", got, want)
	}
	if fetch := fetchCall(t, f); !strings.HasSuffix(fetch, " sh main https://github.com/acme/shop.git") {
		t.Errorf("fetch = %s", fetch)
	}
	if f.Called(asSite + "mkdir -p -m 0700 -- " + d.knownHosts("acme_x7k2")) {
		t.Error("the fetch uses the list of known SSH hosts")
	}

	// The token is only on the standard input of the command that writes the file: not in a
	// command line, not in the environment of a command, and not in the result.
	for i, c := range f.Calls {
		for _, secret := range []string{testGitToken, testGitAuth} {
			if strings.Contains(c, secret) {
				t.Errorf("the token is in a command line: %s", c)
			}
			if strings.Contains(strings.Join(f.Envs[i], "\n"), secret) {
				t.Errorf("the token is in the environment of: %s", c)
			}
			if strings.Contains(f.Inputs[i], secret) && c != gitConfigWrite(home) {
				t.Errorf("the token is on the standard input of: %s", c)
			}
		}
	}
	if r := fmt.Sprint(job.Result()); strings.Contains(r, testGitToken) || strings.Contains(r, testGitAuth) {
		t.Errorf("the result has the token: %s", r)
	}
}

func TestDeployRemovesTheGitConfigAfterTheFetch(t *testing.T) {
	d, f, _ := withSite(t)
	home := d.Host.Home("acme_x7k2")
	file := home + "/.cf-deploy/" + releaseID + ".gitconfig"
	f.Rules = append(f.Rules, execx.Rule{Prefix: buildStart, Output: testCommit})
	req := githubDeployRequest()
	req.MigrationCommand = "php artisan migrate --force"
	job, err := d.Deploy(req)
	if err := runSteps(t, job, err); err != nil {
		t.Fatal(err)
	}

	fetch, remove, build := -1, -1, -1
	for i, c := range f.Calls {
		switch {
		case strings.HasPrefix(c, buildStart) && strings.Contains(c, fetchScript):
			fetch = i
		case c == asSite+"rm -f -- "+file:
			remove = i
		case strings.HasPrefix(c, buildStart) && build < 0:
			build = i
		}
	}
	if fetch < 0 || remove < fetch || build < remove {
		t.Fatalf("fetch %d, remove %d, build %d: the file must go after the fetch and before the build:\n%s", fetch, remove, build, strings.Join(f.Calls, "\n"))
	}
	// The build commands and the migration command get no token.
	builds := buildCalls(f)
	if len(builds) != 2 {
		t.Fatalf("builds = %q", builds)
	}
	for _, b := range builds {
		if strings.Contains(b, gitConfigPath) || strings.Contains(b, "GIT_CONFIG_GLOBAL") || strings.Contains(b, ".gitconfig") {
			t.Errorf("a build container gets the Git configuration:\n%s", b)
		}
	}
	if _, in := called(f, asSite+"sh -c umask 077 && mkdir -p \"$1\" && cat > \"$1/$2\" sh "+home+"/.cf-deploy "+releaseID+".env"); in == "" || strings.Contains(in, testGitToken) || strings.Contains(in, testGitAuth) {
		t.Errorf("env file = %q", in)
	}
	// The cleanup of the deploy still removes all the files of the deploy.
	if !f.Called(asSite + "rm -rf -- " + home + "/.cf-deploy") {
		t.Error("the agent did not remove the files of the deploy")
	}
}

func TestDeployRemovesTheGitConfigWhenTheFetchFails(t *testing.T) {
	d, f, _ := withSite(t)
	home := d.Host.Home("acme_x7k2")
	f.Rules = append(f.Rules, execx.Rule{Prefix: buildStart, Err: errors.New("runuser -u acme_x7k2 -- env …: exit status 128: remote: Repository not found.")})
	job, err := d.Deploy(githubDeployRequest())
	err = runSteps(t, job, err)
	if err == nil || err.Error() != "the agent cannot get the code: exit status 128: remote: Repository not found." {
		t.Fatalf("err = %v", err)
	}
	if !f.Called(asSite+"rm -f -- "+home+"/.cf-deploy/"+releaseID+".gitconfig") || !f.Called(asSite+"rm -rf -- "+home+"/.cf-deploy") {
		t.Errorf("the agent did not remove the Git configuration:\n%s", strings.Join(f.Calls, "\n"))
	}
	if builds := buildCalls(f); len(builds) != 0 {
		t.Errorf("builds = %q", builds)
	}
}

func TestDeployRefusesABadGitToken(t *testing.T) {
	d, f, _ := withSite(t)
	key := "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----\n"
	for name, tc := range map[string]struct {
		change func(r *agentv1.DeployRequest)
		err    string
	}{
		"SSH repository":        {func(r *agentv1.DeployRequest) { r.Repository = "git@github.com:acme/shop.git" }, "a Git token is only for an HTTPS repository on github.com"},
		"SSH address":           {func(r *agentv1.DeployRequest) { r.Repository = "ssh://git@github.com/acme/shop.git" }, "a Git token is only for an HTTPS repository on github.com"},
		"different host":        {func(r *agentv1.DeployRequest) { r.Repository = "https://gitlab.com/acme/shop.git" }, "a Git token is only for an HTTPS repository on github.com"},
		"host after github":     {func(r *agentv1.DeployRequest) { r.Repository = "https://github.com.example.net/acme/shop.git" }, "a Git token is only for an HTTPS repository on github.com"},
		"port":                  {func(r *agentv1.DeployRequest) { r.Repository = "https://github.com:8443/acme/shop.git" }, "a Git token is only for an HTTPS repository on github.com"},
		"deploy key":            {func(r *agentv1.DeployRequest) { r.DeployKey = key }, "a deploy has a deploy key or a Git token, not both"},
		"line break":            {func(r *agentv1.DeployRequest) { r.GitToken = testGitToken + "\n\textraHeader = X-Other: y" }, "the Git token is not a token of a GitHub App"},
		"line break at the end": {func(r *agentv1.DeployRequest) { r.GitToken = testGitToken + "\n" }, "the Git token is not a token of a GitHub App"},
		"space":                 {func(r *agentv1.DeployRequest) { r.GitToken = "ghs_16C7e42F292c6912 E7710c838347Ae178B4a" }, "the Git token is not a token of a GitHub App"},
		"quote":                 {func(r *agentv1.DeployRequest) { r.GitToken = testGitToken + `"` }, "the Git token is not a token of a GitHub App"},
		"personal token":        {func(r *agentv1.DeployRequest) { r.GitToken = "ghp_16C7e42F292c6912E7710c838347Ae178B4a" }, "the Git token is not a token of a GitHub App"},
		"user token":            {func(r *agentv1.DeployRequest) { r.GitToken = "ghu_16C7e42F292c6912E7710c838347Ae178B4a" }, "the Git token is not a token of a GitHub App"},
		"too short":             {func(r *agentv1.DeployRequest) { r.GitToken = "ghs_" + strings.Repeat("a", 19) }, "the Git token is not a token of a GitHub App"},
		"too long":              {func(r *agentv1.DeployRequest) { r.GitToken = "ghs_" + strings.Repeat("a", 252) }, "the Git token is not a token of a GitHub App"},
	} {
		req := githubDeployRequest()
		tc.change(req)
		_, err := d.Deploy(req)
		if err == nil || err.Error() != tc.err {
			t.Errorf("%s: err = %v, want %q", name, err, tc.err)
		}
		// The error goes to the panel and to the owner of the website: it never has the token.
		if err != nil && (strings.Contains(err.Error(), "16C7e42F") || strings.Contains(err.Error(), "aaaa")) {
			t.Errorf("%s: the error has the token: %v", name, err)
		}
	}
	if len(f.Calls) != 0 {
		t.Errorf("the agent ran commands for a refused deploy: %v", f.Calls)
	}

	// The shortest and the longest token of the pattern.
	for _, token := range []string{"ghs_" + strings.Repeat("a", 20), "ghs_" + strings.Repeat("Z_9", 83) + "aa"} {
		req := githubDeployRequest()
		req.GitToken = token
		if _, err := d.Deploy(req); err != nil {
			t.Errorf("a token of %d characters: %v", len(token), err)
		}
	}
}

func TestDeployWithNoTokenDoesNotChange(t *testing.T) {
	for name, tc := range map[string]struct {
		request func() *agentv1.DeployRequest
		options func(home string) string
	}{
		"SSH with a deploy key": {deployRequest, func(home string) string {
			return "--volume=" + home + "/.cf-deploy/" + releaseID + ".key:/run/cf-deploy-key:ro,Z --volume=" + home + "/.cf-ssh:/run/cf-ssh:Z --env=GIT_SSH_COMMAND=" + gitSSH + " --env=GIT_TERMINAL_PROMPT=0"
		}},
		"public HTTPS": {func() *agentv1.DeployRequest {
			req := githubDeployRequest()
			req.GitToken = ""
			return req
		}, func(string) string { return "--env=GIT_TERMINAL_PROMPT=0" }},
	} {
		t.Run(name, func(t *testing.T) {
			d, f, _ := withSite(t)
			home := d.Host.Home("acme_x7k2")
			f.Rules = append(f.Rules, execx.Rule{Prefix: buildStart, Output: testCommit})
			req := tc.request()
			job, err := d.Deploy(req)
			if err := runSteps(t, job, err); err != nil {
				t.Fatal(err)
			}
			if got, want := fetchOptions(t, f), tc.options(home); got != want {
				t.Errorf("fetch options = %q, want %q", got, want)
			}
			if fetch := fetchCall(t, f); !strings.HasSuffix(fetch, " sh main "+req.GetRepository()) {
				t.Errorf("fetch = %s", fetch)
			}
			for _, c := range f.Calls {
				if strings.Contains(c, ".gitconfig") || strings.Contains(c, gitConfigPath) || strings.Contains(c, "GIT_CONFIG_GLOBAL") ||
					(strings.HasPrefix(c, asSite+"rm -f -- ") && !strings.HasSuffix(c, ".key")) {
					t.Errorf("a deploy with no token has a Git configuration: %s", c)
				}
			}
			if r := job.Result(); r["commit"] != "4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d4f9a1c2d" || r["message"] != "fix: the checkout page" {
				t.Errorf("result = %v", r)
			}
		})
	}
}
