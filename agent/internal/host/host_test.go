package host

import (
	"context"
	"errors"
	"os"
	"os/user"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"
	"unsafe"

	"github.com/itbm/cloudfactory/agent/internal/execx"
)

func fakeHost(t *testing.T, exists bool) (*Host, *execx.Fake) {
	f := &execx.Fake{}
	dir := t.TempDir()
	h := &Host{Run: f, SitesDir: filepath.Join(dir, "sites"), UnitRoot: filepath.Join(dir, "units"), ConfigRoot: filepath.Join(dir, "config"), LookupUID: func(name string) (int, error) {
		if !exists {
			return 0, user.UnknownUserError(name)
		}
		return 20001, nil
	}, LookupGID: func(string) (int, error) { return 20001, nil }}
	return h, f
}

func TestEnsureUserMakesTheUserOnce(t *testing.T) {
	h, f := fakeHost(t, false)
	// useradd makes the user.
	f.Rules = []execx.Rule{{Prefix: "useradd", Do: func() error {
		h.LookupUID = func(string) (int, error) { return 20001, nil }
		return nil
	}}}
	if err := h.EnsureUser(context.Background(), "acme_x7k2"); err != nil {
		t.Fatal(err)
	}
	// Audit finding S1: the UID and the GID are in the range that the firewall limits.
	if !f.Called("useradd -K UID_MIN=20000 -K UID_MAX=59999 -K GID_MIN=20000 -K GID_MAX=59999 --create-home --home-dir "+h.Home("acme_x7k2")+" --shell /usr/sbin/nologin --user-group") || !f.Called("loginctl enable-linger acme_x7k2") || !f.Called("chmod 0700 "+h.Home("acme_x7k2")) || !f.Called("systemctl start user@20001.service") {
		t.Errorf("calls = %v", f.Calls)
	}
	// CF-04: the edge proxy is not in the group of the website user.
	if f.Called("usermod") {
		t.Errorf("the edge user got the group of the website: %v", f.Calls)
	}

	h, f = fakeHost(t, true)
	if err := h.EnsureUser(context.Background(), "acme_x7k2"); err != nil {
		t.Fatal(err)
	}
	if f.Called("useradd") {
		t.Error("useradd ran for a user that exists")
	}
	if err := h.EnsureUser(context.Background(), "root"); err == nil {
		t.Error("the user root was accepted")
	}

	// A user with a UID that the firewall does not limit: the agent does not use it.
	h, f = fakeHost(t, true)
	h.LookupUID = func(string) (int, error) { return 1001, nil }
	if err := h.EnsureUser(context.Background(), "acme_x7k2"); err == nil || !strings.Contains(err.Error(), "not in the range") {
		t.Errorf("a user with the UID 1001 was accepted: %v", err)
	}
	if f.Called("loginctl") || f.Called("systemctl") {
		t.Errorf("the agent started the services of a user that is not in the range: %v", f.Calls)
	}
}

func TestWriteUnitReportsAChange(t *testing.T) {
	h, _ := fakeHost(t, true)
	changed, err := h.WriteUnit("acme_x7k2", "cf-acme_x7k2.container", "a")
	if err != nil || !changed {
		t.Fatalf("first write: %v %v", changed, err)
	}
	if changed, _ := h.WriteUnit("acme_x7k2", "cf-acme_x7k2.container", "a"); changed {
		t.Error("same content reported a change")
	}
	if _, err := os.Stat(filepath.Join(h.UnitRoot, "20001", "cf-acme_x7k2.container")); err != nil {
		t.Error(err)
	}
	if _, err := h.WriteUnit("acme_x7k2", "../evil", "a"); err == nil {
		t.Error("a path in the unit name was accepted")
	}
}

func TestPodmanRunsAsTheUser(t *testing.T) {
	h, f := fakeHost(t, true)
	h.Podman(context.Background(), "acme_x7k2", "pull", "img")
	if !f.Called("runuser -u acme_x7k2 -- env XDG_RUNTIME_DIR=/run/user/20001 podman pull img") {
		t.Errorf("calls = %v", f.Calls)
	}
}

func TestEnsureUserLinksTheSharedStorageConfig(t *testing.T) {
	h, f := fakeHost(t, true)
	h.StorageConfig = "/etc/cloudfactory/website-storage.conf"
	home := h.Home("acme_x7k2")
	// useradd makes the home directory.
	if err := os.MkdirAll(home, 0o700); err != nil {
		t.Fatal(err)
	}
	for range 2 {
		if err := h.EnsureUser(context.Background(), "acme_x7k2"); err != nil {
			t.Fatal(err)
		}
	}
	if fi, err := os.Lstat(filepath.Join(home, ".config")); err != nil || !fi.IsDir() || fi.Mode().Perm() != 0o700 {
		t.Errorf("~/.config = %v, %v", fi, err)
	}
	// Root owns the directory of the link, so the user cannot change it.
	if fi, err := os.Lstat(filepath.Join(home, ".config/containers")); err != nil || !fi.IsDir() || fi.Mode().Perm() != 0o755 {
		t.Errorf("~/.config/containers = %v, %v", fi, err)
	}
	if got, err := os.Readlink(filepath.Join(home, ".config/containers/storage.conf")); err != nil || got != h.StorageConfig {
		t.Errorf("storage.conf = %q, %v", got, err)
	}
	// Root does this work with file descriptors, not with commands that follow links.
	if f.Called("ln") || f.Called("install -d -o root -g root") {
		t.Errorf("calls = %v", f.Calls)
	}
}

// Second audit, the privilege boundary: the website user owns its home directory. A link in
// place of ~/.config or of ~/.config/containers must not send root to a different directory.
func TestLinkStorageConfigRefusesALink(t *testing.T) {
	for _, link := range []string{".config", ".config/containers"} {
		t.Run(link, func(t *testing.T) {
			h, _ := fakeHost(t, true)
			h.StorageConfig = "/etc/cloudfactory/website-storage.conf"
			home := h.Home("acme_x7k2")
			outside := t.TempDir()
			if err := os.Chmod(outside, 0o711); err != nil {
				t.Fatal(err)
			}
			if err := os.MkdirAll(filepath.Join(home, filepath.Dir(link)), 0o700); err != nil {
				t.Fatal(err)
			}
			if err := os.Symlink(outside, filepath.Join(home, link)); err != nil {
				t.Fatal(err)
			}
			if err := h.LinkStorageConfig(context.Background(), "acme_x7k2"); err == nil {
				t.Errorf("a link in place of ~/%s was accepted", link)
			}
			if fi, _ := os.Stat(outside); fi.Mode().Perm() != 0o711 {
				t.Errorf("the directory outside the home directory got the mode %v", fi.Mode().Perm())
			}
			if entries, _ := os.ReadDir(outside); len(entries) != 0 {
				t.Errorf("root wrote outside the home directory: %v", entries)
			}
		})
	}
}

// Audit finding B7: userdel refuses a user that has a process. RemoveUser stops the user
// manager first, and waits for it.
func TestRemoveUserStopsTheUserManagerBeforeUserdel(t *testing.T) {
	h, f := fakeHost(t, true)
	for _, dir := range []string{h.SiteRoot("acme_x7k2"), h.ConfigDir("acme_x7k2"), filepath.Join(h.UnitRoot, "20001")} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := h.RemoveUser(context.Background(), "acme_x7k2"); err != nil {
		t.Fatal(err)
	}
	want := []string{
		"loginctl disable-linger acme_x7k2",
		"systemctl stop user@20001.service",
		"systemctl stop user-20001.slice",
		"pkill --signal KILL --uid 20001",
		"userdel --remove acme_x7k2",
	}
	if !slices.Equal(f.Calls, want) {
		t.Errorf("calls = %v, want %v", f.Calls, want)
	}
	// A later user can get the UID 20001. It must not get the units of this user.
	for _, dir := range []string{h.SiteRoot("acme_x7k2"), h.ConfigDir("acme_x7k2"), filepath.Join(h.UnitRoot, "20001")} {
		if _, err := os.Stat(dir); !os.IsNotExist(err) {
			t.Errorf("%s is not removed: %v", dir, err)
		}
	}
}

func TestRemoveUserTriesUserdelAgain(t *testing.T) {
	h, f := fakeHost(t, true)
	h.RemoveTries, h.RemoveDelay = 5, time.Millisecond
	attempts := 0
	f.Rules = []execx.Rule{
		// pkill gives status 1 when the user has no process.
		{Prefix: "pkill", Err: errors.New("exit status 1")},
		// A unit that is not loaded is not a reason to stop.
		{Prefix: "systemctl stop user-20001.slice", Err: errors.New("Unit user-20001.slice not loaded.")},
		{Prefix: "userdel", Do: func() error {
			attempts++
			if attempts < 3 {
				return errors.New("userdel: user acme_x7k2 is currently used by process 4242")
			}
			return nil
		}},
	}
	if err := h.RemoveUser(context.Background(), "acme_x7k2"); err != nil {
		t.Fatal(err)
	}
	if attempts != 3 {
		t.Errorf("userdel ran %d times, want 3", attempts)
	}
	kills := 0
	for _, c := range f.Calls {
		if strings.HasPrefix(c, "pkill ") {
			kills++
		}
	}
	if kills != 3 {
		t.Errorf("pkill ran %d times, want one time before each userdel", kills)
	}
}

func TestRemoveUserStopsAfterTheLastAttempt(t *testing.T) {
	h, f := fakeHost(t, true)
	h.RemoveTries, h.RemoveDelay = 3, time.Millisecond
	if err := os.MkdirAll(h.SiteRoot("acme_x7k2"), 0o755); err != nil {
		t.Fatal(err)
	}
	attempts := 0
	f.Rules = []execx.Rule{{Prefix: "userdel", Do: func() error {
		attempts++
		return errors.New("userdel: user acme_x7k2 is currently used by process 4242")
	}}}
	err := h.RemoveUser(context.Background(), "acme_x7k2")
	if err == nil || !strings.Contains(err.Error(), "currently used by process") {
		t.Fatalf("err = %v", err)
	}
	if attempts != 3 {
		t.Errorf("userdel ran %d times, want 3", attempts)
	}
	// The files stay while the user stays, so that the next attempt has the same start.
	if _, err := os.Stat(h.SiteRoot("acme_x7k2")); err != nil {
		t.Errorf("the files of the user are gone although the user stays: %v", err)
	}
}

func TestRemoveUserStopsWhenTheJobStops(t *testing.T) {
	h, f := fakeHost(t, true)
	h.RemoveTries, h.RemoveDelay = 1000, time.Hour
	ctx, cancel := context.WithCancel(context.Background())
	f.Rules = []execx.Rule{{Prefix: "userdel", Do: func() error {
		cancel()
		return errors.New("userdel: user acme_x7k2 is currently used by process 4242")
	}}}
	if err := h.RemoveUser(ctx, "acme_x7k2"); !errors.Is(err, context.Canceled) {
		t.Fatalf("err = %v", err)
	}
}

// A first attempt removed the user and then failed. The second attempt removes the files,
// and runs no command for a user that does not exist.
func TestRemoveUserIsSafeToRunAgain(t *testing.T) {
	h, f := fakeHost(t, false)
	for _, dir := range []string{h.SiteRoot("acme_x7k2"), h.ConfigDir("acme_x7k2")} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := h.RemoveUser(context.Background(), "acme_x7k2"); err != nil {
		t.Fatal(err)
	}
	if len(f.Calls) != 0 {
		t.Errorf("calls = %v", f.Calls)
	}
	for _, dir := range []string{h.SiteRoot("acme_x7k2"), h.ConfigDir("acme_x7k2")} {
		if _, err := os.Stat(dir); !os.IsNotExist(err) {
			t.Errorf("%s is not removed: %v", dir, err)
		}
	}
	if err := h.RemoveUser(context.Background(), "root"); err == nil {
		t.Error("the user root was accepted")
	}
}

// dirRunner does the directory commands of EnsureUser on a real file system. "install -d"
// follows a symbolic link, as the command of the host does. The runner records each directory
// that a root command changed, with all links resolved, and each directory that the website
// user made.
type dirRunner struct {
	execx.Fake
	byRoot, byUser []string
}

func (r *dirRunner) Run(ctx context.Context, name string, args ...string) (string, error) {
	switch {
	case name == "install" && len(args) > 0 && args[0] == "-d":
		for i := 1; i < len(args); i++ {
			if args[i] == "-o" || args[i] == "-g" || args[i] == "-m" {
				i++
				continue
			}
			if err := os.MkdirAll(args[i], 0o750); err != nil {
				return "", err
			}
			// os.Chmod follows a link, like the chmod and the chown of "install -d".
			if err := os.Chmod(args[i], 0o750); err != nil {
				return "", err
			}
			dir, err := filepath.EvalSymlinks(args[i])
			if err != nil {
				return "", err
			}
			r.byRoot = append(r.byRoot, dir)
		}
		return "", nil
	case name == "runuser" && slices.Contains(args, "mkdir"):
		dir := args[len(args)-1]
		r.byUser = append(r.byUser, dir)
		return "", os.MkdirAll(dir, 0o750)
	}
	return r.Fake.Run(ctx, name, args...)
}

// Audit finding F01: the website user controls "app/public". When the agent makes a website
// again, for example after "Try again", root must not change the directory that a link at
// "app/public" points to.
func TestEnsureUserDoesNotFollowALinkOfTheWebsiteUser(t *testing.T) {
	h, _ := fakeHost(t, true)
	r := &dirRunner{}
	h.Run = r
	ctx := context.Background()
	if err := h.EnsureUser(ctx, "acme_x7k2"); err != nil {
		t.Fatal(err)
	}
	public := filepath.Join(h.AppDir("acme_x7k2"), "public")
	if fi, err := os.Stat(public); err != nil || !fi.IsDir() {
		t.Fatalf("no default document root: %v", err)
	}
	if !slices.Contains(r.byUser, public) || slices.Contains(r.byRoot, public) {
		t.Errorf("the website user must make the document root: root %v, user %v", r.byRoot, r.byUser)
	}

	// The document root of a different customer. The website user has no access to it.
	other := filepath.Join(h.AppDir("other_a1b2"), "public")
	if err := os.MkdirAll(other, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(other, 0o700); err != nil {
		t.Fatal(err)
	}
	// The website user replaces its document root with a link, for example with SFTP.
	if err := os.Remove(public); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(other, public); err != nil {
		t.Fatal(err)
	}
	r.byRoot = nil
	if err := h.EnsureUser(ctx, "acme_x7k2"); err != nil {
		t.Fatal(err)
	}
	inOther := func() {
		t.Helper()
		for _, dir := range r.byRoot {
			if strings.HasPrefix(dir, h.SiteRoot("other_a1b2")) {
				t.Errorf("root changed %s through a link of the website user", dir)
			}
		}
		if fi, err := os.Stat(other); err != nil || fi.Mode().Perm() != 0o700 {
			t.Errorf("the mode of the other document root changed: %v %v", fi.Mode().Perm(), err)
		}
	}
	inOther()

	// A link in place of "app" is not from the agent: only root can write in the directory of
	// the user. The agent stops, and changes nothing.
	if err := os.RemoveAll(h.AppDir("acme_x7k2")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(h.AppDir("other_a1b2"), h.AppDir("acme_x7k2")); err != nil {
		t.Fatal(err)
	}
	r.byRoot = nil
	if err := h.EnsureUser(ctx, "acme_x7k2"); err == nil || !strings.Contains(err.Error(), "is not a directory") {
		t.Errorf("a link in place of app was accepted: %v", err)
	}
	inOther()
	// Only the two parent directories, which root owns, are made before the check.
	for _, dir := range r.byRoot {
		if dir != h.SitesDir && dir != filepath.Dir(h.Home("acme_x7k2")) {
			t.Errorf("root changed %s after the check failed", dir)
		}
	}
}

const databaseUser = "db-01jbq3z5k8n6t4w2x9y7r5p3d1"

func TestCheckDatabaseUser(t *testing.T) {
	if got := DatabaseUser("01jbq3z5k8n6t4w2x9y7r5p3d1"); got != databaseUser {
		t.Errorf("DatabaseUser = %q", got)
	}
	if err := CheckDatabaseUser(databaseUser); err != nil {
		t.Error(err)
	}
	for _, bad := range []string{
		"", "db-", "cf-db", "root", "acme_x7k2", "db-01JBQ3Z5K8N6T4W2X9Y7R5P3D1", "db-01jbq3z5k8n6t4w2x9y7r5p3d", "db-01jbq3z5k8n6t4w2x9y7r5p3d12",
		"db-../../../../../../../etc", databaseUser + "\n", " " + databaseUser, "db-01jbq3z5k8n6t4w2x9y7r5p3d/",
	} {
		if err := CheckDatabaseUser(bad); err == nil {
			t.Errorf("the user %q was accepted", bad)
		}
	}
}

// The user of a database server is as a website user, with a UID in a different range: the
// firewall has a different rule for each range.
func TestEnsureDatabaseUserMakesTheUserOnce(t *testing.T) {
	h, f := fakeHost(t, false)
	home := filepath.Join(t.TempDir(), "homes", databaseUser)
	// useradd makes the user and its home directory.
	f.Rules = []execx.Rule{{Prefix: "useradd", Do: func() error {
		h.LookupUID = func(string) (int, error) { return 10004, nil }
		return os.MkdirAll(home, 0o700)
	}}}
	h.StorageConfig = "/etc/cloudfactory/website-storage.conf"
	if err := h.EnsureDatabaseUser(context.Background(), databaseUser, home); err != nil {
		t.Fatal(err)
	}
	want := []string{
		"useradd -K UID_MIN=10000 -K UID_MAX=19999 -K GID_MIN=10000 -K GID_MAX=19999 --create-home --home-dir " + home + " --shell /usr/sbin/nologin --user-group --groups cf-sites " + databaseUser,
		"chmod 0700 " + home,
		"loginctl enable-linger " + databaseUser,
		"systemctl start user@10004.service",
	}
	if !slices.Equal(f.Calls, want) {
		t.Errorf("calls = %q, want %q", f.Calls, want)
	}
	// Podman of the user reads the shared image store.
	if target, err := os.Readlink(filepath.Join(home, ".config", "containers", "storage.conf")); err != nil || target != h.StorageConfig {
		t.Errorf("storage.conf = %q %v", target, err)
	}

	// The user exists: no useradd.
	f.Calls = nil
	if err := h.EnsureDatabaseUser(context.Background(), databaseUser, home); err != nil {
		t.Fatal(err)
	}
	if f.Called("useradd") || !f.Called("systemctl start user@10004.service") {
		t.Errorf("calls = %q", f.Calls)
	}

	// A user that the agent did not make has a UID outside the range. The agent does not use it.
	for _, uid := range []int{994, 1001, 9999, 20000} {
		h, f = fakeHost(t, true)
		h.LookupUID = func(string) (int, error) { return uid, nil }
		if err := h.EnsureDatabaseUser(context.Background(), databaseUser, home); err == nil || !strings.Contains(err.Error(), "not in the range") {
			t.Errorf("a user with the UID %d was accepted: %v", uid, err)
		}
		if len(f.Calls) != 0 {
			t.Errorf("the agent ran commands for a user with the UID %d: %q", uid, f.Calls)
		}
	}
	// A name that is not the name of a database server.
	h, f = fakeHost(t, false)
	for _, bad := range []string{"root", "cf-db", "acme_x7k2", "db-x"} {
		if err := h.EnsureDatabaseUser(context.Background(), bad, home); err == nil {
			t.Errorf("the user %q was accepted", bad)
		}
		if err := h.RemoveDatabaseUser(context.Background(), bad); err == nil {
			t.Errorf("the removal of the user %q was accepted", bad)
		}
		if err := h.SetDatabaseQuota(context.Background(), bad, "/var/lib", 1<<30); err == nil {
			t.Errorf("a quota for the user %q was accepted", bad)
		}
	}
	if len(f.Calls) != 0 {
		t.Errorf("calls = %q", f.Calls)
	}
}

func TestRemoveDatabaseUser(t *testing.T) {
	h, f := fakeHost(t, true)
	h.LookupUID = func(string) (int, error) { return 10004, nil }
	units := filepath.Join(h.UnitRoot, "10004")
	if err := os.MkdirAll(units, 0o755); err != nil {
		t.Fatal(err)
	}
	// userdel removes the user.
	f.Rules = []execx.Rule{{Prefix: "userdel", Do: func() error {
		h.LookupUID = func(name string) (int, error) { return 0, user.UnknownUserError(name) }
		return nil
	}}}
	if err := h.RemoveDatabaseUser(context.Background(), databaseUser); err != nil {
		t.Fatal(err)
	}
	want := []string{
		"loginctl disable-linger " + databaseUser,
		"systemctl stop user@10004.service",
		"systemctl stop user-10004.slice",
		"pkill --signal KILL --uid 10004",
		"userdel --remove " + databaseUser,
	}
	if !slices.Equal(f.Calls, want) {
		t.Errorf("calls = %q, want %q", f.Calls, want)
	}
	// A later user can get the UID 10004. It must not get the units of this user.
	if _, err := os.Stat(units); !os.IsNotExist(err) {
		t.Errorf("the units of the user stay: %v", err)
	}
	// The user is not there: the second removal runs no command.
	f.Calls = nil
	if err := h.RemoveDatabaseUser(context.Background(), databaseUser); err != nil || len(f.Calls) != 0 {
		t.Errorf("the second removal: %v %q", err, f.Calls)
	}
}

func TestSetDatabaseQuota(t *testing.T) {
	h, f := fakeHost(t, true)
	// The hard limit is the disk limit, in units of 1024 bytes. The soft limit is 95% of it.
	if err := h.SetDatabaseQuota(context.Background(), databaseUser, "/var/lib", 5<<30); err != nil {
		t.Fatal(err)
	}
	// 0 removes the limit.
	if err := h.SetDatabaseQuota(context.Background(), databaseUser, "/var/lib", 0); err != nil {
		t.Fatal(err)
	}
	want := []string{
		"setquota --user " + databaseUser + " 4980736 5242880 1245184 1310720 /var/lib",
		"setquota --user " + databaseUser + " 0 0 0 0 /var/lib",
	}
	if !slices.Equal(f.Calls, want) {
		t.Errorf("calls = %q, want %q", f.Calls, want)
	}
}

// A website user can have its own inode limit. 0 is the limit from the disk limit.
func TestSetDiskQuotaWithAnInodeLimit(t *testing.T) {
	h, f := fakeHost(t, true)
	if err := h.SetDiskQuota(context.Background(), "acme_x7k2", "/srv", 10<<30, 100000); err != nil {
		t.Fatal(err)
	}
	if err := h.SetDiskQuota(context.Background(), "acme_x7k2", "/srv", 10<<30, 0); err != nil {
		t.Fatal(err)
	}
	// An inode limit with no disk limit.
	if err := h.SetDiskQuota(context.Background(), "acme_x7k2", "/srv", 0, 50000); err != nil {
		t.Fatal(err)
	}
	want := []string{
		"setquota --user acme_x7k2 9961472 10485760 95000 100000 /srv",
		"setquota --user acme_x7k2 9961472 10485760 2490368 2621440 /srv",
		"setquota --user acme_x7k2 0 0 47500 50000 /srv",
	}
	if !slices.Equal(f.Calls, want) {
		t.Errorf("calls = %q, want %q", f.Calls, want)
	}
}

// The files limit of a website with a disk image is a user quota in the image, with no block
// limits: the size of the image is the disk limit.
func TestSetInodeQuota(t *testing.T) {
	h, f := fakeHost(t, true)
	image := "/srv/cloudfactory/sites/acme_x7k2"
	if err := h.SetInodeQuota(context.Background(), "acme_x7k2", image, 10<<30, 100000); err != nil {
		t.Fatal(err)
	}
	// 0 inodes is the limit from the disk limit.
	if err := h.SetInodeQuota(context.Background(), "acme_x7k2", image, 10<<30, 0); err != nil {
		t.Fatal(err)
	}
	// No disk limit and no inode limit: no limit.
	if err := h.SetInodeQuota(context.Background(), "acme_x7k2", image, 0, 0); err != nil {
		t.Fatal(err)
	}
	want := []string{
		"setquota --user acme_x7k2 0 0 95000 100000 " + image,
		"setquota --user acme_x7k2 0 0 2490368 2621440 " + image,
		"setquota --user acme_x7k2 0 0 0 0 " + image,
	}
	if !slices.Equal(f.Calls, want) {
		t.Errorf("calls = %q, want %q", f.Calls, want)
	}
	if err := h.SetInodeQuota(context.Background(), "root", image, 10<<30, 0); err == nil {
		t.Error("an inode quota for root")
	}
}

// The I/O limit of cgroup v2 needs the disk of the file system of the websites. findmnt gives
// a btrfs subvolume after the device, and lsblk needs the device only.
func TestBlockDevice(t *testing.T) {
	for _, c := range []struct{ source, parent, want, err string }{
		{source: "/dev/vda1", parent: "vda", want: "/dev/vda"},
		{source: "/dev/sda2[/@]", parent: "sda", want: "/dev/sda"},
		{source: "/dev/nvme0n1p3[/@home/sites]", parent: "nvme0n1", want: "/dev/nvme0n1"},
		{source: "/dev/mapper/vg-sites", want: "/dev/mapper/vg-sites"},
		{source: "/dev/mapper/vg-root[/@]", want: "/dev/mapper/vg-root"},
		// A whole disk has no parent.
		{source: "/dev/vdb", want: "/dev/vdb"},
		// ZFS and a container host have no block device.
		{source: "rpool/data/sites", err: "not on a block device"},
		{source: "overlay", err: "not on a block device"},
	} {
		h, f := fakeHost(t, true)
		device, _, _ := strings.Cut(c.source, "[")
		f.Rules = []execx.Rule{
			{Prefix: "findmnt --noheadings --output SOURCE --target /srv/sites", Output: c.source + "\n"},
			{Prefix: "lsblk --noheadings --nodeps --output PKNAME " + device, Output: c.parent + "\n"},
		}
		got, err := h.BlockDevice(context.Background(), "/srv/sites")
		if c.err != "" {
			if err == nil || !strings.Contains(err.Error(), c.err) {
				t.Errorf("%s: %q, %v", c.source, got, err)
			}
			continue
		}
		if err != nil || got != c.want {
			t.Errorf("%s: %q, %v, want %q", c.source, got, err, c.want)
		}
		if slices.ContainsFunc(f.Calls, func(call string) bool { return strings.Contains(call, "[") }) {
			t.Errorf("%s: a command with the subvolume: %q", c.source, f.Calls)
		}
	}
}

func TestQuotaUse(t *testing.T) {
	h, f := fakeHost(t, true)
	// A test has no file system with user quotas, so the function of the kernel is a fake.
	h.ReadQuota = func(mount string, uid int) (int64, int64, error) {
		if mount != "/var/lib" || uid != 10004 {
			t.Errorf("ReadQuota(%q, %d)", mount, uid)
		}
		return 123 << 20, 5 << 30, nil
	}
	used, limit, err := h.QuotaUse(context.Background(), "/var/lib", 10004)
	if err != nil || used != 123<<20 || limit != 5<<30 {
		t.Errorf("QuotaUse = %d, %d, %v", used, limit, err)
	}
	if len(f.Calls) != 0 {
		t.Errorf("calls = %q", f.Calls)
	}
	// The file system must be on a block device: quotactl(2) gets the device.
	h.ReadQuota = nil
	f.Rules = []execx.Rule{{Prefix: "findmnt --noheadings --output SOURCE --mountpoint /var/lib", Output: "tank/data\n"}}
	if _, _, err := h.QuotaUse(context.Background(), "/var/lib", 10004); err == nil || !strings.Contains(err.Error(), "not on a block device") {
		t.Errorf("a file system with no block device: %v", err)
	}
}

// dqblk has the layout of "struct if_dqblk" of the kernel: quotactl(2) writes 72 bytes.
func TestTheQuotaStructHasTheSizeOfTheKernel(t *testing.T) {
	if got := unsafe.Sizeof(dqblk{}); got != 72 {
		t.Errorf("size of dqblk = %d", got)
	}
	// QCMD(Q_GETQUOTA, USRQUOTA) = (0x800007 << 8) | 0.
	if getUserQuota != 0x80000700 {
		t.Errorf("getUserQuota = %#x", getUserQuota)
	}
}
