package actions

import (
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// The tools of a WordPress site (wordpress_tools.go).

func configureRequest(steps ...*agentv1.WpCliStep) *agentv1.ConfigureWordPressRequest {
	return &agentv1.ConfigureWordPressRequest{JobId: jobID2, WebsiteId: websiteID, Steps: steps}
}

func wpStep(args ...string) *agentv1.WpCliStep { return &agentv1.WpCliStep{Args: args} }

// wpToolRules are the answers of WP-CLI for the users and the debug mode of the site.
func wpToolRules() []execx.Rule {
	return []execx.Rule{
		{Prefix: wpCmd + "user list", Output: "PHP Notice: x\n" + `[{"ID":1,"user_login":"owner","user_email":"owner@acme.example","display_name":"Owner","roles":"administrator"},{"ID":"7","user_login":"editor","user_email":"ed@acme.example","display_name":"Ed","roles":"editor,shop_manager"},{"ID":"x","user_login":"bad"}]`},
		{Prefix: wpCmd + "config get WP_DEBUG --format=json", Output: "true\n"},
	}
}

func withWordPressTools(t *testing.T) (*Deps, *execx.Fake) {
	t.Helper()
	d, f := withWordPress(t)
	f.Rules = append(wpToolRules(), f.Rules...)
	return d, f
}

func TestConfigureWordPressRunsTheCommandsAndReadsTheSiteAgain(t *testing.T) {
	d, f := withWordPressTools(t)
	req := configureRequest(
		wpStep("plugin", "install", "query-monitor", "--activate"),
		&agentv1.WpCliStep{Args: []string{"user", "update", "7", "--prompt=user_pass"}, Stdin: "Newpassword1234567890\n"},
	)
	job, err := d.ConfigureWordPress(req)
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if got := strings.Join(names, "|"); got != "Change WordPress|Check WordPress" || !job.Long {
		t.Errorf("steps = %s, long = %v", got, job.Long)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	if !f.Called(wpCmd + "plugin install query-monitor --activate") {
		t.Errorf("no install: %v", f.Calls)
	}
	// The password goes on stdin, not in the arguments.
	if call, in := called(f, wpInput+"user update 7 --prompt=user_pass"); call == "" || in != "Newpassword1234567890\n" {
		t.Errorf("call %q, stdin %q", call, in)
	}
	for _, c := range f.Calls {
		if strings.Contains(c, "Newpassword") {
			t.Fatalf("the password is in the arguments: %s", c)
		}
	}
	if f.Called(asSite + "sh -c m=\"$1\"") {
		t.Error("the agent wrote the plugin of the sign-in links with no request for it")
	}
	r := job.Result()
	if out := r["output"].(string); !strings.Contains(out, "$ wp plugin install\n") || !strings.Contains(out, "$ wp user update") || strings.Contains(out, "Newpassword") {
		t.Errorf("output = %q", out)
	}
	wp := r["wordpress"].(map[string]any)
	users := wp["users"].([]any)
	if len(users) != 2 || wp["debug"] != true {
		t.Fatalf("users = %v, debug = %v", users, wp["debug"])
	}
	ed := users[1].(map[string]any)
	if ed["id"] != float64(7) || ed["login"] != "editor" || len(ed["roles"].([]any)) != 2 {
		t.Errorf("user = %v", ed)
	}
	if call, _ := called(f, wpCmd+"user list"); !strings.Contains(call, "--number=500 --orderby=ID --order=ASC --fields=ID,user_login,user_email,display_name,roles --format=json --skip-plugins --skip-themes") {
		t.Errorf("user list = %q", call)
	}
}

// signInRequest is a request for a sign-in link with no WP-CLI commands.
func signInRequest() *agentv1.ConfigureWordPressRequest {
	req := configureRequest()
	req.SignIn = &agentv1.WordPressSignIn{TokenHash: strings.Repeat("ab", 32), UserId: 7, Seconds: 300}
	req.NoCheck = true
	return req
}

func TestConfigureWordPressWritesTheSignInLink(t *testing.T) {
	d, f := withWordPressTools(t)
	job, err := d.ConfigureWordPress(signInRequest())
	if err != nil {
		t.Fatal(err)
	}
	before := time.Now().Unix()
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	call, in := called(f, asSite+"sh -c m=\"$1\"")
	if !strings.HasSuffix(call, " sh "+d.Host.AppDir("acme_x7k2")+"/public/wp-content/mu-plugins") || !strings.Contains(in, "Plugin Name: Cloudfactory sign-in links") || !strings.Contains(in, "'cloudfactory_sign_in'") {
		t.Errorf("call %q, plugin %q", call, in)
	}
	write := callIndex(f.Calls, asSite+"sh -c m=\"$1\"")
	call, in = called(f, wpInput+"option update cloudfactory_sign_in --format=json --autoload=no --skip-plugins --skip-themes")
	option := callIndex(f.Calls, wpInput+"option update cloudfactory_sign_in")
	if write < 0 || option < write {
		t.Errorf("write %d, option %d", write, option)
	}
	// The 5 minutes start when the agent writes the link, not when the panel makes the job.
	var link struct {
		Hash    string `json:"hash"`
		User    any    `json:"user"`
		Expires int64  `json:"expires"`
	}
	if err := json.Unmarshal([]byte(in), &link); err != nil || link.Hash != strings.Repeat("ab", 32) || link.User != float64(7) || link.Expires < before+300 || link.Expires > time.Now().Unix()+300 {
		t.Errorf("option %q: %+v %v", in, link, err)
	}
	// A sign-in link does not change the inventory, and is not in the output.
	if f.Called(wpCmd+"core version") || job.Result()["wordpress"] != nil || job.Result()["output"] != "" {
		t.Errorf("the agent read the site: %v", job.Result())
	}

	// A user name when the panel does not know the ID.
	req := signInRequest()
	req.SignIn.UserId, req.SignIn.UserLogin = 0, "site-admin"
	if err := run(t)(d.ConfigureWordPress(req)); err != nil {
		t.Fatal(err)
	}
	_, in = called(f, wpInput+"option update cloudfactory_sign_in")
	if _, in2 := lastCalled(f, wpInput+"option update cloudfactory_sign_in"); !strings.Contains(in2, `"user":"site-admin"`) {
		t.Errorf("option = %q (first %q)", in2, in)
	}
}

// lastCalled gives the last call with the prefix and its stdin.
func lastCalled(f *execx.Fake, prefix string) (string, string) {
	for i := len(f.Calls) - 1; i >= 0; i-- {
		if strings.HasPrefix(f.Calls[i], prefix) {
			return f.Calls[i], f.Inputs[i]
		}
	}
	return "", ""
}

func TestConfigureWordPressNeedsWpContentForTheSignInPlugin(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: asSite + "sh -c m=\"$1\"", Err: errors.New("runuser: exit status 3")}}, f.Rules...)
	err := run(t)(d.ConfigureWordPress(signInRequest()))
	if err == nil || !strings.Contains(err.Error(), "no directory /app/public/wp-content") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(wpCmd + "option update") {
		t.Error("the agent wrote the link with no plugin")
	}
}

// WordPress can load the must-use plugins from a different directory (WPMU_PLUGIN_DIR). The
// agent writes the plugin there, but only in the files of the website.
func TestConfigureWordPressWritesTheSignInPluginToWpmuPluginDir(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + `eval echo "cf-mu-plugins:"`, Output: "cf-mu-plugins:/app/public/content/../app/mu\n"}}, f.Rules...)
	if err := run(t)(d.ConfigureWordPress(signInRequest())); err != nil {
		t.Fatal(err)
	}
	if call, _ := called(f, asSite+"sh -c m=\"$1\""); !strings.HasSuffix(call, " sh "+d.Host.AppDir("acme_x7k2")+"/public/app/mu") {
		t.Errorf("call = %q", call)
	}

	d, f = withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + `eval echo "cf-mu-plugins:"`, Output: "cf-mu-plugins:/app/../etc/mu\n"}}, f.Rules...)
	err := run(t)(d.ConfigureWordPress(signInRequest()))
	if err == nil || !strings.Contains(err.Error(), "from /etc/mu, which is not in /app") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(asSite+"sh -c m=") || f.Called(wpCmd+"option update") {
		t.Error("the agent wrote the plugin or the link outside /app")
	}
}

// The default plugins of a plan are optional: a plugin that does not install does not stop the
// others.
func TestConfigureWordPressContinuesAfterAnOptionalCommand(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin install missing-plugin", Err: errors.New("runuser: exit status 1: Warning: Couldn't find 'missing-plugin' in the WordPress.org plugin directory.")}}, f.Rules...)
	req := configureRequest(
		&agentv1.WpCliStep{Args: []string{"plugin", "install", "missing-plugin", "--activate"}, Optional: true},
		&agentv1.WpCliStep{Args: []string{"plugin", "install", "akismet", "--activate"}, Optional: true},
	)
	job, err := d.ConfigureWordPress(req)
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	if !f.Called(wpCmd + "plugin install akismet --activate") {
		t.Errorf("the second plugin did not install: %v", f.Calls)
	}
	failed := job.Result()["failed"].([]map[string]any)
	if len(failed) != 1 || failed[0]["subject"] != "missing-plugin" || failed[0]["command"] != "wp plugin install" || !strings.Contains(failed[0]["error"].(string), "Couldn't find") {
		t.Errorf("failed = %v", failed)
	}
}

func TestConfigureWordPressStopsAtACommandThatFails(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin deactivate", Err: errors.New("runuser: exit status 1: Error: The 'x' plugin could not be found.")}}, f.Rules...)
	err := run(t)(d.ConfigureWordPress(configureRequest(wpStep("plugin", "deactivate", "x"), wpStep("plugin", "uninstall", "x"))))
	if err == nil || err.Error() != "wp plugin deactivate: Error: The 'x' plugin could not be found." {
		t.Fatalf("err = %v", err)
	}
	if f.Called(wpCmd + "plugin uninstall") {
		t.Error("the change continued")
	}
}

// The panel gets the output of a failed change, and the state of the site after it.
func TestConfigureWordPressSendsTheResultOfAFailedChange(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin uninstall", Err: errors.New("runuser: exit status 1: Error: x")}}, f.Rules...)
	job, err := d.ConfigureWordPress(configureRequest(wpStep("plugin", "uninstall", "x")))
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err == nil {
		t.Fatal("the change did not fail")
	}
	r := job.Result()
	if !job.ResultOnFailure || !strings.Contains(r["output"].(string), "$ wp plugin uninstall\nError: wp plugin uninstall: Error: x") || r["wordpress"] == nil {
		t.Errorf("result = %v", r)
	}
}

// An activation can fail after WordPress made the plugin active, for example a plugin with
// output. The agent then checks that WordPress loads, and undoes the change when it does not.
func TestConfigureWordPressChecksTheSiteAfterAFailedActivation(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "plugin activate", Err: errors.New("runuser: exit status 1: Warning: Failed to activate plugin. The plugin generated 3 characters of unexpected output.")},
		{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  x")},
	}, f.Rules...)
	req := configureRequest(wpStep("plugin", "activate", "noisy"))
	req.CheckLoads = true
	req.Undo = []*agentv1.WpCliStep{wpStep("plugin", "deactivate", "noisy", "--skip-plugins", "--skip-themes")}
	err := run(t)(d.ConfigureWordPress(req))
	if err == nil || !strings.HasPrefix(err.Error(), "wp plugin activate: Warning: Failed to activate plugin") || !strings.Contains(err.Error(), "; WordPress does not load: PHP Fatal error") || !strings.HasSuffix(err.Error(), "; the agent undid the change") {
		t.Fatalf("err = %v", err)
	}
	if !f.Called(wpCmd + "plugin deactivate noisy --skip-plugins --skip-themes") {
		t.Error("no undo")
	}

	// When WordPress loads, the agent does not undo a failed command.
	d, f = withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin install", Err: errors.New("runuser: exit status 1: Error: Download failed.")}}, f.Rules...)
	req = configureRequest(wpStep("plugin", "install", "x", "--activate"))
	req.CheckLoads = true
	req.Undo = []*agentv1.WpCliStep{wpStep("plugin", "deactivate", "x", "--skip-plugins", "--skip-themes")}
	if err := run(t)(d.ConfigureWordPress(req)); err == nil || err.Error() != "wp plugin install: Error: Download failed." {
		t.Fatalf("err = %v", err)
	}
	if !f.Called(wpCmd+"eval") || f.Called(wpCmd+"plugin deactivate") {
		t.Errorf("calls = %v", f.Calls)
	}
}

// The undo of a theme activates the theme that was active just before the change, also when
// a user changed the theme in wp-admin after the last check.
func TestConfigureWordPressActivatesThePreviousTheme(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "option get stylesheet --skip-plugins --skip-themes", Output: "Divi\n"},
		{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  x")},
	}, f.Rules...)
	req := configureRequest(wpStep("theme", "activate", "broken"))
	req.CheckLoads, req.ActivatesTheme = true, "broken"
	err := run(t)(d.ConfigureWordPress(req))
	if err == nil || !strings.HasSuffix(err.Error(), "; the agent undid the change") {
		t.Fatalf("err = %v", err)
	}
	read := callIndex(f.Calls, wpCmd+"option get stylesheet")
	activate := callIndex(f.Calls, wpCmd+"theme activate broken")
	undo := callIndex(f.Calls, wpCmd+"theme activate Divi --skip-plugins --skip-themes")
	if read < 0 || activate < read || undo < activate {
		t.Errorf("read %d, activate %d, undo %d: %v", read, activate, undo, f.Calls)
	}

	// A theme in a subdirectory of wp-content/themes.
	d, f = withWordPressTools(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "option get stylesheet", Output: "agency/client\n"},
		{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  x")},
	}, f.Rules...)
	if err := run(t)(d.ConfigureWordPress(req)); err == nil || !strings.HasSuffix(err.Error(), "; the agent undid the change") || !f.Called(wpCmd+"theme activate agency/client --skip-plugins --skip-themes") {
		t.Errorf("err = %v, calls = %v", err, f.Calls)
	}

	// With no previous theme that the agent can use, the error says that the agent did not
	// undo the change. A job that runs again after the activation reads the new theme.
	for _, active := range []string{"--evil", "broken", "a/b/c", "../x"} {
		d, f = withWordPressTools(t)
		f.Rules = append([]execx.Rule{
			{Prefix: wpCmd + "option get stylesheet", Output: active + "\n"},
			{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  x")},
		}, f.Rules...)
		err := run(t)(d.ConfigureWordPress(req))
		if err == nil || !strings.HasSuffix(err.Error(), "; the agent could not undo the change: the theme that was active before the change is not known") || f.Called(wpCmd+"theme activate "+active+" --skip-plugins") {
			t.Errorf("%s: err = %v, calls = %v", active, err, f.Calls)
		}
	}
}

// A plugin that stops WordPress goes off again.
func TestConfigureWordPressUndoesAChangeWhenWordPressDoesNotLoad(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  Uncaught Error: Call to undefined function x()")}}, f.Rules...)
	req := configureRequest(wpStep("plugin", "activate", "broken"))
	req.CheckLoads = true
	req.Undo = []*agentv1.WpCliStep{wpStep("plugin", "deactivate", "broken", "--skip-plugins", "--skip-themes")}
	err := run(t)(d.ConfigureWordPress(req))
	if err == nil || !strings.HasPrefix(err.Error(), "WordPress does not load: PHP Fatal error") || !strings.HasSuffix(err.Error(), "; the agent undid the change") {
		t.Fatalf("err = %v", err)
	}
	activate := callIndex(f.Calls, wpCmd+"plugin activate broken")
	check := callIndex(f.Calls, wpCmd+"eval")
	undo := callIndex(f.Calls, wpCmd+"plugin deactivate broken --skip-plugins --skip-themes")
	if activate < 0 || check < activate || undo < check {
		t.Errorf("activate %d, check %d, undo %d", activate, check, undo)
	}
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin deactivate", Err: errors.New("runuser: exit status 1: Error: x")}}, f.Rules...)
	if err := run(t)(d.ConfigureWordPress(req)); err == nil || !strings.Contains(err.Error(), "the agent could not undo the change: wp plugin deactivate: Error: x") {
		t.Errorf("err = %v", err)
	}
}

func TestConfigureWordPressRefusesBadInput(t *testing.T) {
	d, _ := withWordPressTools(t)
	many := make([]*agentv1.WpCliStep, 51)
	for i := range many {
		many[i] = wpStep("plugin", "list")
	}
	for name, req := range map[string]*agentv1.ConfigureWordPressRequest{
		"no command":               configureRequest(),
		"many commands":            configureRequest(many...),
		"control":                  configureRequest(wpStep("eval", "a\nb")),
		"empty command":            configureRequest(wpStep()),
		"NUL on stdin":             configureRequest(&agentv1.WpCliStep{Args: []string{"option", "update", "x"}, Stdin: "a\x00b"}),
		"large stdin":              configureRequest(&agentv1.WpCliStep{Args: []string{"option", "update", "x"}, Stdin: strings.Repeat("a", 64<<10+1)}),
		"undo with no check":       {JobId: jobID2, WebsiteId: websiteID, Steps: []*agentv1.WpCliStep{wpStep("plugin", "list")}, Undo: []*agentv1.WpCliStep{wpStep("plugin", "list")}},
		"theme undo with no check": {JobId: jobID2, WebsiteId: websiteID, Steps: []*agentv1.WpCliStep{wpStep("theme", "activate", "x")}, ActivatesTheme: "x"},
		"bad theme name":           {JobId: jobID2, WebsiteId: websiteID, Steps: []*agentv1.WpCliStep{wpStep("theme", "activate", "x")}, CheckLoads: true, ActivatesTheme: "../x"},
		"sign-in bad hash":         {JobId: jobID2, WebsiteId: websiteID, SignIn: &agentv1.WordPressSignIn{TokenHash: "AB", UserId: 1, Seconds: 300}},
		"sign-in no user":          {JobId: jobID2, WebsiteId: websiteID, SignIn: &agentv1.WordPressSignIn{TokenHash: strings.Repeat("ab", 32), Seconds: 300}},
		"sign-in two users":        {JobId: jobID2, WebsiteId: websiteID, SignIn: &agentv1.WordPressSignIn{TokenHash: strings.Repeat("ab", 32), UserId: 1, UserLogin: "a", Seconds: 300}},
		"sign-in bad login":        {JobId: jobID2, WebsiteId: websiteID, SignIn: &agentv1.WordPressSignIn{TokenHash: strings.Repeat("ab", 32), UserLogin: "a\nb", Seconds: 300}},
		"sign-in long":             {JobId: jobID2, WebsiteId: websiteID, SignIn: &agentv1.WordPressSignIn{TokenHash: strings.Repeat("ab", 32), UserId: 1, Seconds: 3600}},
		"bad website":              {JobId: jobID2, WebsiteId: "../x", Steps: []*agentv1.WpCliStep{wpStep("plugin", "list")}},
	} {
		if _, err := d.ConfigureWordPress(req); err == nil {
			t.Errorf("%s: the request was accepted", name)
		}
	}
}

func TestWordPressDebugMode(t *testing.T) {
	d, f := withWordPress(t)
	site, _ := d.wordpressSite(websiteID)
	for out, want := range map[string]string{"true\n": "true", "1": "true", "false\n": "false", `""`: "false", "": "nil", `"getenv('X')"`: "nil"} {
		f.Rules = append([]execx.Rule{{Prefix: wpCmd + "config get WP_DEBUG", Output: out}}, wpRules()...)
		got := "nil"
		if v := d.wpDebug(t.Context(), site); v != nil {
			got = map[bool]string{true: "true", false: "false"}[*v]
		}
		if got != want {
			t.Errorf("%q: debug = %s, want %s", out, got, want)
		}
	}
	// A wp-config.php with no WP_DEBUG has no debug mode.
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "config get WP_DEBUG", Err: errors.New("runuser: exit status 1: Error: The constant or variable 'WP_DEBUG' is not defined in the 'wp-config.php' file.")}}, wpRules()...)
	if v := d.wpDebug(t.Context(), site); v == nil || *v {
		t.Errorf("debug = %v", v)
	}
	// A different error gives no value: the panel does not know the debug mode.
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "config get WP_DEBUG", Err: errors.New("runuser: exit status 255: Error: Error establishing a database connection.")}}, wpRules()...)
	if v := d.wpDebug(t.Context(), site); v != nil {
		t.Errorf("debug = %v", *v)
	}
}

// A site where WP-CLI cannot list the users is still a WordPress site.
func TestCheckWordPressWithNoUserList(t *testing.T) {
	d, f := withWordPress(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "user list", Err: errors.New("runuser: exit status 1: Error: x")}}, f.Rules...)
	job, err := d.CheckWordPress(&agentv1.CheckWordPressRequest{JobId: jobID2, WebsiteId: websiteID})
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	wp := job.Result()["wordpress"].(map[string]any)
	if _, ok := wp["users"]; ok || wp["version"] != "6.8.1" {
		t.Errorf("result = %v", wp)
	}
}

// The plugin of the sign-in links has the option and the parameter that the panel uses
// (App\Services\WordPressTools).
func TestSignInPluginHasTheNamesOfThePanel(t *testing.T) {
	for _, want := range []string{"const OPTION = 'cloudfactory_sign_in';", "const PARAMETER = 'cloudfactory-sign-in';", "hash_equals(", "delete_option(self::OPTION)", "defined('ABSPATH') || exit;"} {
		if !strings.Contains(signInPlugin, want) {
			t.Errorf("the plugin does not have %s", want)
		}
	}
}
