package actions

import (
	"context"
	_ "embed"
	"encoding/json"
	"errors"
	"fmt"
	"path"
	"path/filepath"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The tools of a WordPress site (docs/wordpress.md): the plugins, the themes, the users, the
// one-time sign-in links and the settings in wp-config.php. The panel makes the WP-CLI
// commands, and ConfigureWordPress runs them in the container of the website as the website
// user, as RunWpCli does. Thus a command has only the rights of the code of the website. A
// value that must not be in the arguments, for example a new password, goes on stdin.

const (
	// wpStdinMax is the largest standard input of one command.
	wpStdinMax = 64 << 10
	// wpUsersMax is the largest number of users in the result of a check.
	wpUsersMax = 500
	// wpToolOutputMax is the size of the end of the output of the commands that the agent keeps.
	wpToolOutputMax = 16000
	// signInPluginName is the file of the must-use plugin of the sign-in links.
	signInPluginName = "cloudfactory-sign-in.php"
	// signInOption is the option of the sign-in link that the plugin reads.
	signInOption = "cloudfactory_sign_in"
)

// signInPlugin is the must-use plugin of the one-time sign-in links. The plugin accepts the
// token of the option cloudfactory_sign_in one time, before its end time.
//
//go:embed wpmu/cloudfactory-sign-in.php
var signInPlugin string

// signInPluginMark is a line of the header of the must-use plugin. The agent replaces only a
// file with this line, so that it does not remove a different plugin with the same name.
const signInPluginMark = "Plugin Name: Cloudfactory sign-in links"

// writeSignInPlugin writes the must-use plugin from stdin, as the user of the website, in the
// directory of the must-use plugins ($1). It makes that directory when its parent exists. It
// does not change a symbolic link or a different file with the name of the plugin.
const writeSignInPlugin = `m="$1"
[ -d "${m%/*}" ] && [ ! -L "${m%/*}" ] || exit 3
[ -e "$m" ] || mkdir "$m" || exit 1
[ -d "$m" ] && [ ! -L "$m" ] || exit 4
f="$m/` + signInPluginName + `"
[ -L "$f" ] && exit 4
[ ! -e "$f" ] || { [ -f "$f" ] && grep -qF '` + signInPluginMark + `' "$f"; } || exit 5
cat >"$f.tmp" && mv -f "$f.tmp" "$f"`

// wpUser is one user of a WordPress site in the result of a check.
type wpUser struct {
	ID          int64    `json:"id"`
	Login       string   `json:"login"`
	Email       string   `json:"email"`
	DisplayName string   `json:"displayName"`
	Roles       []string `json:"roles"`
}

// wpUsers reads the first users of a site, in the order of their IDs. It gives nil when
// WP-CLI cannot give the list.
func (d *Deps) wpUsers(ctx context.Context, site *Site) []wpUser {
	out, err := d.wp(ctx, site, "", append([]string{"user", "list", "--number=" + strconv.Itoa(wpUsersMax), "--orderby=ID", "--order=ASC",
		"--fields=ID,user_login,user_email,display_name,roles", "--format=json"}, wpMaintenance...)...)
	if err != nil {
		return nil
	}
	var listed []struct {
		ID          json.RawMessage `json:"ID"`
		Login       string          `json:"user_login"`
		Email       string          `json:"user_email"`
		DisplayName string          `json:"display_name"`
		Roles       string          `json:"roles"`
	}
	if json.Unmarshal([]byte(jsonPart(out)), &listed) != nil {
		return nil
	}
	if len(listed) > wpUsersMax {
		listed = listed[:wpUsersMax]
	}
	users := make([]wpUser, 0, len(listed))
	for _, l := range listed {
		// WP-CLI writes the ID as a number or as a text.
		id, err := strconv.ParseInt(strings.Trim(string(l.ID), `"`), 10, 64)
		if err != nil || id < 1 {
			continue
		}
		var roles []string
		for _, r := range strings.Split(l.Roles, ",") {
			if r = wpText(r, 60); r != "" && len(roles) < 10 {
				roles = append(roles, r)
			}
		}
		users = append(users, wpUser{ID: id, Login: wpText(l.Login, 60), Email: wpText(l.Email, 100), DisplayName: wpText(l.DisplayName, 250), Roles: roles})
	}
	return users
}

// wpDebug reads WP_DEBUG in wp-config.php. A site with no WP_DEBUG has no debug mode. It
// gives nil when WP-CLI cannot read the value, or for a value that is not true or false.
func (d *Deps) wpDebug(ctx context.Context, site *Site) *bool {
	off := false
	out, err := d.wp(ctx, site, "", "config", "get", "WP_DEBUG", "--format=json")
	if err != nil {
		// WP-CLI: "The constant or variable 'WP_DEBUG' is not defined in the 'wp-config.php' file."
		if ctx.Err() == nil && strings.Contains(err.Error(), "is not defined in the") {
			return &off
		}
		return nil
	}
	switch strings.TrimSpace(out) {
	case "true", "1":
		on := true
		return &on
	case "false", "0", `""`, "null":
		return &off
	}
	return nil
}

// checkWpCliStep checks one command of a change of a WordPress site.
func checkWpCliStep(s *agentv1.WpCliStep) error {
	if err := checkWpCli(s.GetArgs()); err != nil {
		return err
	}
	if len(s.GetStdin()) > wpStdinMax {
		return fmt.Errorf("the standard input of a WP-CLI command can have %d bytes", wpStdinMax)
	}
	if !utf8.ValidString(s.GetStdin()) || strings.ContainsRune(s.GetStdin(), 0) {
		return errors.New("the standard input of a WP-CLI command must be UTF-8 text")
	}
	return nil
}

// checkSignIn checks a sign-in link of a request.
func checkSignIn(s *agentv1.WordPressSignIn) error {
	var errs []error
	if len(s.GetTokenHash()) != 64 || strings.Trim(s.GetTokenHash(), "0123456789abcdef") != "" {
		errs = append(errs, errors.New("the hash of the token of a sign-in link must have 64 hexadecimal digits"))
	}
	switch {
	case s.GetUserId() < 0, s.GetUserId() > 0 && s.GetUserLogin() != "", s.GetUserId() == 0 && s.GetUserLogin() == "":
		errs = append(errs, errors.New("a sign-in link needs a user ID or a user name"))
	case s.GetUserLogin() != "":
		errs = append(errs, validate.WordpressUser(s.GetUserLogin()))
	}
	if s.GetSeconds() < 60 || s.GetSeconds() > 900 {
		errs = append(errs, errors.New("a sign-in link works for 60 to 900 seconds"))
	}
	return errors.Join(errs...)
}

// themeName reports whether name is the stylesheet of a theme: the name of its directory in
// wp-content/themes, or of a directory one level down, for example agency/client.
func themeName(name string) bool {
	parts := strings.Split(name, "/")
	if name == "" || strings.HasPrefix(name, "-") || len(parts) > 2 || strings.ContainsAny(name, "\\\r\n") {
		return false
	}
	for _, p := range parts {
		if p == "" || p == "." || p == ".." {
			return false
		}
	}
	return checkWpCli([]string{"theme", "activate", name}) == nil
}

// checkConfigureWordPress checks a request to change a WordPress site.
func checkConfigureWordPress(req *agentv1.ConfigureWordPressRequest) error {
	errs := []error{validate.ID(req.GetWebsiteId())}
	if n := len(req.GetSteps()); (n == 0 && req.GetSignIn() == nil) || n > validate.MaxWordpressSteps {
		errs = append(errs, fmt.Errorf("a change of a WordPress site has 1 to %d WP-CLI commands", validate.MaxWordpressSteps))
	}
	if req.GetSignIn() != nil {
		errs = append(errs, checkSignIn(req.GetSignIn()))
	}
	if len(req.GetUndo()) > validate.MaxWordpressSteps {
		errs = append(errs, fmt.Errorf("the undo of a change can have %d WP-CLI commands", validate.MaxWordpressSteps))
	}
	if (len(req.GetUndo()) > 0 || req.GetActivatesTheme() != "") && !req.GetCheckLoads() {
		errs = append(errs, errors.New("a change with undo commands needs the check that WordPress loads"))
	}
	if t := req.GetActivatesTheme(); t != "" && !themeName(t) {
		errs = append(errs, errors.New("the theme of the change is not the name of a theme directory"))
	}
	for _, s := range append(append([]*agentv1.WpCliStep{}, req.GetSteps()...), req.GetUndo()...) {
		errs = append(errs, checkWpCliStep(s))
	}
	return errors.Join(errs...)
}

// muPluginDir gives the directory of the must-use plugins of a site in the container. The
// default is wp-content/mu-plugins in the document root. wp-config.php can set a different
// directory in WPMU_PLUGIN_DIR, and the agent then uses that directory. The directory must be
// in /app, the files of the website.
func (d *Deps) muPluginDir(ctx context.Context, site *Site) (string, error) {
	dir := path.Join(documentRoot(site.Website), "wp-content", "mu-plugins")
	out, err := d.wp(ctx, site, "", append([]string{"eval", `echo "cf-mu-plugins:", WPMU_PLUGIN_DIR, "\n";`}, wpMaintenance...)...)
	if i := strings.Index(out, "cf-mu-plugins:"); err == nil && i >= 0 {
		dir = path.Clean(strings.TrimSpace(strings.SplitN(out[i+len("cf-mu-plugins:"):], "\n", 2)[0]))
	}
	if !strings.HasPrefix(dir, "/app/") {
		return "", fmt.Errorf("WordPress loads the must-use plugins from %s, which is not in /app, so the agent cannot add the plugin of the sign-in links", wpText(dir, 200))
	}
	return dir, nil
}

// writeSignInPluginFile writes the must-use plugin of the sign-in links in a site.
func (d *Deps) writeSignInPluginFile(ctx context.Context, site *Site) error {
	dir, err := d.muPluginDir(ctx, site)
	if err != nil {
		return err
	}
	_, err = d.asUser(ctx, site.UnixUser, signInPlugin, "sh", "-c", writeSignInPlugin, "sh", filepath.Join(d.Host.AppDir(site.UnixUser), strings.TrimPrefix(dir, "/app")))
	switch {
	case err == nil:
		return nil
	case strings.Contains(err.Error(), "exit status 3"):
		return fmt.Errorf("the site has no directory %s, so the agent cannot add the plugin of the sign-in links", path.Dir(dir))
	case strings.Contains(err.Error(), "exit status 4"):
		return fmt.Errorf("%s or the plugin of the sign-in links in it is a symbolic link, so the agent does not change it", dir)
	case strings.Contains(err.Error(), "exit status 5"):
		return fmt.Errorf("%s/%s is a different file, so the agent does not replace it. Rename or remove that file, and try again", dir, signInPluginName)
	}
	return commandError("write the plugin of the sign-in links", err)
}

// writeSignIn adds a sign-in link to a site: the must-use plugin, then the hash of the token,
// the user and the end time in the option cloudfactory_sign_in. The time starts now, so a job
// that waited for a different job still gives a link for the full time.
func (d *Deps) writeSignIn(ctx context.Context, site *Site, s *agentv1.WordPressSignIn) error {
	if err := d.writeSignInPluginFile(ctx, site); err != nil {
		return err
	}
	var user any = s.GetUserId()
	if s.GetUserId() == 0 {
		user = s.GetUserLogin()
	}
	value, err := json.Marshal(map[string]any{"hash": s.GetTokenHash(), "user": user, "expires": time.Now().Unix() + int64(s.GetSeconds())})
	if err != nil {
		return err
	}
	_, err = d.wp(ctx, site, string(value), append([]string{"option", "update", signInOption, "--format=json", "--autoload=no"}, wpMaintenance...)...)
	return err
}

// wpToolOutput keeps the output of the commands of a change, with the command before each
// output. It has no values of the arguments: only the WP-CLI command.
type wpToolOutput struct{ b strings.Builder }

func (o *wpToolOutput) add(args []string, out string, err error) {
	fmt.Fprintf(&o.b, "$ wp %s\n", wpCommandName(args))
	if text := strings.TrimSpace(sitelogs.Clean(out)); text != "" {
		o.b.WriteString(text + "\n")
	}
	if err != nil {
		o.b.WriteString("Error: " + err.Error() + "\n")
	}
}

func (o *wpToolOutput) String() string { return lastLines(o.b.String(), wpToolOutputMax) }

// ConfigureWordPress runs the WP-CLI commands of a change of a WordPress site, then reads the
// inventory of the site again. A command that is not optional stops the change. With
// check_loads, the agent then checks that WordPress loads with its plugins and its theme, and
// runs the undo commands when it does not. The panel also gets the result of a failed change:
// the output of the commands, and the inventory that the agent reads after the failure.
func (d *Deps) ConfigureWordPress(req *agentv1.ConfigureWordPressRequest) (jobs.Job, error) {
	if err := checkConfigureWordPress(req); err != nil {
		return jobs.Job{}, err
	}
	var (
		inv    *wpInventory
		output wpToolOutput
		failed []map[string]any
	)
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Long: true, Steps: []jobs.Step{
		{Name: "Change WordPress", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			// A step that runs again after a restart runs all commands again.
			output, failed = wpToolOutput{}, nil
			if req.GetSignIn() != nil {
				if err := d.writeSignIn(ctx, site, req.GetSignIn()); err != nil {
					return err
				}
			}
			// The theme that was active before the change. A job that runs again after the
			// activation reads the new theme, so that value is not the previous theme.
			theme, themeUnknown := "", false
			if t := req.GetActivatesTheme(); t != "" {
				out, err := d.wp(ctx, site, "", append([]string{"option", "get", "stylesheet"}, wpMaintenance...)...)
				theme = strings.TrimSpace(out)
				if err != nil || theme == t || !themeName(theme) {
					theme, themeUnknown = "", true
				}
			}
			var stepErr error
			for _, s := range req.GetSteps() {
				out, err := d.wp(ctx, site, s.GetStdin(), s.GetArgs()...)
				output.add(s.GetArgs(), out, err)
				if err == nil {
					continue
				}
				if !s.GetOptional() {
					stepErr = err
					break
				}
				failed = append(failed, map[string]any{"command": "wp " + wpCommandName(s.GetArgs()), "subject": wpSubject(s.GetArgs()), "error": err.Error()})
			}
			if !req.GetCheckLoads() || ctx.Err() != nil {
				return stepErr
			}
			// A command can fail after it changed the site, for example an activation with
			// output. Thus the check runs also after a failed command.
			loadErr := d.wpLoads(ctx, site)
			if loadErr == nil {
				return stepErr
			}
			if stepErr != nil {
				loadErr = fmt.Errorf("%w; %w", stepErr, loadErr)
			}
			undo := req.GetUndo()
			if theme != "" {
				undo = append(append([]*agentv1.WpCliStep{}, undo...), &agentv1.WpCliStep{Args: append([]string{"theme", "activate", theme}, wpMaintenance...)})
			}
			var undoErrs []error
			for _, s := range undo {
				out, err := d.wp(context.WithoutCancel(ctx), site, s.GetStdin(), s.GetArgs()...)
				output.add(s.GetArgs(), out, err)
				undoErrs = append(undoErrs, err)
			}
			if themeUnknown {
				undoErrs = append(undoErrs, errors.New("the theme that was active before the change is not known"))
			}
			if err := errors.Join(undoErrs...); err != nil {
				return fmt.Errorf("%w; the agent could not undo the change: %v", loadErr, err)
			}
			if len(undo) == 0 {
				return loadErr
			}
			return fmt.Errorf("%w; the agent undid the change", loadErr)
		}},
		{Name: "Check WordPress", Do: func(ctx context.Context) error {
			if req.GetNoCheck() {
				return nil
			}
			site, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			got, err := d.checkWordPress(ctx, site)
			if err != nil {
				return err
			}
			inv = &got
			return nil
		}},
	}, OnFailure: func(ctx context.Context) {
		// After a failed change, the panel gets the state of the site as it is now.
		site, err := d.wordpressSite(req.GetWebsiteId())
		if req.GetNoCheck() || inv != nil || err != nil {
			return
		}
		ctx, cancel := context.WithTimeout(ctx, 5*time.Minute)
		defer cancel()
		if got, err := d.checkWordPress(ctx, site); err == nil {
			inv = &got
		}
	}, ResultOnFailure: true, Result: func() map[string]any {
		r := map[string]any{"output": output.String(), "failed": failed}
		if failed == nil {
			r["failed"] = []map[string]any{}
		}
		if inv != nil {
			r["wordpress"] = inv.result()
		}
		return r
	}}, nil
}

// wpSubject gives the first argument after the WP-CLI command that is not an option, for
// example the plugin of "plugin install akismet --activate", or "".
func wpSubject(args []string) string {
	words := 0
	for _, a := range args {
		if strings.HasPrefix(a, "-") {
			continue
		}
		if words++; words == 3 {
			return wpText(a, 200)
		}
	}
	return ""
}
