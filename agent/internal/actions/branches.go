package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"path/filepath"
	"strings"
	"sync"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// Branch checks for the deploys on a schedule (FR-1004).
//
// The panel asks for the last commit of the branch of each Git source. The agent runs
// "git ls-remote" in a build container of each website, with the deploy key and the list of
// known hosts of the website, as for the step "Get the code" of a deploy. The host runs no
// Git. The panel compares the commit with the commit of the last release, and starts a
// deploy when they are different.

const (
	// MaxBranchChecks is the largest number of checks in one request.
	MaxBranchChecks = 20
	// branchCheckParallel is the number of checks that run at the same time.
	branchCheckParallel = 4
	// branchCheckLimit is the time limit of one check.
	branchCheckLimit = 45 * time.Second
	// builderPullLimit is the time limit of a pull of the builder image for the branch checks.
	// The shared image store does one pull at a time, and a job that needs a different image
	// waits for this pull. The limit is less than the time limit of a job (30 minutes), so that
	// such a job can still pull its image. A slow pull must be complete before the limit: the
	// next pull starts again from zero.
	builderPullLimit = 25 * time.Minute
)

var (
	// builderWait is the longest time that the checks of a request wait for the builder image.
	// The panel waits for the answer to all the checks, so a slow pull must not stop the other
	// checks.
	builderWait = 30 * time.Second
	// builderRetry is the time after a pull that failed before the checks start a new pull. Until
	// then, the checks give the error of the pull that failed.
	builderRetry = 5 * time.Minute
)

// lsRemoteScript writes the commit of a branch. "$1" is the branch and "$2" is the repository.
const lsRemoteScript = `set -e
git ls-remote --heads -- "$2" "refs/heads/$1"`

// CheckBranches gives the last commit of the branch of each check, in the order of the
// checks. A check that fails has an error and no commit. The other checks continue.
func (d *Deps) CheckBranches(ctx context.Context, req *agentv1.CheckBranchesRequest) (*agentv1.BranchHeads, error) {
	checks := req.GetChecks()
	if len(checks) > MaxBranchChecks {
		return nil, fmt.Errorf("a request can have %d branch checks", MaxBranchChecks)
	}
	heads := make([]*agentv1.BranchHead, len(checks))
	// The checks of one website use the same directory for the key, so they run one after
	// the other. The checks of different websites run at the same time.
	var order []string
	byWebsite := map[string][]int{}
	for i, c := range checks {
		heads[i] = &agentv1.BranchHead{WebsiteId: c.GetWebsiteId()}
		if _, seen := byWebsite[c.GetWebsiteId()]; !seen {
			order = append(order, c.GetWebsiteId())
		}
		byWebsite[c.GetWebsiteId()] = append(byWebsite[c.GetWebsiteId()], i)
	}
	// Git runs in the builder image for a website of the runtime "custom" (imagebuilds.go). The
	// request gets the image once, and only when a check needs it.
	builder := sync.OnceValue(func() error { return d.waitBuilder(ctx) })
	slots := make(chan struct{}, branchCheckParallel)
	var wg sync.WaitGroup
	for _, website := range order {
		wg.Add(1)
		go func() {
			defer wg.Done()
			slots <- struct{}{}
			defer func() { <-slots }()
			for _, i := range byWebsite[website] {
				commit, err := d.checkBranch(ctx, checks[i], builder)
				if err != nil {
					heads[i].Error = sitelogs.Clean(err.Error())
					continue
				}
				heads[i].Commit = commit
			}
		}()
	}
	wg.Wait()
	return &agentv1.BranchHeads{Heads: heads}, nil
}

// checkBranch gives the last commit of the branch of one check. builder gets the builder image.
func (d *Deps) checkBranch(ctx context.Context, c *agentv1.BranchCheck, builder func() error) (string, error) {
	if err := errors.Join(validate.ID(c.GetWebsiteId()), validate.GitRepository(c.GetRepository()), validate.GitBranch(c.GetBranch()), checkDeployKey(c.GetDeployKey())); err != nil {
		return "", err
	}
	site, err := d.State.Get(c.GetWebsiteId())
	if err != nil {
		return "", err
	}
	if site == nil || site.Website == nil {
		return "", errors.New("the agent does not know this website")
	}
	// The build container uses the image and the limits that the website has on the server.
	w := site.Website
	user := w.GetUnixUser()
	if user != site.UnixUser {
		return "", errors.New("the Unix user of the website is not correct")
	}
	// The pull of the builder after an upgrade of the agent is not a part of the time limit of
	// the check.
	image, err := d.gitImage(w, builder)
	if err != nil {
		return "", err
	}
	ctx, cancel := context.WithTimeout(ctx, branchCheckLimit+15*time.Second)
	defer cancel()
	options := []string{"--env=GIT_TERMINAL_PROMPT=0"}
	if key := c.GetDeployKey(); key != "" {
		// A separate directory from the files of a deploy: a deploy removes its directory
		// when it ends, also while a check runs.
		dir := filepath.Join(d.Host.Home(user), ".cf-check")
		file, err := d.writeUserFile(ctx, user, dir, "deploy.key", strings.TrimRight(key, "\n")+"\n")
		defer func() {
			if _, err := d.asUser(context.WithoutCancel(ctx), user, "", "rm", "-rf", "--", dir); err != nil {
				slog.Warn("remove the files of a branch check", "website", w.GetId(), "err", err)
			}
		}()
		if err != nil {
			return "", err
		}
		ssh, err := d.sshOptions(ctx, user, file, false)
		if err != nil {
			return "", err
		}
		options = append(options, ssh...)
	}
	out, err := d.buildWith(ctx, branchCheckLimit, image, w, "/tmp", options, lsRemoteScript, c.GetBranch(), c.GetRepository())
	if err != nil {
		if keyErr := hostKeyError(err); keyErr != nil {
			return "", errors.New(strings.Replace(keyErr.Error(), "start the deploy again", "start a deploy", 1))
		}
		return "", commandError("the agent cannot read the branch", err)
	}
	for _, line := range strings.Split(out, "\n") {
		fields := strings.Fields(line)
		if len(fields) == 2 && fields[1] == "refs/heads/"+c.GetBranch() && commitID.MatchString(fields[0]) {
			return fields[0], nil
		}
	}
	return "", fmt.Errorf("the branch %s is not in the repository", c.GetBranch())
}

// waitBuilder gets the builder image for the branch checks of a request. It waits builderWait
// at most. The pull goes on after the request ends, so that a slow pull after an upgrade of the
// agent is complete at a later check.
func (d *Deps) waitBuilder(ctx context.Context) error {
	run := d.builderRuns.start(func() error {
		pull, cancel := context.WithTimeout(context.WithoutCancel(ctx), builderPullLimit)
		defer cancel()
		return d.prepareBuilder(pull)
	})
	wait := time.NewTimer(builderWait)
	defer wait.Stop()
	select {
	case <-run.done:
		return run.err
	case <-wait.C:
		return errors.New("the server is getting the builder image. A later check tries again")
	case <-ctx.Done():
		return ctx.Err()
	}
}

// builderRuns is the pull of the builder image for the branch checks. One pull runs at a time:
// a later request waits for the pull that runs, and does not start a new pull. A pull that
// failed stays for builderRetry, so that the checks do not start a new pull each minute.
type builderRuns struct {
	mu  sync.Mutex
	run *builderRun
}

// builderRun is one pull. err is set when done closes.
type builderRun struct {
	done chan struct{}
	err  error
}

// start starts a pull when no pull runs, and gives the pull that runs, or the pull that failed
// less than builderRetry ago.
func (b *builderRuns) start(pull func() error) *builderRun {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.run != nil {
		return b.run
	}
	r := &builderRun{done: make(chan struct{})}
	b.run = r
	go func() {
		defer close(r.done)
		forget := func() {
			b.mu.Lock()
			defer b.mu.Unlock()
			if b.run == r {
				b.run = nil
			}
		}
		if r.err = pull(); r.err != nil {
			time.AfterFunc(builderRetry, forget)
			return
		}
		forget()
	}()
	return r
}
