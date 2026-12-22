package quadlet

import (
	"net"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"testing"
)

func website() Website {
	return Website{
		ID: "01JBQ3Z5K8N6T4W2X9Y7R5P3M1", Name: "acme.example", UnixUser: "acme_x7k2",
		Image: "ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1@sha256:abc", Port: 20001,
		SiteDir: "/srv/cloudfactory/sites/acme_x7k2/app", IniFile: "/srv/cloudfactory/sites/acme_x7k2/php.ini",
		Runtime: "frankenphp", Limits: Limits{VCPUs: 1.5, MemoryBytes: 1 << 30, Processes: 100},
		Gvisor:          Runtime{RunscPath: "/usr/local/bin/runsc", Platform: "systrap"},
		DatabaseAddress: "169.254.80.2",
	}
}

func TestContainerUnitUsesGvisorAndNoHostNetwork(t *testing.T) {
	u := ContainerUnit(website())
	for _, want := range []string{
		"GlobalArgs=--runtime=/usr/local/bin/runsc --runtime-flag=platform=systrap --runtime-flag=network=sandbox --runtime-flag=ignore-cgroups",
		"Network=pasta",
		"PublishPort=169.254.77.1:20001:8080",
		"AddHost=mariadb.internal:169.254.80.2",
		"NoNewPrivileges=true",
		"DropCapability=all",
		// The limits are on the cgroup of the service, because runsc ignores cgroups.
		"CPUQuota=150%",
		"MemoryMax=1073741824",
		"MemorySwapMax=0",
		"TasksMax=100",
		"Pull=never",
	} {
		if !strings.Contains(u, want+"\n") {
			t.Errorf("unit does not contain %q:\n%s", want, u)
		}
	}
	if strings.Contains(u, "Network=host") || strings.Contains(u, "AddCapability") || strings.Contains(u, "FRANKENPHP_CONFIG") ||
		strings.Contains(u, "PodmanArgs") || strings.Contains(u, "PidsLimit") {
		t.Errorf("unexpected setting:\n%s", u)
	}
}

func TestWorkerModeAndApache(t *testing.T) {
	w := website()
	w.WorkerMode = true
	if !strings.Contains(ContainerUnit(w), "Environment=\"FRANKENPHP_CONFIG=worker /app/public/index.php 10\"\n") {
		t.Error("worker mode is not on")
	}
	w.Runtime = "apache-php-fpm"
	u := ContainerUnit(w)
	// Audit batch 2: Apache and PHP-FPM run as the website user and need no capabilities.
	if strings.Contains(u, "FRANKENPHP_CONFIG") || strings.Contains(u, "AddCapability") {
		t.Errorf("apache unit:\n%s", u)
	}
}

func TestDiskLimitNeedsADevice(t *testing.T) {
	w := website()
	w.Limits.DiskIOBytesPerSecond = 1000
	if strings.Contains(ContainerUnit(w), "BandwidthMax") {
		t.Error("I/O limit with no device")
	}
	w.Limits.Device = "/dev/vda"
	u := ContainerUnit(w)
	if !strings.Contains(u, "IOReadBandwidthMax=/dev/vda 1000\n") || !strings.Contains(u, "IOWriteBandwidthMax=/dev/vda 1000\n") {
		t.Errorf("no I/O limit:\n%s", u)
	}
}

// The limit of the disk operations of each second (IOPS) also needs the disk.
func TestIOPSLimitNeedsADevice(t *testing.T) {
	w := website()
	w.Limits.DiskIOPS = 500
	if strings.Contains(ContainerUnit(w), "IOPSMax") {
		t.Error("IOPS limit with no device")
	}
	w.Limits.Device = "/dev/vda"
	u := ContainerUnit(w)
	if !strings.Contains(u, "IOReadIOPSMax=/dev/vda 500\n") || !strings.Contains(u, "IOWriteIOPSMax=/dev/vda 500\n") {
		t.Errorf("no IOPS limit:\n%s", u)
	}
	w.Limits.DiskIOPS = 0
	if strings.Contains(ContainerUnit(w), "IOPSMax") {
		t.Error("IOPS limit of 0")
	}
}

// A website with a disk image has the mount point of the image as the device of its I/O
// limits. systemd finds the loop device of the image.
func TestIOLimitsOnAPath(t *testing.T) {
	root := "/srv/cloudfactory/sites/acme_x7k2"
	got := LimitProperties(Limits{VCPUs: 1, MemoryBytes: 1 << 30, Processes: 50, DiskIOBytesPerSecond: 10 << 20, DiskIOPS: 400, Device: root})
	want := []string{
		"CPUQuota=100%", "MemoryMax=1073741824", "MemorySwapMax=0", "TasksMax=50",
		"IOReadBandwidthMax=" + root + " 10485760", "IOWriteBandwidthMax=" + root + " 10485760",
		"IOReadIOPSMax=" + root + " 400", "IOWriteIOPSMax=" + root + " 400",
	}
	if !slices.Equal(got, want) {
		t.Errorf("properties = %q, want %q", got, want)
	}
	w := website()
	w.Limits = Limits{VCPUs: 1, MemoryBytes: 1 << 30, Processes: 50, DiskIOPS: 400, Device: root}
	if u := ContainerUnit(w); !strings.Contains(u, "\nIOReadIOPSMax="+root+" 400\nIOWriteIOPSMax="+root+" 400\n") {
		t.Errorf("no IOPS limit on the path:\n%s", u)
	}
}

// CF-04 and CF-13: the edge proxy cannot read the files of the websites, and its admin API is a
// Unix socket, not a port.
func TestEdgeUnitHasNoSitesAndNoAdminPort(t *testing.T) {
	u := EdgeUnit(Edge{Image: "ghcr.io/cloudfactory/edge:2.10", DataDir: "/var/lib/cloudfactory", Gvisor: Runtime{"/usr/local/bin/runsc", "kvm"}, HTTPPort: 8080, HTTPSPort: 8443})
	for _, want := range []string{"Volume=/var/lib/cloudfactory/caddy-admin:/run/caddy-admin:Z", "--runtime-flag=host-uds=create", "--runtime-flag=platform=kvm"} {
		if !strings.Contains(u, want) {
			t.Errorf("edge unit does not contain %q", want)
		}
	}
	for _, bad := range []string{"/srv/sites", "keep-groups", "2019", "CADDY_ADMIN"} {
		if strings.Contains(u, bad) {
			t.Errorf("edge unit contains %q:\n%s", bad, u)
		}
	}
}

func TestPanelUnits(t *testing.T) {
	units := PanelUnits(Panel{Registry: "ghcr.io/cloudfactory", Version: "0.1.0", Domain: "panel.example.com", DataDir: "/var/lib/cloudfactory/panel", Gvisor: Runtime{"/usr/local/bin/runsc", "systrap"},
		APIPort: PanelAPIPort, WebPort: PanelWebPort, AgentPort: PanelAgentPort, DatabasePort: PanelDatabasePort, TerminalPort: PanelTerminalPort})
	if len(units) != 6 {
		t.Fatalf("units = %d", len(units))
	}
	// The terminal relay is in the image of the API. It has the key of the API for the tickets,
	// and no database.
	relay := units["cf-panel-terminal.container"]
	for _, want := range []string{"Image=ghcr.io/cloudfactory/panel-api:0.1.0\n", "Exec=cf-terminal-relay --listen :8090\n", "PublishPort=169.254.77.1:19082:8090\n",
		"EnvironmentFile=/var/lib/cloudfactory/panel/panel.env\n", "ReadOnly=true\n", "DropCapability=all\n"} {
		if !strings.Contains(relay, want) {
			t.Errorf("the relay unit does not contain %q:\n%s", want, relay)
		}
	}
	if strings.Contains(relay, "DB_") || strings.Contains(relay, "db.env") {
		t.Errorf("the relay has the database settings:\n%s", relay)
	}
	if !strings.Contains(units["cf-panel-queue.container"], "Exec=php artisan queue:work --queue=default,notifications ") || !strings.Contains(units["cf-panel-api.container"], "--runtime=/usr/local/bin/runsc") ||
		!strings.Contains(units["cf-panel-scheduler.container"], "Exec=php artisan schedule:work") ||
		!strings.Contains(units["cf-panel-scheduler.container"], "Volume=/etc/cloudfactory/cosign.pub:/run/cloudfactory/cosign.pub:ro") {
		t.Error(units)
	}
	// The edge proxy uses the HTTP port of the API. The agent on the panel server uses the
	// HTTPS port. The two ports are only on the service address.
	for _, want := range []string{"PublishPort=169.254.77.1:19080:8080\n", "PublishPort=169.254.77.1:19443:8443\n"} {
		if !strings.Contains(units["cf-panel-api.container"], want) {
			t.Errorf("the API unit does not contain %q:\n%s", want, units["cf-panel-api.container"])
		}
	}
	for _, name := range []string{"cf-panel-queue.container", "cf-panel-scheduler.container"} {
		if strings.Contains(units[name], "PublishPort") {
			t.Errorf("%s publishes a port", name)
		}
	}
	// The API receives the parts of an account export, and the queue and the scheduler
	// complete and remove them. Thus the three containers use the same directory.
	for _, name := range []string{"cf-panel-api.container", "cf-panel-queue.container", "cf-panel-scheduler.container"} {
		if !strings.Contains(units[name], "Environment=CF_EXPORT_PATH=/data/exports\n") || !strings.Contains(units[name], "Volume=/var/lib/cloudfactory/panel:/data:Z\n") {
			t.Errorf("%s does not have the directory of the exports", name)
		}
	}
}

// Audit findings B4 and R4: gVisor keeps a file lock in one sandbox, so three containers cannot
// share one SQLite file. The panel uses PostgreSQL in its own container.
func TestThePanelUsesPostgreSQL(t *testing.T) {
	units := PanelUnits(Panel{Registry: "ghcr.io/cloudfactory", Version: "0.1.0", Domain: "panel.example.com", DataDir: "/var/lib/cloudfactory/panel", Gvisor: Runtime{"/usr/local/bin/runsc", "systrap"},
		APIPort: PanelAPIPort, WebPort: PanelWebPort, AgentPort: PanelAgentPort, DatabasePort: PanelDatabasePort})
	db := units["cf-panel-db.container"]
	for _, want := range []string{
		"ContainerName=cf-panel-db\n",
		"Image=ghcr.io/cloudfactory/postgresql:0.1.0\n",
		"Pull=never\n",
		"--runtime=/usr/local/bin/runsc",
		// Only on the service address, and not on the port of the databases of the websites.
		"PublishPort=169.254.77.1:19432:5432\n",
		"Volume=/var/lib/cloudfactory/panel/db:/var/lib/postgresql/data:Z\n",
		"EnvironmentFile=/var/lib/cloudfactory/panel/db.env\n",
		"--auth-host=scram-sha-256",
		"DropCapability=all\n",
		"NoNewPrivileges=true\n",
		"Restart=always\n",
	} {
		if !strings.Contains(db, want) {
			t.Errorf("the database unit does not contain %q:\n%s", want, db)
		}
	}
	for _, name := range []string{"cf-panel-api.container", "cf-panel-queue.container", "cf-panel-scheduler.container"} {
		u := units[name]
		for _, want := range []string{
			"Environment=DB_CONNECTION=pgsql\n",
			"Environment=DB_HOST=169.254.77.1\n",
			"Environment=DB_PORT=19432\n",
			"Environment=DB_DATABASE=cloudfactory\n",
			"Environment=DB_USERNAME=cloudfactory\n",
			"EnvironmentFile=/var/lib/cloudfactory/panel/db.env\n",
			"After=cf-panel-db.service",
			"Wants=cf-panel-db.service",
			"RestartSec=5\n",
		} {
			if !strings.Contains(u, want) {
				t.Errorf("%s does not contain %q:\n%s", name, want, u)
			}
		}
		if strings.Contains(u, "sqlite") {
			t.Errorf("%s uses SQLite:\n%s", name, u)
		}
	}
	// The API makes the tables. The queue worker and the scheduler start after it.
	for _, name := range []string{"cf-panel-queue.container", "cf-panel-scheduler.container"} {
		if !strings.Contains(units[name], "After=cf-panel-db.service cf-panel-api.service\n") {
			t.Errorf("%s does not start after the API:\n%s", name, units[name])
		}
	}
	if strings.Contains(units["cf-panel-web.container"], "DB_") || strings.Contains(units["cf-panel-web.container"], "db.env") {
		t.Errorf("the web UI has the database settings:\n%s", units["cf-panel-web.container"])
	}
}

// Audit batch 2, finding 3: the edge and the panel reach the ports on the host loopback address
// through an address that pasta maps.
func TestEdgeAndPanelMapTheHostLoopback(t *testing.T) {
	units := PanelUnits(Panel{Registry: "r", Version: "1"})
	// The database of the panel does not connect to the host.
	if db := units[PanelDatabaseContainer+".container"]; !strings.Contains(db, "Network=pasta\n") {
		t.Errorf("database:\n%s", db)
	}
	delete(units, PanelDatabaseContainer+".container")
	units["edge"] = EdgeUnit(Edge{Image: "e", HTTPPort: 8080, HTTPSPort: 8443})
	for name, u := range units {
		if !strings.Contains(u, "Network=pasta:--map-host-loopback=169.254.1.3\n") || strings.Contains(u, "--map-gw") {
			t.Errorf("%s:\n%s", name, u)
		}
	}
}

func TestPHPVersionsCompareAsNumbers(t *testing.T) {
	for v, want := range map[string]bool{"8.4": false, "8.5": true, "8.10": true, "9.0": true, "10.1": true, "7.4": false, "x": false} {
		if got := phpAtLeast(v, 8, 5); got != want {
			t.Errorf("phpAtLeast(%q) = %v", v, got)
		}
	}
}

// Spec section 10: one SFTP container in gVisor serves all websites. Root runs it, so that each
// session can change to the Unix user of its website, with only the capabilities that sshd needs.
func TestSftpUnit(t *testing.T) {
	u := SftpUnit(Sftp{
		Image: "ghcr.io/cloudfactory/sftp:0.2.0", Port: 2222, SitesDir: "/srv/cloudfactory/sites",
		KeysDir: "/etc/cloudfactory/sftp", UsersDir: "/etc/cloudfactory/sftp-users", HostKeysDir: "/var/lib/cloudfactory/sftp-host-keys",
		SSHSocketDir: "/run/cloudfactory-ssh", Gvisor: Runtime{RunscPath: "/usr/local/bin/runsc", Platform: "systrap"},
	})
	for _, want := range []string{
		"ContainerName=cf-sftp",
		"Pull=never",
		// gVisor keeps no file of a website open after a session closes it. The SSH relay
		// can connect to a socket of the host, but not make one.
		"GlobalArgs=--runtime=/usr/local/bin/runsc --runtime-flag=platform=systrap --runtime-flag=network=sandbox --runtime-flag=ignore-cgroups --runtime-flag=dcache=0 --runtime-flag=host-uds=open",
		"Network=bridge",
		"After=nftables.service",
		"PartOf=nftables.service",
		"PublishPort=2222:2200",
		// The container gets the disk image of a website that the server mounts later.
		"Volume=/srv/cloudfactory/sites:/srv/cloudfactory/sites:rslave",
		"Volume=/etc/cloudfactory/sftp:/etc/cloudfactory/sftp:ro",
		"Volume=/etc/cloudfactory/sftp-users:/var/lib/extrausers:ro",
		"Volume=/var/lib/cloudfactory/sftp-host-keys:/etc/ssh/keys",
		// The sockets of the SSH relay, read-only, and their directory at boot.
		"Volume=/run/cloudfactory-ssh:/srv/cf-shell/sock:ro",
		"ExecStartPre=/usr/bin/install -d -m 0711 /run/cloudfactory-ssh",
		"NoNewPrivileges=true",
		"DropCapability=all",
		// CHOWN: sshd gives the terminal of an SSH shell session to the website user.
		"AddCapability=CHOWN SYS_CHROOT SETUID SETGID KILL",
		"ReadOnly=true",
		"WantedBy=multi-user.target",
		"MemoryMax=512M",
		"MemorySwapMax=0",
		"TasksMax=2048",
	} {
		if !strings.Contains(u, want+"\n") {
			t.Errorf("unit does not contain %q:\n%s", want, u)
		}
	}
	// The home directories hold the Podman storage of each user. The container must not see them,
	// and a new SELinux label on the website files would stop the website containers.
	if strings.Contains(u, "homes") || strings.Contains(u, ":Z") || strings.Contains(u, "Network=host") || strings.Contains(u, "DAC_OVERRIDE") {
		t.Errorf("unexpected setting:\n%s", u)
	}
	// Audit finding B3: root runs this container, and Podman refuses the pasta network for root.
	if strings.Contains(u, "Network=pasta") {
		t.Errorf("the SFTP unit uses the pasta network:\n%s", u)
	}
	if !strings.Contains(SftpUnit(Sftp{Image: "x"}), "PublishPort=2200:2200\n") {
		t.Error("the default SFTP port is not 2200")
	}
	// host-uds=create or all would let the container make sockets in the mounts.
	if strings.Contains(u, "host-uds=create") || strings.Contains(u, "host-uds=all") || !strings.Contains(SftpUnit(Sftp{Image: "x"}), "Volume="+SSHSocketDir+":/srv/cf-shell/sock:ro\n") {
		t.Errorf("the sockets of the SSH relay:\n%s", u)
	}
}

// runsc writes /sys/fs/cgroup/cgroup.subtree_control when it makes a cgroup, and a rootless
// Podman user cannot. Each gVisor unit ignores cgroups, and no unit gives limits to Podman,
// because runsc would ignore them.
func TestEachGvisorUnitIgnoresCgroups(t *testing.T) {
	gv := Runtime{RunscPath: "/usr/local/bin/runsc", Platform: "systrap"}
	units := map[string]string{
		"website": ContainerUnit(website()),
		"sftp":    SftpUnit(Sftp{Image: "sftp", Gvisor: gv}),
		"edge":    EdgeUnit(Edge{Gvisor: gv}),
		"mariadb": DatabaseUnit(Database{Engine: "mariadb", Gvisor: gv}),
		"pgsql":   DatabaseUnit(Database{Engine: "postgresql", Gvisor: gv}),
		"valkey":  DatabaseUnit(Database{Engine: "valkey", Gvisor: gv}),
	}
	for name, u := range PanelUnits(Panel{Registry: "ghcr.io/itbm-labs", Version: "0.1.7", DataDir: "/var/lib/cloudfactory/panel", Gvisor: gv}) {
		units[name] = u
	}
	for name, u := range units {
		if !strings.Contains(u, "--runtime-flag=ignore-cgroups") {
			t.Errorf("%s does not ignore cgroups:\n%s", name, u)
		}
		if strings.Contains(u, "PidsLimit") || strings.Contains(u, "--memory") || strings.Contains(u, "--cpus") {
			t.Errorf("%s gives limits to Podman:\n%s", name, u)
		}
	}
}

// A database server of a customer has its own name, port, labels and limits, on the address of
// its customer. It runs as the database user of the image, with no capabilities.
func TestDatabaseUnitOfADatabaseServer(t *testing.T) {
	gv := Runtime{RunscPath: "/usr/local/bin/runsc", Platform: "systrap"}
	id, customer := "01jbq3z5k8n6t4w2x9y7r5p3d1", "01jbq3z5k8n6t4w2x9y7r5p3c1"
	ports := map[string]string{"mariadb": "3306", "postgresql": "5432", "valkey": "6379"}
	for engine, port := range ports {
		u := DatabaseUnit(Database{Engine: engine, ID: id, Customer: customer, Address: "169.254.80.2", Gvisor: gv, Image: "image", DataDir: "/data", EnvFile: "/env",
			Limits: Limits{MemoryBytes: 1 << 30, VCPUs: 1.5}})
		for _, want := range []string{
			"ContainerName=cf-" + engine + "-" + id + "\n",
			"PublishPort=169.254.80.2:" + port + ":" + port + "\n",
			"Label=io.cloudfactory.database-server=" + id + "\n",
			"Label=io.cloudfactory.customer=" + customer + "\n",
			// The database server has the time to write its data before it stops.
			"StopTimeout=60\n",
			"[Service]\nRestart=always\nTimeoutStartSec=900\nCPUQuota=150%\nMemoryMax=1073741824\nMemorySwapMax=0\n",
		} {
			if !strings.Contains(u, want) {
				t.Errorf("the %s database server has no %q:\n%s", engine, want, u)
			}
		}
		if strings.Contains(u, ServiceAddress) {
			t.Errorf("the %s database server uses the service address:\n%s", engine, u)
		}
		// A second database server of the engine has the next port on the address. The port
		// in the container does not change.
		first, _ := strconv.Atoi(port)
		second := DatabaseUnit(Database{Engine: engine, ID: id, Customer: customer, Address: "169.254.80.2", Port: first + 1, Gvisor: gv, Image: "image", DataDir: "/data", EnvFile: "/env"})
		if want := "PublishPort=169.254.80.2:" + strconv.Itoa(first+1) + ":" + port + "\n"; !strings.Contains(second, want) {
			t.Errorf("the second %s database server has no %q:\n%s", engine, want, second)
		}
		for _, want := range []string{"DropCapability=all\n", "UserNS=keep-id:uid=999,gid=999\n", "User=999\n", "Group=999\n"} {
			if !strings.Contains(u, want) {
				t.Errorf("the %s database server has no %q:\n%s", engine, want, u)
			}
		}
		if strings.Contains(u, "AddCapability") {
			t.Errorf("the %s database server has a capability:\n%s", engine, u)
		}
	}
}

// systemd must give the user services more time than Podman gives a database server. systemd
// reads the drop-in files of a unit in the sequence of their names, and the last value applies.
// Thus the file of the installer must come after "timeout.conf", the file of Ubuntu.
func TestStopTimes(t *testing.T) {
	b, err := os.ReadFile("../../../install/install.sh")
	if err != nil {
		t.Fatal(err)
	}
	m := regexp.MustCompile(`(?s)/user@\.service\.d/([\w-]+\.conf) <<'UNIT'\n[^\n]*\[Service\]\nTimeoutStopSec=(\d+)\nUNIT`).FindStringSubmatch(string(b))
	if m == nil {
		t.Fatal("the installer does not set the stop time of the user services")
	}
	if seconds, _ := strconv.Atoi(m[2]); seconds <= DatabaseStopSeconds {
		t.Errorf("stop times: database server %d s, user services %d s", DatabaseStopSeconds, seconds)
	}
	if m[1] <= "timeout.conf" {
		t.Errorf("systemd reads %q before timeout.conf", m[1])
	}
}

// Each engine has its own range of ports on the address of a customer.
func TestDatabasePorts(t *testing.T) {
	used := map[int]string{}
	for _, engine := range []string{"mariadb", "postgresql", "valkey"} {
		first := DatabasePort(engine)
		for port := first; port < first+DatabasePorts; port++ {
			if err := CheckDatabasePort(engine, port); err != nil {
				t.Errorf("%s port %d: %v", engine, port, err)
			}
			if other, ok := used[port]; ok {
				t.Errorf("port %d is a port of %s and of %s", port, other, engine)
			}
			used[port] = engine
		}
		for _, port := range []int{0, first - 1, first + DatabasePorts} {
			if err := CheckDatabasePort(engine, port); err == nil {
				t.Errorf("%s port %d: no error", engine, port)
			}
		}
	}
}

// PostgreSQL does not fill a small disk with its write-ahead log.
func TestPostgresWriteAheadLogLimit(t *testing.T) {
	for diskMB, want := range map[int64]int{0: 0, 256: 64, 1024: 128, 5120: 640, 8192: 1024, 102400: 1024} {
		if got := PostgresWALMB(diskMB << 20); got != want {
			t.Errorf("%d MB: %d, want %d", diskMB, got, want)
		}
	}
	d := Database{Engine: "postgresql", ID: "01jbq3z5k8n6t4w2x9y7r5p3d2", DiskBytes: 5 << 30}
	if u := DatabaseUnit(d); !strings.Contains(u, "Exec=postgres -c max_wal_size=640MB -c min_wal_size=32MB\n") {
		t.Errorf("no limit of the write-ahead log:\n%s", u)
	}
	// MariaDB has no such option, and a database server with no disk limit keeps the usual limit.
	d.Engine = "mariadb"
	if u := DatabaseUnit(d); strings.Contains(u, "Exec=") {
		t.Errorf("the MariaDB unit has a command:\n%s", u)
	}
	if u := DatabaseUnit(Database{Engine: "postgresql"}); strings.Contains(u, "Exec=") {
		t.Errorf("the unit with no disk limit has a command:\n%s", u)
	}
}

// The database host names of a website go to the address of its customer.
func TestWebsiteDatabaseAddress(t *testing.T) {
	w := website()
	w.DatabaseAddress = "169.254.80.9"
	u := ContainerUnit(w)
	for _, host := range []string{MariaDBHost, PostgreSQLHost, ValkeyHost} {
		if want := "AddHost=" + host + ":169.254.80.9\n"; !strings.Contains(u, want) {
			t.Errorf("no %q:\n%s", want, u)
		}
	}
	// A website with no record of its customer has no database host names.
	w.DatabaseAddress = ""
	if u = ContainerUnit(w); strings.Contains(u, "AddHost=") {
		t.Errorf("a website with no customer has a database host name:\n%s", u)
	}
}

// Each address number is an address of the database network, and not the address of the host.
func TestDatabaseAddress(t *testing.T) {
	_, network, err := net.ParseCIDR(DatabaseNetwork)
	if err != nil {
		t.Fatal(err)
	}
	seen := map[string]bool{DatabaseClientAddress: true}
	for n := 1; n <= DatabaseAddresses; n++ {
		a, err := DatabaseAddress(n)
		ip := net.ParseIP(a)
		if err != nil || ip == nil || !network.Contains(ip) || seen[a] {
			t.Fatalf("address %d is %q: %v", n, a, err)
		}
		seen[a] = true
	}
	for n, want := range map[int]string{1: "169.254.80.2", 254: "169.254.80.255", 255: "169.254.81.0", DatabaseAddresses: "169.254.95.254"} {
		if a, _ := DatabaseAddress(n); a != want {
			t.Errorf("address %d is %s, not %s", n, a, want)
		}
	}
	for _, n := range []int{0, -1, DatabaseAddresses + 1} {
		if _, err := DatabaseAddress(n); err == nil {
			t.Errorf("address %d: no error", n)
		}
	}
}

func TestTheEnvironmentIsInAFileNotInTheUnit(t *testing.T) {
	for _, runtime := range []string{"frankenphp", "custom", "node"} {
		w := website()
		w.Runtime = runtime
		w.EnvFile = "/home/acme/.config/cloudfactory/env"
		if u := ContainerUnit(w); !strings.Contains(u, "\nEnvironmentFile=/home/acme/.config/cloudfactory/env\n") {
			t.Errorf("%s: the unit has no EnvironmentFile:\n%s", runtime, u)
		}
	}
	if u := ContainerUnit(website()); strings.Contains(u, "EnvironmentFile=") {
		t.Errorf("a website with no variables has an EnvironmentFile:\n%s", u)
	}
}
