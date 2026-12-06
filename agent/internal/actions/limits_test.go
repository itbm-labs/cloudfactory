package actions

import (
	"context"
	"encoding/json"
	"os"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/panel"
)

// The tests of the limits that the server applies to each website: the files limit in a disk
// image, the I/O limits on the loop device of a disk image, and the limits that the status
// report gives as not applied.

// usageOf gives the use of the website of the tests in a new status report.
func usageOf(t *testing.T, d *Deps) panel.Usage {
	t.Helper()
	var r panel.Report
	d.FillReport(context.Background(), &r)
	for _, u := range r.Websites {
		if u.ID == websiteID {
			return u
		}
	}
	t.Fatalf("no use of the website in %+v", r.Websites)
	return panel.Usage{}
}

// servicePart gives a part of a new status report.
func servicePart(t *testing.T, d *Deps, name string) panel.Service {
	t.Helper()
	var r panel.Report
	d.FillReport(context.Background(), &r)
	for _, s := range r.Services {
		if s.Name == name {
			return s
		}
	}
	t.Fatalf("no %s part in %+v", name, r.Services)
	return panel.Service{}
}

// allLimits gives the website of the tests with each disk limit.
func allLimits(diskBytes, inodes int64) *agentv1.Website {
	w := limited(diskBytes)
	w.Limits.DiskIoBytesPerSecond, w.Limits.DiskIops, w.Limits.Inodes = 20<<20, 500, inodes
	return w
}

// A new website with a disk image gets the files limit of its plan in the image: a user quota
// with no block limits on the mount point of the image, after the mount.
func TestANewDiskImageGetsTheFilesLimit(t *testing.T) {
	d, f := siteDiskDeps(t)
	f.Rules = []execx.Rule{{Prefix: "tune2fs -l", Output: imageInfo(1310720)}}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: allLimits(5<<30, 300000)})); err != nil {
		t.Fatal(err)
	}
	k := d.siteDisk(siteUser)
	// The file system has one inode for each 4 KiB, as the files limit from the disk limit.
	steps := []string{
		"mkfs.ext4 -q -F -m 0 -b 4096 -i 4096 -O quota -E root_owner=0:20001,quotatype=usrquota " + k.Image + ".new",
		"systemctl enable --now " + mountUnit(k.Dir),
		"setquota --user acme_x7k2 0 0 285000 300000 " + k.Dir,
		"install -d -o acme_x7k2 -g acme_x7k2 -m 0750 " + d.Host.AppDir(siteUser),
	}
	last := -1
	for _, step := range steps {
		i := index(f.Calls, step)
		if i <= last {
			t.Errorf("the step %q is not in its position: %q", step, f.Calls)
		}
		last = i
	}
	// The server applies each limit of the website.
	if u := usageOf(t, d); !slices.Equal(u.LimitsNotApplied, []string{}) {
		t.Errorf("limits not applied = %q", u.LimitsNotApplied)
	}

	// A new files limit changes the quota in the image. 0 is the limit from the disk limit.
	f.Calls = nil
	l := &agentv1.Limits{Vcpus: 1, MemoryBytes: 1 << 30, Processes: 100, DiskBytes: 5 << 30}
	if err := run(t)(d.SetLimits(&agentv1.SetLimitsRequest{JobId: jobID2, WebsiteId: websiteID, Limits: l})); err != nil {
		t.Fatal(err)
	}
	if !f.Called("setquota --user acme_x7k2 0 0 1245184 1310720 " + k.Dir) {
		t.Errorf("no files limit in the image: %q", f.Calls)
	}
	// The server has no user quotas: there is no quota on the file system of the websites.
	if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.HasPrefix(c, "setquota") && !strings.HasSuffix(c, " "+k.Dir) }) {
		t.Errorf("a quota that is not in the image: %q", f.Calls)
	}
}

// A website with a disk image on a server with user quotas gets the files limit in the image,
// and keeps its user quota on the file system of the websites.
func TestTheFilesLimitIsInTheImageAlsoWithUserQuotas(t *testing.T) {
	d, f := siteDiskDeps(t)
	newSite(t, d, 5<<30)
	k := d.siteDisk(siteUser)
	both(d, func(d *Deps) { d.QuotaMount = "/srv" })
	f.Calls = nil
	l := &agentv1.Limits{Vcpus: 1, MemoryBytes: 1 << 30, Processes: 100, DiskBytes: 5 << 30, Inodes: 100000}
	if err := run(t)(d.SetLimits(&agentv1.SetLimitsRequest{JobId: jobID2, WebsiteId: websiteID, Limits: l})); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"setquota --user acme_x7k2 0 0 95000 100000 " + k.Dir, "setquota --user acme_x7k2 4980736 5242880 95000 100000 /srv"} {
		if !f.Called(want) {
			t.Errorf("no %q: %q", want, f.Calls)
		}
	}
}

// A larger disk image has more inodes. The next report reads the image again, and does not
// compare the new files limit with the inodes of the image from before the change.
func TestTheReportReadsTheInodesOfTheImageAfterANewDiskLimit(t *testing.T) {
	d, f := siteDiskDeps(t)
	f.Rules = []execx.Rule{{Prefix: "tune2fs -l", Output: imageInfo(1310720)}}
	newSite(t, d, 5<<30)
	if u := usageOf(t, d); !slices.Equal(u.LimitsNotApplied, []string{}) {
		t.Fatalf("limits not applied = %q", u.LimitsNotApplied)
	}
	k := d.siteDisk(siteUser)
	f.Rules = []execx.Rule{
		{Prefix: "findmnt --noheadings --output SOURCE --mountpoint " + k.Dir, Output: "/dev/loop7\n"},
		{Prefix: "tune2fs -l", Output: imageInfo(5242880)},
	}
	if err := setDisk(d, t, jobID2, 20<<30); err != nil {
		t.Fatal(err)
	}
	if u := usageOf(t, d); !slices.Equal(u.LimitsNotApplied, []string{}) {
		t.Errorf("limits not applied after the change = %q", u.LimitsNotApplied)
	}
}

// The worker gives the root helper only the Unix user of a website. The helper sets the files
// limit on the mount point of the disk image of that user, and only when it is a mount point.
func TestTheHelperSetsTheFilesLimitOnlyInTheImageOfTheUser(t *testing.T) {
	d, f := boundary(t)
	both(d, func(d *Deps) {
		os.WriteFile(d.LoopControl, nil, 0o600)
		d.IsMountPoint = mountedImages(d)
	})
	os.MkdirAll(d.Host.SitesDir, 0o711)
	root := rootOf(d)
	if err := root.ensureSiteDisk(context.Background(), "acme_x7k2", 5<<30, 0); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	call := func(user string, bytes, inodes int64) error {
		return d.Gate.Call(context.Background(), opSiteInodes, quotaIn{User: user, Bytes: bytes, Inodes: inodes}, nil)
	}
	if err := call("acme_x7k2", 5<<30, 70000); err != nil {
		t.Fatal(err)
	}
	if want := []string{"setquota --user acme_x7k2 0 0 66500 70000 " + root.Host.SiteRoot("acme_x7k2")}; !slices.Equal(f.Calls, want) {
		t.Errorf("calls = %q, want %q", f.Calls, want)
	}
	// A different website user, a user of an administrator, root, a user that is not there,
	// a name that is not a Unix user, and a negative limit.
	f.Calls = nil
	for _, c := range []struct {
		user   string
		inodes int64
	}{{"admin_ab12", 1}, {"root", 1}, {"cf-agent", 1}, {"nobody_x1y2", 1}, {"../acme_x7k2", 1}, {"acme_x7k2", -1}} {
		if err := call(c.user, 5<<30, c.inodes); err == nil {
			t.Errorf("%s %d: the helper accepted it", c.user, c.inodes)
		}
	}
	// A website with a directory has no image: its files limit is in its user quota.
	if err := call("bolt_k3m9", 5<<30, 1); err != nil {
		t.Errorf("a website with a directory: %v", err)
	}
	if len(f.Calls) != 0 {
		t.Errorf("calls = %q", f.Calls)
	}
	// An image that is not mounted: a quota there would be on the file system of the host.
	both(d, func(d *Deps) { d.IsMountPoint = func(string) bool { return false } })
	if err := call("acme_x7k2", 5<<30, 1); err == nil || !strings.Contains(err.Error(), "is not mounted") || f.Called("setquota") {
		t.Errorf("an image that is not mounted: %v %q", err, f.Calls)
	}
}

// The I/O of a website with a disk image goes to the loop device of the image. Its I/O
// limits name the mount point of the image, and the policy of the root helper accepts them.
func TestTheIOLimitsOfADiskImageNameItsMountPoint(t *testing.T) {
	d, f := siteDiskDeps(t)
	both(d, func(d *Deps) { d.BlockDevice = "/dev/vda" })
	newSite(t, d, 5<<30)
	root := d.Host.SiteRoot(siteUser)
	f.Calls = nil
	l := &agentv1.Limits{Vcpus: 1, MemoryBytes: 1 << 30, Processes: 100, DiskBytes: 5 << 30, DiskIoBytesPerSecond: 10 << 20, DiskIops: 400}
	if err := run(t)(d.SetLimits(&agentv1.SetLimitsRequest{JobId: jobID2, WebsiteId: websiteID, Limits: l})); err != nil {
		t.Fatal(err)
	}
	want := siteService + "set-property --runtime cf-acme_x7k2.service CPUQuota=100% MemoryMax=1073741824 MemorySwapMax=0 TasksMax=100 " +
		"IOReadBandwidthMax=" + root + " 10485760 IOWriteBandwidthMax=" + root + " 10485760 IOReadIOPSMax=" + root + " 400 IOWriteIOPSMax=" + root + " 400"
	if !f.Called(want) {
		t.Errorf("no I/O limits on the mount point: %q", f.Calls)
	}
	unit, err := os.ReadFile(d.Host.UnitRoot + "/20001/cf-acme_x7k2.container")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(unit), "IOReadIOPSMax="+root+" 400\n") {
		t.Errorf("the unit has no I/O limit on the mount point:\n%s", unit)
	}
}

// A website with a directory has the I/O limits on the disk of the directory of the websites.
// With no disk, it has no I/O limits.
func TestTheIOLimitsOfADirectoryNameTheDisk(t *testing.T) {
	d, f, _ := deps(t)
	both(d, func(d *Deps) { d.BlockDevice = "/dev/vda" })
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: allLimits(0, 0)})); err != nil {
		t.Fatal(err)
	}
	unit, _ := os.ReadFile(d.Host.UnitRoot + "/20001/cf-acme_x7k2.container")
	if !strings.Contains(string(unit), "IOReadBandwidthMax=/dev/vda 20971520\n") || !strings.Contains(string(unit), "IOWriteIOPSMax=/dev/vda 500\n") {
		t.Errorf("unit:\n%s", unit)
	}
	both(d, func(d *Deps) { d.BlockDevice = "" })
	f.Calls = nil
	l := &agentv1.Limits{Vcpus: 1, MemoryBytes: 1 << 30, Processes: 100, DiskIoBytesPerSecond: 10 << 20, DiskIops: 400}
	if err := run(t)(d.SetLimits(&agentv1.SetLimitsRequest{JobId: jobID2, WebsiteId: websiteID, Limits: l})); err != nil {
		t.Fatal(err)
	}
	if !f.Called(siteService+"set-property --runtime cf-acme_x7k2.service CPUQuota=100% MemoryMax=1073741824 MemorySwapMax=0 TasksMax=100") || slices.ContainsFunc(f.Calls, func(c string) bool { return strings.Contains(c, "IORead") }) {
		t.Errorf("calls = %q", f.Calls)
	}
}

// The directory of the websites moved to a disk. At its start, the agent writes the unit of a
// website with a directory again, and the website gets its I/O limits with no restart. The
// next start changes nothing.
func TestTheStartGivesTheIOLimitsOfANewDisk(t *testing.T) {
	d, f, _ := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: allLimits(0, 0)})); err != nil {
		t.Fatal(err)
	}
	path := d.Host.UnitRoot + "/20001/cf-acme_x7k2.container"
	if unit, _ := os.ReadFile(path); strings.Contains(string(unit), "IORead") {
		t.Fatalf("I/O limits with no disk:\n%s", unit)
	}
	both(d, func(d *Deps) { d.BlockDevice = "/dev/vda" })
	f.Calls = nil
	if err := d.ApplyIOLimits(context.Background()); err != nil {
		t.Fatal(err)
	}
	if unit, _ := os.ReadFile(path); !strings.Contains(string(unit), "IOReadBandwidthMax=/dev/vda 20971520\n") || !strings.Contains(string(unit), "IOWriteIOPSMax=/dev/vda 500\n") {
		t.Errorf("unit:\n%s", unit)
	}
	set := slices.IndexFunc(f.Calls, func(c string) bool {
		return strings.HasPrefix(c, siteService+"set-property --runtime cf-acme_x7k2.service ") && strings.Contains(c, " IOReadBandwidthMax=/dev/vda 20971520 ") && strings.HasSuffix(c, " IOWriteIOPSMax=/dev/vda 500")
	})
	if !f.Called(siteService+"daemon-reload") || set < 0 || slices.ContainsFunc(f.Calls, func(c string) bool { return strings.Contains(c, " restart ") }) {
		t.Errorf("calls = %q", f.Calls)
	}

	f.Calls = nil
	if err := d.ApplyIOLimits(context.Background()); err != nil {
		t.Fatal(err)
	}
	if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.HasPrefix(c, siteService) }) {
		t.Errorf("a second start changed the website: %q", f.Calls)
	}
}

// A stopped website gets the new unit at its next start. The agent does not change its service.
func TestTheStartGivesAStoppedWebsiteTheIOLimitsInItsUnit(t *testing.T) {
	d, f, _ := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: allLimits(0, 0)})); err != nil {
		t.Fatal(err)
	}
	site, err := d.State.Get(websiteID)
	if err != nil || site == nil {
		t.Fatal(site, err)
	}
	site.Stopped = true
	if err := d.State.Put(site); err != nil {
		t.Fatal(err)
	}
	both(d, func(d *Deps) { d.BlockDevice = "/dev/vda" })
	f.Calls = nil
	if err := d.ApplyIOLimits(context.Background()); err != nil {
		t.Fatal(err)
	}
	if unit, _ := os.ReadFile(d.Host.UnitRoot + "/20001/cf-acme_x7k2.container"); !strings.Contains(string(unit), "IOReadIOPSMax=/dev/vda 500\n") {
		t.Errorf("unit:\n%s", unit)
	}
	if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.Contains(c, "set-property") }) {
		t.Errorf("calls = %q", f.Calls)
	}
}

// The policy of the root helper accepts an I/O limit on a device node, or on the mount point
// of the disk image of the same website user. It refuses each other path.
func TestThePolicyAcceptsOnlyTheMountPointOfTheSameUser(t *testing.T) {
	d, _ := boundary(t)
	root := rootOf(d)
	own, other := root.Host.SiteRoot("acme_x7k2"), root.Host.SiteRoot("bolt_k3m9")
	allow := func(property string) error {
		return root.Allow(gate.Command{Argv: []string{"systemctl", "--user", "--machine=acme_x7k2@", "set-property", "--runtime", "cf-acme_x7k2.service", "CPUQuota=100%", property}})
	}
	for _, p := range []string{
		"IOReadBandwidthMax=/dev/vda 1000",
		"IOWriteIOPSMax=/dev/mapper/vg-sites 400",
		"IOReadIOPSMax=" + own + " 400",
		"IOWriteBandwidthMax=" + own + " 1000",
	} {
		if err := allow(p); err != nil {
			t.Errorf("%s: %v", p, err)
		}
	}
	for _, p := range []string{
		"IOReadIOPSMax=" + other + " 400",
		"IOReadIOPSMax=" + own + "/.. 400",
		"IOReadIOPSMax=" + own + "/app 400",
		"IOReadIOPSMax=" + root.Host.SitesDir + " 400",
		"IOReadBandwidthMax=/dev/../etc/shadow 1000",
		"IOReadBandwidthMax=/dev/./vda 1000",
		"IOReadBandwidthMax=/etc/shadow 1000",
		"IOReadBandwidthMax=vda 1000",
		"IOReadBandwidthMax=/dev/vda",
		"IOReadBandwidthMax=/dev/vda 1000 2000",
		"IODeviceWeight=/dev/vda 1000",
	} {
		if err := allow(p); err == nil {
			t.Errorf("%s: the policy accepted it", p)
		}
	}
}

// The report gives, for each website, the limits that the server does not apply now.
func TestTheReportGivesTheLimitsThatAreNotApplied(t *testing.T) {
	for _, c := range []struct {
		name string
		// quotas is a server with user quotas, device a server with a block device for the
		// directory of the websites, and loop a server with loop devices. inodes is the number
		// of inodes of a disk image.
		quotas, device, loop bool
		inodes               int64
		website              *agentv1.Website
		want                 []string
	}{
		{name: "a directory with no quotas and no device", website: allLimits(5<<30, 0), want: []string{"diskBytes", "diskIoBytesPerSecond", "diskIops", "inodes"}},
		{name: "a directory with a files limit only", website: allLimits(0, 1000), want: []string{"diskIoBytesPerSecond", "diskIops", "inodes"}},
		{name: "a directory with quotas and a device", quotas: true, device: true, website: allLimits(5<<30, 0), want: []string{}},
		{name: "a directory with quotas and no device", quotas: true, website: allLimits(5<<30, 0), want: []string{"diskIoBytesPerSecond", "diskIops"}},
		{name: "a directory with a device and no quotas", device: true, website: allLimits(5<<30, 0), want: []string{"diskBytes", "inodes"}},
		{name: "an image with no device", loop: true, inodes: 1310720, website: allLimits(5<<30, 0), want: []string{}},
		{name: "an image with fewer inodes than the files limit", loop: true, inodes: 1310720, website: allLimits(5<<30, 2000000), want: []string{"inodes"}},
		{name: "a small image", loop: true, inodes: 25600, website: allLimits(100<<20, 0), want: []string{"inodes"}},
		{name: "no limits", website: limited(0), want: []string{}},
	} {
		t.Run(c.name, func(t *testing.T) {
			d, f := siteDiskDeps(t)
			if !c.loop {
				os.Remove(d.LoopControl)
			}
			both(d, func(d *Deps) {
				if c.quotas {
					d.QuotaMount = "/srv"
				}
				if c.device {
					d.BlockDevice = "/dev/vda"
				}
			})
			f.Rules = []execx.Rule{{Prefix: "tune2fs -l", Output: imageInfo(c.inodes)}}
			if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: c.website})); err != nil {
				t.Fatal(err)
			}
			u := usageOf(t, d)
			if !slices.Equal(u.LimitsNotApplied, c.want) {
				t.Errorf("limits not applied = %q, want %q", u.LimitsNotApplied, c.want)
			}
			// The list is in the JSON also when it is empty.
			b, _ := json.Marshal(u)
			want, _ := json.Marshal(c.want)
			if !strings.Contains(string(b), `"limitsNotApplied":`+string(want)) {
				t.Errorf("JSON = %s", b)
			}
		})
	}
}

// The part "disk-io-limits" of the report tells the administrator when a website does not
// get its disk speed and disk operations limits, and why.
func TestTheDiskIOLimitsPart(t *testing.T) {
	// A disk for the directory of the websites: each website gets the limits.
	d, _ := siteDiskDeps(t)
	both(d, func(d *Deps) { d.BlockDevice = "/dev/vda" })
	if p := servicePart(t, d, "disk-io-limits"); p != (panel.Service{Name: "disk-io-limits", State: "running", Optional: true}) {
		t.Errorf("part = %+v", p)
	}

	// No disk, but each new website gets a disk image.
	d, _ = siteDiskDeps(t)
	if p := servicePart(t, d, "disk-io-limits"); p.State != "running" {
		t.Errorf("part = %+v", p)
	}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: allLimits(5<<30, 0)})); err != nil {
		t.Fatal(err)
	}
	if p := servicePart(t, d, "disk-io-limits"); p.State != "running" {
		t.Errorf("part with a disk image = %+v", p)
	}

	// A website with a directory and no disk.
	d, _ = siteDiskDeps(t)
	os.Remove(d.LoopControl)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: allLimits(5<<30, 0)})); err != nil {
		t.Fatal(err)
	}
	p := servicePart(t, d, "disk-io-limits")
	if p.State != "stopped" || !p.Optional || !strings.Contains(p.Detail, "not on a block device") || !strings.Contains(p.Detail, "no disk image: 1 of 1") || !strings.Contains(p.Detail, "installation guide") {
		t.Errorf("part = %+v", p)
	}

	// No website yet, but a new website gets no disk image and no disk.
	d, _ = siteDiskDeps(t)
	os.Remove(d.LoopControl)
	if p := servicePart(t, d, "disk-io-limits"); p.State != "stopped" || !strings.Contains(p.Detail, "A new website gets no disk image") {
		t.Errorf("part = %+v", p)
	}
	both(d, func(d *Deps) { d.BlockDevice = "/dev/vda" })
	if p := servicePart(t, d, "disk-io-limits"); p.State != "running" {
		t.Errorf("part = %+v", p)
	}
}
