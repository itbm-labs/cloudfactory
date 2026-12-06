package actions

import (
	"context"
	"strings"
)

// wpInstallTheme installs and activates the theme of the plan of a new WordPress site
// (docs/wordpress.md#defaults-of-a-plan). When WordPress does not load with the theme, the agent
// activates the previous theme again. It gives the error, or "" when the theme works. An error
// does not stop the install: the site works with the theme of WordPress.
func (d *Deps) wpInstallTheme(ctx context.Context, site *Site, slug string) string {
	out, err := d.wp(ctx, site, "", append([]string{"option", "get", "stylesheet"}, wpMaintenance...)...)
	previous := strings.TrimSpace(out)
	if err != nil || previous == slug || !themeName(previous) {
		previous = ""
	}
	if _, err := d.wp(ctx, site, "", "theme", "install", slug, "--activate"); err != nil {
		failed := slug + ": " + wpText(err.Error(), 300)
		// WP-CLI can fail after WordPress saved the new theme, for example in a hook of
		// switch_theme. Thus the agent activates the previous theme again. When that theme is
		// still active, WP-CLI only gives a warning.
		if previous != "" {
			if _, err := d.wp(context.WithoutCancel(ctx), site, "", append([]string{"theme", "activate", previous}, wpMaintenance...)...); err != nil {
				return failed + "; the agent could not activate the previous theme: " + wpText(err.Error(), 100)
			}
		}
		return failed
	}
	loadErr := d.wpLoads(ctx, site)
	if loadErr == nil {
		return ""
	}
	// The result of the undo comes first, and the error of WordPress is short, so that the
	// panel shows the full text. The end of the PHP output has the file and the line.
	cause := "WordPress does not load: " + lastLines(wpText(strings.TrimPrefix(loadErr.Error(), "WordPress does not load: "), 1000), 200)
	if previous == "" {
		return slug + ": the agent could not activate the previous theme. " + cause
	}
	if _, err := d.wp(context.WithoutCancel(ctx), site, "", append([]string{"theme", "activate", previous}, wpMaintenance...)...); err != nil {
		return slug + ": the agent could not activate the previous theme (" + wpText(err.Error(), 100) + "). " + cause
	}
	return slug + ": the agent activated " + previous + " again. " + cause
}
