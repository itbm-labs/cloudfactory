package actions

import (
	"errors"
	"fmt"
	"regexp"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// G18: the excluded paths of a website backup, and the retention of the backups that run more
// than once each day.

// maxBackupExcludes is the largest number of excluded paths of a website.
const maxBackupExcludes = 20

// keepWithinHourlyRE is the value of restic --keep-within-hourly: a number of hours.
var keepWithinHourlyRE = regexp.MustCompile(`^[1-9][0-9]{0,3}h$`)

// checkBackupExcludes checks the excluded paths of a backup. Each path is a path in the
// website that starts with "/", as the path of a restore of one file.
func checkBackupExcludes(excludes []string) error {
	if len(excludes) > maxBackupExcludes {
		return fmt.Errorf("a backup can leave out up to %d paths", maxBackupExcludes)
	}
	for _, p := range excludes {
		if err := validate.RestorePath(p); err != nil {
			return err
		}
		if p == "/" || strings.ContainsFunc(p, func(r rune) bool { return r < 0x20 || r == 0x7f }) {
			return errors.New("an excluded path is not valid; to make no backup of a website, turn off its backups in the panel")
		}
	}
	return nil
}

// backupExcludeArgs gives the restic options that leave out the paths of the website. restic
// reads the value of --exclude as a pattern, so each path is a literal: "a[1]" is the file
// "a[1]", and "/*" is the file "*".
func backupExcludeArgs(app string, excludes []string) []string {
	args := make([]string, 0, 2*len(excludes))
	for _, p := range excludes {
		args = append(args, "--exclude", app+resticLiteral.Replace(p))
	}
	return args
}

// allowBackupOptions checks the options after the paths and the tags of a website backup:
// --exclude-larger-than with the disk limit, then up to maxBackupExcludes --exclude options
// with a path in the directory of the website. app is the directory of the website.
func allowBackupOptions(app string, options []string) error {
	if len(options) >= 2 && options[0] == "--exclude-larger-than" && sizeArg.MatchString(options[1]) {
		options = options[2:]
	}
	n := 0
	for ; len(options) >= 2 && options[0] == "--exclude"; options = options[2:] {
		p := options[1]
		if !strings.HasPrefix(p, app+"/") || len(p) > len(app)+2*4096 || strings.ContainsFunc(p, func(r rune) bool { return r < 0x20 || r == 0x7f }) {
			return errors.New("restic can leave out only paths in the directory of the website")
		}
		n++
	}
	if len(options) != 0 || n > maxBackupExcludes {
		return errors.New("the policy of the root helper does not have these options of a backup")
	}
	return nil
}
