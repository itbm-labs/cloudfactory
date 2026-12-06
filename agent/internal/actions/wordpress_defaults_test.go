package actions

import (
	"errors"
	"strings"
	"testing"

	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// The theme of the plan: the agent installs and activates it after the plugins.
func TestInstallWordPressActivatesTheThemeOfThePlan(t *testing.T) {
	d, f := withWordPress(t)
	req := installRequest()
	req.Plugins, req.Theme = []string{"wordfence"}, "astra"
	job, err := d.InstallWordPress(req)
	if err := runSteps(t, job, err); err != nil {
		t.Fatal(err)
	}
	plugin := callIndex(f.Calls, wpCmd+"plugin install wordfence --activate")
	theme := callIndex(f.Calls, wpCmd+"theme install astra --activate")
	if plugin < 0 || theme < plugin {
		t.Errorf("plugin %d, theme %d: %v", plugin, theme, f.Calls)
	}
	if job.Result()["themeError"] != nil {
		t.Errorf("themeError = %v", job.Result()["themeError"])
	}
}

// A theme that stops WordPress goes off again, and the install succeeds with its error.
func TestInstallWordPressActivatesThePreviousThemeWhenTheThemeOfThePlanFails(t *testing.T) {
	d, f := withWordPress(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "option get stylesheet", Output: "twentytwentyfive\n"},
		// A real fatal error has a stack trace, and the file and the line at the end.
		{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  Uncaught Error: x in /var/www/html/wp-content/themes/broken/functions.php:3\nStack trace:" + strings.Repeat("\n#0 phar:///usr/local/bin/wp/vendor/wp-cli/wp-cli/php/WP_CLI/Runner.php(1293): WP_CLI\\Runner->load_wordpress()", 12) + "\n  thrown in /var/www/html/wp-content/themes/broken/functions.php on line 3")},
	}, f.Rules...)
	req := installRequest()
	req.Theme = "broken"
	job, err := d.InstallWordPress(req)
	if err := runSteps(t, job, err); err != nil {
		t.Fatalf("a theme that stops WordPress stopped the install: %v", err)
	}
	// The result of the undo comes first, and the text fits in the 500 characters that the
	// panel keeps (App\Services\WordPress::pluginErrors).
	got, _ := job.Result()["themeError"].(string)
	if !strings.HasPrefix(got, "broken: the agent activated twentytwentyfive again. WordPress does not load") || !strings.Contains(got, "themes/broken/functions.php on line 3") || len(got) > 500 {
		t.Errorf("themeError = %q", got)
	}
	if !f.Called(wpCmd + "theme activate twentytwentyfive --skip-plugins --skip-themes") {
		t.Errorf("no undo: %v", f.Calls)
	}

	// When the agent cannot read the previous theme, the error says so first.
	d, f = withWordPress(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "option get stylesheet", Err: errors.New("exit status 1")},
		{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  x")},
	}, f.Rules...)
	job, err = d.InstallWordPress(req)
	if err := runSteps(t, job, err); err != nil {
		t.Fatal(err)
	}
	if got, _ := job.Result()["themeError"].(string); !strings.HasPrefix(got, "broken: the agent could not activate the previous theme. WordPress does not load") {
		t.Errorf("themeError = %q", got)
	}

	// WP-CLI fails after it saved the new theme: the previous theme is active again.
	d, f = withWordPress(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "option get stylesheet", Output: "twentytwentyfive\n"},
		{Prefix: wpCmd + "theme install broken", Err: errors.New("exit status 255: PHP Fatal error:  x in a hook of switch_theme")},
	}, f.Rules...)
	job, err = d.InstallWordPress(req)
	if err := runSteps(t, job, err); err != nil {
		t.Fatal(err)
	}
	if !f.Called(wpCmd + "theme activate twentytwentyfive --skip-plugins --skip-themes") {
		t.Errorf("no undo after a failed install: %v", f.Calls)
	}

	// A theme that does not install.
	d, f = withWordPress(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "theme install nothing", Err: errors.New("exit status 1: Error: The theme could not be found.")}}, f.Rules...)
	req.Theme = "nothing"
	job, err = d.InstallWordPress(req)
	if err := runSteps(t, job, err); err != nil {
		t.Fatalf("a theme that does not install stopped the install: %v", err)
	}
	if got, _ := job.Result()["themeError"].(string); got != "nothing: wp theme install: Error: The theme could not be found." {
		t.Errorf("themeError = %q", got)
	}
}

func TestInstallWordPressRefusesAThemeThatIsNotASlug(t *testing.T) {
	d, _ := withWordPress(t)
	for _, theme := range []string{"--activate", "../x", "a/b"} {
		req := installRequest()
		req.Theme = theme
		if _, err := d.InstallWordPress(req); err == nil {
			t.Errorf("theme %q: no error", theme)
		}
	}
}
