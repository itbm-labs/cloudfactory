package actions

import (
	"context"
	"encoding/base64"
	"errors"
	"log/slog"
	"regexp"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// Deploys from GitHub with a token of the GitHub App of the panel.
//
// For a Git source with a GitHub App, the panel adds a short-lived installation token to the
// deploy (DeployRequest.git_token) in place of a deploy key. The token can only read the one
// repository, for at most one hour. Only the step "Get the code" gets the token: in a Git
// configuration file that only the website user can read, mounted read-only in the build
// container. The token is not in the address of the repository, in the process list or in
// the environment of a container. The agent removes the file after the fetch, so the build
// commands and the migration command never get the token.

// gitConfigPath is the place of the Git configuration with the token in the build container
// of the step "Get the code".
const gitConfigPath = "/run/cf-git-config"

// gitTokenRepository is the start of the address of each repository that can have a token.
const gitTokenRepository = "https://github.com/"

// gitToken is a short-lived installation token of a GitHub App (api: GitHubApp::TOKEN). The
// pattern also refuses a line break, a space and a quote, so the token cannot add a line or a
// value to the Git configuration.
var gitToken = regexp.MustCompile(`^ghs_[A-Za-z0-9_]{20,251}$`)

// checkGitToken accepts no token, or a token of a GitHub App for an HTTPS repository on
// github.com with no deploy key. An error never has the token.
func checkGitToken(req *agentv1.DeployRequest) error {
	token := req.GetGitToken()
	switch {
	case token == "":
		return nil
	case !gitToken.MatchString(token):
		return errors.New("the Git token is not a token of a GitHub App")
	case !strings.HasPrefix(req.GetRepository(), gitTokenRepository):
		return errors.New("a Git token is only for an HTTPS repository on github.com")
	case req.GetDeployKey() != "":
		return errors.New("a deploy has a deploy key or a Git token, not both")
	}
	return nil
}

// gitTokenConfig is the Git configuration that sends the token to github.com only, as GitHub
// Actions does. curl does not send the header to a different host after a redirect.
func gitTokenConfig(token string) string {
	auth := base64.StdEncoding.EncodeToString([]byte("x-access-token:" + token))
	return "[http \"" + gitTokenRepository + "\"]\n\textraHeader = AUTHORIZATION: basic " + auth + "\n"
}

// gitTokenOptions writes the Git configuration with the token of a deploy, and gives the
// options of the build container of the step "Get the code" and a function that removes the
// file. The content goes on the standard input (writeDeployFile), so the token is not in the
// process list. The environment of the container has only the path of the file.
func (d *Deps) gitTokenOptions(ctx context.Context, w *agentv1.Website, releaseID, token string) ([]string, func(), error) {
	user := w.GetUnixUser()
	file, err := d.writeDeployFile(ctx, user, releaseID+".gitconfig", gitTokenConfig(token))
	if err != nil {
		return nil, nil, err
	}
	remove := func() {
		// If this fails, the cleanup of the deploy removes the directory of the file.
		if _, err := d.asUser(context.WithoutCancel(ctx), user, "", "rm", "-f", "--", file); err != nil {
			slog.Warn("remove the Git configuration of the deploy", "website", w.GetId(), "err", err)
		}
	}
	// GIT_CONFIG_GLOBAL needs Git 2.32 or later.
	return []string{"--volume=" + file + ":" + gitConfigPath + ":ro,Z", "--env=GIT_CONFIG_GLOBAL=" + gitConfigPath}, remove, nil
}
