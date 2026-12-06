// Package quadlet writes the Podman Quadlet units for websites, the edge proxy, the shared
// services and the panel.
// systemd starts each container. Thus the websites continue to operate when the agent
// or the panel stops (NFR-04).
package quadlet

import (
	"fmt"
	"math"
	"path"
	"strconv"
	"strings"
)

// Header is the first line of each file that the agent writes.
const Header = "# Managed by the Cloudfactory agent. The agent replaces changes to this file.\n"

// Runtime holds the gVisor settings. All containers use gVisor (FR-308). There is no
// setting for a different runtime.
type Runtime struct {
	// RunscPath is the path of the runsc binary, for example "/usr/local/bin/runsc".
	RunscPath string
	// Platform is "systrap" or "kvm" (FR-310).
	Platform string
}

// GlobalArgs are the Podman arguments that select gVisor. The network stack of gVisor
// ("sandbox") is always on (FR-1701). The agent never sets host networking (FR-1702).
//
// runsc does not make a cgroup for the container (ignore-cgroups). runsc makes a cgroup from
// the top of the cgroup tree, and writes cgroup.subtree_control at each level from
// /sys/fs/cgroup. Only root can write /sys/fs/cgroup/cgroup.subtree_control, so no rootless
// container started ("cannot set up cgroup for root: ... permission denied"). Thus the
// sandbox stays in the cgroup of its systemd service, and the limits are properties of the
// service (ServiceLimits). The status report reads the use of each website from the same
// cgroup.
func (r Runtime) GlobalArgs() string {
	return fmt.Sprintf("--runtime=%s --runtime-flag=platform=%s --runtime-flag=network=sandbox --runtime-flag=ignore-cgroups", r.RunscPath, r.Platform)
}

// LimitProperties gives the systemd properties of the cgroup limits (FR-202). systemd sets
// them on the cgroup of the service, which holds the gVisor sandbox. The installer lets the
// user managers use the cpu, io, memory and pids controllers. The values are for a unit file
// and for "systemctl set-property".
//
// The I/O limits name Limits.Device. When it is a path that is not a device node, systemd
// finds the block device of the file system of the path each time that it applies the
// limits: for the mount point of a disk image, that is the loop device of the image, also
// when the image gets a different loop device after a restart of the server.
func LimitProperties(l Limits) []string {
	var props []string
	if l.VCPUs > 0 {
		// One vCPU is 100% of one CPU.
		props = append(props, fmt.Sprintf("CPUQuota=%d%%", int64(math.Round(l.VCPUs*100))))
	}
	if l.MemoryBytes > 0 {
		// The website cannot use swap.
		props = append(props, "MemoryMax="+strconv.FormatInt(l.MemoryBytes, 10), "MemorySwapMax=0")
	}
	if l.Processes > 0 {
		props = append(props, "TasksMax="+strconv.FormatInt(l.Processes, 10))
	}
	if l.DiskIOBytesPerSecond > 0 && l.Device != "" {
		v := l.Device + " " + strconv.FormatInt(l.DiskIOBytesPerSecond, 10)
		props = append(props, "IOReadBandwidthMax="+v, "IOWriteBandwidthMax="+v)
	}
	if l.DiskIOPS > 0 && l.Device != "" {
		v := l.Device + " " + strconv.FormatInt(l.DiskIOPS, 10)
		props = append(props, "IOReadIOPSMax="+v, "IOWriteIOPSMax="+v)
	}
	return props
}

// Limits are the cgroup v2 limits of one website.
type Limits struct {
	VCPUs                float64
	MemoryBytes          int64
	Processes            int64
	DiskIOBytesPerSecond int64
	// DiskIOPS is the limit of the read and of the write operations of each second. 0 means no limit.
	DiskIOPS int64
	// Device is the disk for the I/O limits: a block device, for example "/dev/vda", or a path
	// on the file system of the disk, for example the mount point of the disk image of a
	// website. Empty means no I/O limits.
	Device string
}

// Website is the input for the units of one website.
type Website struct {
	ID         string
	Name       string
	UnixUser   string
	Image      string // with "@sha256:..." when the image has a digest
	Port       int    // the host port on ServiceAddress that the edge proxy uses
	SiteDir    string // the files of the website on the host
	IniFile    string // the generated php.ini on the host
	Runtime    string // a name of Runtimes, for example "frankenphp", "node" or "custom"
	WorkerMode bool
	// PHPWorkers is the largest number of PHP workers of a PHP runtime. 0 means
	// DefaultPHPWorkers.
	PHPWorkers int
	Limits     Limits
	Gvisor     Runtime
	// Suffix makes a second container name for a runtime change with no stop (FR-1108).
	Suffix string
	// DocumentRoot is the directory that the web server serves, for example "/app/public".
	DocumentRoot string
	// ContainerPort is the HTTP port in the container. 0 means 8080. Only a custom image sets it.
	ContainerPort int
	// Command replaces the start command of a custom image or of a worker. Empty means the
	// command of the image.
	Command []string
	// Worker is true for a background worker: the container serves no HTTP, so it has no
	// port on ServiceAddress.
	Worker bool
	// Stopped is true when the owner stopped the website. Then systemd does not start it at boot.
	Stopped bool
	// DatabaseAddress is the address of the database servers of the customer of the website
	// (DatabaseAddress). With no address, the container has no database host names: the agent
	// has no record of the customer of the website.
	DatabaseAddress string
	// HostsFile is the path of the hosts file of the website on the host, or "". With a
	// path, the container has this file as its /etc/hosts, and the file has the database
	// host names.
	HostsFile string
	// EnvFile is the environment file of the container on the host, or "" for a website with
	// no environment variables. Only the Unix user of the website can read it.
	EnvFile string
	// LogFile is the file on the host that gets the output of the container, for the logs in
	// the panel. Empty means that the output goes only to the journal.
	LogFile string
}

// LogFileMax is the largest size of the log file of a website. Podman starts the file again
// at this size.
const LogFileMax = "10mb"

// Database host names in each website container. They point to the address of the database
// servers of the customer of the website. The first database server of an engine has the usual
// port of the engine (DatabasePort), and a second one has the next port (DatabasePorts).
const (
	MariaDBHost    = "mariadb.internal"
	PostgreSQLHost = "postgres.internal"
	ValkeyHost     = "valkey.internal"
)

// AppPort is the port in the container of a Node.js or Python website. The application
// listens on the port in the variable PORT.
const AppPort = 8080

// ContainerName is the name of the Podman container.
func (w Website) ContainerName() string { return "cf-" + w.UnixUser + w.Suffix }

// UnitName is the file name of the container unit.
func (w Website) UnitName() string { return w.ContainerName() + ".container" }

// ServiceName is the systemd service that Quadlet makes from the unit.
func (w Website) ServiceName() string { return w.ContainerName() + ".service" }

// ServiceAddress is the private address on the loopback interface of the host. The website
// and panel containers publish their ports on it, and the edge proxy and the agent connect
// to it. The installer adds it to "lo". The address is link-local, so it
// is never on a real network.
//
// The ports are not on 127.0.0.1, because rootless Podman sends a connection from 127.0.0.1
// to 127.0.0.1 in the network namespace of the container, and gVisor (network=sandbox) does
// not listen there. A connection from ServiceAddress goes through the network device of pasta
// into gVisor. The host firewall lets only root and the edge user connect to the ports of the
// websites and the panel on this address (install.sh).
const ServiceAddress = "169.254.77.1"

// The network of the database servers on the loopback interface of the host. Each customer
// has its own database servers on a server, and they publish their ports on one address of
// this network: the address of the customer. The installer and the agent add
// DatabaseClientAddress to "lo" with the prefix of the network. For the loopback interface,
// the kernel then makes each address of the network a local address, so the agent does not add
// an address for each customer.
//
// The host firewall lets a website connect only to the ports of the database servers of its
// own customer, on the address of its own customer (install.sh, the set database_access).
const (
	DatabaseNetwork = "169.254.80.0/20"
	// DatabaseClientAddress is the source address of each connection to an address of
	// DatabaseNetwork. The database servers see it as the address of each website container.
	// No customer gets this address.
	DatabaseClientAddress = "169.254.80.1"
	// DatabasePrefix is the prefix length of DatabaseNetwork.
	DatabasePrefix = 20
	// DatabaseAddresses is the number of customers of one server that can have database
	// servers: the addresses from 169.254.80.2 to 169.254.95.254.
	DatabaseAddresses = 4093
)

// The stop times when the server stops or starts again. A database server must write its data
// to the disk before it stops. If it gets SIGKILL first, it must repair its data at the next
// start.
const (
	// DatabaseStopSeconds is the time that Podman gives to a database server to stop, before
	// it stops the container with SIGKILL. The default of Podman is 10 seconds.
	DatabaseStopSeconds = 60
	// UserStopSeconds is the time that systemd gives to the services of a Unix user to stop,
	// before it stops all processes of the user with SIGKILL. It must be more than
	// DatabaseStopSeconds. Ubuntu sets 5 seconds (UserStopFile).
	UserStopSeconds = 120
	// UserStopFile is the drop-in file for "user@.service" with UserStopSeconds. systemd
	// reads the drop-in files of a unit in the sequence of their names, and the last value
	// applies. Thus the name must come after "timeout.conf", the file of the systemd package
	// of Ubuntu with "TimeoutStopSec=5".
	UserStopFile = "zz-cloudfactory-stop.conf"
)

// UserStopUnit gives the content of UserStopFile. The installer writes the same lines.
func UserStopUnit() string {
	return "[Service]\nTimeoutStopSec=" + strconv.Itoa(UserStopSeconds) + "\n"
}

// DatabaseAddress gives address number n of DatabaseNetwork for the database servers of a
// customer. n is from 1 to DatabaseAddresses. Address 1 is 169.254.80.2.
func DatabaseAddress(n int) (string, error) {
	if n < 1 || n > DatabaseAddresses {
		return "", fmt.Errorf("quadlet: %d is not a database address number (1 to %d)", n, DatabaseAddresses)
	}
	v := 80<<8 + 1 + n
	return fmt.Sprintf("169.254.%d.%d", v>>8, v&0xff), nil
}

// DatabaseNumber gives the address number of an address of DatabaseNetwork for the database
// servers of a customer. It is the opposite of DatabaseAddress.
func DatabaseNumber(address string) (int, error) {
	var a, b int
	if n, err := fmt.Sscanf(address, "169.254.%d.%d", &a, &b); err == nil && n == 2 {
		number := a<<8 + b - (80<<8 + 1)
		if got, err := DatabaseAddress(number); err == nil && got == address {
			return number, nil
		}
	}
	return 0, fmt.Errorf("quadlet: %q is not an address of the database servers of a customer", address)
}

// HostLoopback is the address in the edge and panel containers that pasta maps to 127.0.0.1
// on the host. The panel connects to the agent port through it.
const HostLoopback = "169.254.1.3"

// PastaNetwork is the Network value of the edge and panel containers. The option
// --map-host-loopback is in passt 2024_08_21 and later (Debian 13 and Ubuntu 26.04 have it).
const PastaNetwork = "pasta:--map-host-loopback=" + HostLoopback

// ContainerUnit gives the container unit of a website.
func ContainerUnit(w Website) string {
	var b strings.Builder
	b.WriteString(Header)
	line := func(k, v string) { fmt.Fprintf(&b, "%s=%s\n", k, v) }

	b.WriteString("[Unit]\n")
	line("Description", "Website "+w.Name)

	b.WriteString("\n[Container]\n")
	line("ContainerName", w.ContainerName())
	line("Image", w.Image)
	// The agent pulls and checks the image before it starts the unit (FR-1101).
	line("Pull", "never")
	line("GlobalArgs", w.Gvisor.GlobalArgs())
	// FR-1703: with pasta, each container has its own network namespace, and no container can
	// connect to a container of a different account. A website can reach the ports of other
	// websites only on ServiceAddress, and the host firewall refuses that (install.sh).
	line("Network", "pasta")
	containerPort := 8080
	if IsCustom(w.Runtime) && w.ContainerPort > 0 {
		containerPort = w.ContainerPort
	}
	if !w.Worker {
		line("PublishPort", ServiceAddress+":"+strconv.Itoa(w.Port)+":"+strconv.Itoa(containerPort))
	}
	// The hosts file of the website has the names of the database servers of the customer
	// and of the members of the networks of the website. The agent changes the file in
	// place, so the container gets a new name with no restart. Podman makes no hosts file.
	if w.HostsFile != "" {
		line("PodmanArgs", "--no-hosts")
		line("Volume", w.HostsFile+":/etc/hosts:ro")
	} else if w.DatabaseAddress != "" {
		// A website with no hosts file. The database servers of the customer publish their
		// ports on this address.
		for _, e := range engineSpecs {
			line("AddHost", e.Host+":"+w.DatabaseAddress)
		}
	}
	line("Volume", w.SiteDir+":/app:Z")
	if w.IniFile != "" && IsPHP(w.Runtime) {
		line("Volume", w.IniFile+":/usr/local/etc/php/conf.d/zz-cloudfactory.ini:ro,Z")
	}
	line("Label", "io.cloudfactory.website="+w.ID)
	line("Environment", "SERVER_NAME=:8080")
	root := w.DocumentRoot
	if root == "" {
		root = "/app/public"
	}
	if IsPHP(w.Runtime) {
		line("Environment", "CF_DOCUMENT_ROOT="+root)
	}
	if IsApp(w.Runtime) {
		// The start script of the image (images/node/cf-app, images/python/cf-app) goes to this
		// directory, and puts the programs of the dependencies in the PATH.
		line("Environment", "CF_APP_DIR="+root)
		line("Environment", "PORT="+strconv.Itoa(AppPort))
		line("Environment", "HOST=0.0.0.0")
		line("WorkingDir", root)
	}
	if w.EnvFile != "" {
		// The variables of the customer. Podman reads the file as the Unix user of the website.
		line("EnvironmentFile", w.EnvFile)
	}
	if IsPHP(w.Runtime) {
		line("Environment", "CF_PHP_WORKERS="+strconv.Itoa(PHPWorkers(w.PHPWorkers)))
	}
	if spec, _ := RuntimeOf(w.Runtime); spec.FrankenPHPWorkerMode {
		// CF_PHP_THREADS is num_threads of FrankenPHP: the threads for the requests that no
		// worker answers. The worker threads come in addition (FrankenPHP 1.13 and later).
		threads := PHPWorkers(w.PHPWorkers)
		if w.WorkerMode {
			// The workers get the limit, and one more thread answers the requests for the PHP
			// files that are not the worker script. The value has a space, so it is in quotes.
			// systemd splits Environment at spaces.
			line("Environment", `"FRANKENPHP_CONFIG=worker `+path.Join(root, "index.php")+" "+strconv.Itoa(threads)+`"`)
			threads = 1
		}
		line("Environment", "CF_PHP_THREADS="+strconv.Itoa(threads))
	}
	// Spec section 6.4: no new privileges, and only the capabilities that the container needs.
	line("NoNewPrivileges", "true")
	line("DropCapability", "all")
	line("ReadOnly", "true")
	line("Tmpfs", "/tmp")
	line("UserNS", "keep-id")
	if w.LogFile != "" {
		// Podman records the stream of each line (standard output or standard error) and its
		// time in this format. Both containers of a runtime change write the same file.
		line("LogDriver", "k8s-file")
		line("PodmanArgs", "--log-opt=path="+w.LogFile+" --log-opt=max-size="+LogFileMax)
	}

	if (IsCustom(w.Runtime) || w.Worker || IsApp(w.Runtime)) && len(w.Command) > 0 {
		line("Exec", execLine(w.Command))
	}

	b.WriteString("\n[Service]\n")
	line("Restart", "always")
	line("TimeoutStartSec", "300")
	// The limits are on the cgroup of the service (Runtime.GlobalArgs).
	for _, p := range LimitProperties(w.Limits) {
		b.WriteString(p + "\n")
	}

	if !w.Stopped {
		b.WriteString("\n[Install]\n")
		line("WantedBy", "default.target")
	}
	return b.String()
}

// execLine quotes each argument for the Exec line of a unit. systemd splits the line at
// spaces and reads C-style escapes in double quotes. "%" and "$" are also special in units.
func execLine(args []string) string {
	q := make([]string, len(args))
	for i, a := range args {
		a = strings.NewReplacer(`\`, `\\`, `"`, `\"`, "%", "%%", "$", "$$").Replace(a)
		q[i] = `"` + a + `"`
	}
	return strings.Join(q, " ")
}

// Edge is the input for the unit of the edge proxy.
type Edge struct {
	Image   string
	DataDir string
	Gvisor  Runtime
	// HTTPPort and HTTPSPort are the high ports that the container publishes. The host
	// firewall redirects 80 and 443 to them, because rootless containers cannot open
	// ports below 1024 (spec section 15, question 7).
	HTTPPort, HTTPSPort int
}

// EdgeAdminDir is the host directory of the admin socket of the edge proxy, in DataDir.
const EdgeAdminDir = "caddy-admin"

// EdgeUnit gives the container unit of the edge proxy (Caddy).
func EdgeUnit(e Edge) string {
	return Header + strings.Join([]string{
		"[Unit]",
		"Description=Cloudfactory edge proxy",
		"",
		"[Container]",
		"ContainerName=cf-edge",
		"Image=" + e.Image,
		"Pull=never",
		// host-uds=create lets Caddy make its admin socket in the mounted directory (CF-13).
		"GlobalArgs=" + e.Gvisor.GlobalArgs() + " --runtime-flag=host-uds=create",
		// Caddy connects to the websites and the panel on ServiceAddress. Caddy sees the real
		// client address (FR-1707).
		"Network=" + PastaNetwork,
		fmt.Sprintf("PublishPort=%d:8080", e.HTTPPort),
		fmt.Sprintf("PublishPort=%d:8443", e.HTTPSPort),
		fmt.Sprintf("PublishPort=%d:8443/udp", e.HTTPSPort),
		// CF-04: the edge proxy has no access to the files of the websites. Each website
		// container serves its own static files.
		"Volume=" + e.DataDir + "/caddy:/data:Z",
		// CF-13: the admin API is a Unix socket in this directory, not a TCP port.
		"Volume=" + e.DataDir + "/" + EdgeAdminDir + ":/run/caddy-admin:Z",
		"NoNewPrivileges=true",
		"DropCapability=all",
		"ReadOnly=true",
		"Tmpfs=/tmp",
		"",
		"[Service]",
		"Restart=always",
		"",
		"[Install]",
		"WantedBy=default.target",
		"",
	}, "\n")
}

// Database is the input for the unit of a database server (FR-501). Each database server of
// a customer is one container with its own Unix user and its own gVisor sandbox, so a
// customer cannot use the memory, the connections or the settings of the database server of
// a different customer. Each website connects with its own database user.
type Database struct {
	// Engine is "mariadb", "postgresql" or "valkey".
	Engine string
	// ID is the ID of the database server, in lower case.
	ID string
	// Customer is the ID of the customer of the database server, in lower case.
	Customer string
	// Address is the address on which the container publishes its port: the address of the
	// customer in DatabaseNetwork.
	Address string
	// Port is the port on Address. 0 means the usual port of the engine (DatabasePort).
	Port int
	// Limits are the limits of the container.
	Limits Limits
	Image  string
	// DataDir holds the data files on the host.
	DataDir string
	// EnvFile holds the password of the superuser. Only root and the Unix user of the database
	// server can read it. Valkey does not use it: its user file in DataDir has the hash of the
	// password of the administrator.
	EnvFile string
	Gvisor  Runtime
	// MemoryMB is the memory limit of Valkey for its data, in MB.
	MemoryMB int
	// DiskBytes is the disk limit of the database server. 0 means no limit.
	DiskBytes int64
}

// PostgresWALMB gives the limit of PostgreSQL for its write-ahead log, in MB, for a disk
// limit. The usual limit of PostgreSQL is 1 GB, which is all the disk of a small database
// server. The limit is one eighth of the disk, not less than 64 MB and not more than the
// usual 1 GB. With no disk limit, the result is 0: PostgreSQL uses its usual limit.
func PostgresWALMB(diskBytes int64) int {
	if diskBytes <= 0 {
		return 0
	}
	return int(min(max(diskBytes>>20/8, 64), 1024))
}

// DatabaseImageUser is the UID and the GID of the database user in each database image:
// "mysql" in the MariaDB image, "postgres" in the PostgreSQL image and "valkey" in the Valkey
// image.
const DatabaseImageUser = 999

// DatabaseContainer is the name of the container of a database server, for example
// "cf-mariadb-01jbq3z5k8n6t4w2x9y7r5p3m1".
func DatabaseContainer(engine, id string) string {
	return "cf-" + engine + "-" + id
}

// DatabasePort is the usual port of an engine. It is the port of the engine in its container,
// and the port of the first database server of the engine on the address of a customer. The
// website containers connect through the host names MariaDBHost, PostgreSQLHost and ValkeyHost.
func DatabasePort(engine string) int {
	if e, ok := Engine(engine); ok {
		return e.Port
	}
	// The first engine. The agent checks each engine name before it gets here.
	return engineSpecs[0].Port
}

// DatabasePorts is the number of ports of each engine on the address of a customer: the usual
// port of the engine and the ports after it. Thus one customer can have 50 database servers
// of each engine on a server. The ranges of the three engines do not have a port in common.
const DatabasePorts = 50

// CheckDatabasePort checks the port of a database server of an engine on the address of its
// customer. A built-in engine has DatabasePorts ports from its usual port. A pack engine has a
// block in the range PackDatabasePortMin to PackDatabasePortMax: the panel gives the block.
func CheckDatabasePort(engine string, port int) error {
	e, ok := Engine(engine)
	if !ok {
		return fmt.Errorf("quadlet: the database engine %q is not known", engine)
	}
	first, last := e.Port, e.Port+DatabasePorts-1
	if e.Pack != "" {
		first, last = PackDatabasePortMin, PackDatabasePortMax
	}
	if port < first || port > last {
		return fmt.Errorf("quadlet: %d is not a port of a %s database server (%d to %d)", port, engine, first, last)
	}
	return nil
}

// ValkeyDatabases is the number of databases of a Valkey database server. Database 0 is for
// no website: a new connection starts there, and a website user has no access to it. Thus one
// Valkey database server can have 1023 databases.
const ValkeyDatabases = 1024

// ValkeyUsersFile is the name of the user file of Valkey in its data directory.
const ValkeyUsersFile = "users.acl"

// ValkeyArgs gives the options of the Valkey server.
func ValkeyArgs(d Database) []string {
	memory := d.MemoryMB
	if memory <= 0 {
		memory = 256
	}
	return []string{
		"--bind", "0.0.0.0",
		"--port", strconv.Itoa(ValkeyPort),
		"--databases", strconv.Itoa(ValkeyDatabases),
		// The users and the database number of each user. Each connection needs a user and a
		// password: the user "default" has the password of the administrator.
		"--aclfile", "/data/" + ValkeyUsersFile,
		// The append-only file keeps the data after a restart. Valkey writes it each second.
		"--appendonly", "yes",
		"--save", `""`,
		// When the memory is full, Valkey removes the keys that were not used for the longest time.
		"--maxmemory", strconv.Itoa(memory) + "mb",
		"--maxmemory-policy", "allkeys-lru",
	}
}

// DatabaseUnit gives the container unit of a database server.
//
// The superuser can connect only through the socket in the container, with "podman exec".
// The agent uses it. Each connection on the published port needs a password: MariaDB has no
// root user for TCP, and PostgreSQL uses scram-sha-256 for all TCP connections. Valkey has no
// socket for the agent: the agent connects to the published port as the administrator, with a
// password that only root can read.
func DatabaseUnit(d Database) string {
	name := DatabaseContainer(d.Engine, d.ID)
	port := strconv.Itoa(DatabasePort(d.Engine))
	published := port
	if d.Port > 0 {
		published = strconv.Itoa(d.Port)
	}
	spec, _ := Engine(d.Engine)
	description := "Cloudfactory " + spec.Label + " database server " + d.ID
	// A database server has its own Unix user on the host, and that user owns the data
	// files. In the container, that user is the database user of the image. Thus the
	// database server starts as the database user, with no capability, and each file that
	// it writes has the Unix user of the database server as its owner on the host. The
	// disk limit is the user quota of that user.
	user := strconv.Itoa(DatabaseImageUser)
	lines := []string{
		"[Unit]",
		"Description=" + description,
		"",
		"[Container]",
		"ContainerName=" + name,
		"Image=" + d.Image,
		"Pull=never",
		"GlobalArgs=" + d.Gvisor.GlobalArgs(),
		// Only on a private address of "lo": other computers cannot connect. The host firewall
		// lets only the websites of the customer connect to this port on the address of the
		// customer.
		"PublishPort=" + d.Address + ":" + published + ":" + port,
		"Label=io.cloudfactory.service=" + d.Engine,
		"NoNewPrivileges=true",
		"DropCapability=all",
		"UserNS=keep-id:uid=" + user + ",gid=" + user,
		"User=" + user,
		"Group=" + user,
		"ReadOnly=true",
		"Tmpfs=/tmp",
	}
	if spec.Lines != nil {
		lines = append(lines, spec.Lines(d)...)
	}
	lines = append(lines, "Label=io.cloudfactory.database-server="+d.ID, "Label=io.cloudfactory.customer="+d.Customer,
		// The database server writes its data to the disk before it stops. The time must be
		// less than the stop time of a user service of systemd (90 seconds).
		"StopTimeout="+strconv.Itoa(DatabaseStopSeconds),
		"",
		"[Service]",
		"Restart=always",
		"TimeoutStartSec=900",
	)
	// The limits are on the cgroup of the service (Runtime.GlobalArgs). A database server that
	// uses all its memory or CPU time does not take them from other containers.
	lines = append(lines, LimitProperties(d.Limits)...)
	lines = append(lines,
		"",
		"[Install]",
		"WantedBy=default.target",
		"",
	)
	return Header + strings.Join(lines, "\n")
}

// Sftp is the input for the unit of the SFTP service of the websites (spec section 10). One
// container on each server serves all websites. The SSH service of the host is only for the
// administrators.
type Sftp struct {
	Image string
	// Port is the public SFTP port of the server. The default is DefaultSftpPort.
	Port int
	// SitesDir holds the directory of each website user on the host.
	SitesDir string
	// KeysDir holds the SSH keys of each website user ("<user>.keys"). Root owns the files.
	KeysDir string
	// UsersDir holds the files "passwd" and "group" with the website users that can sign in.
	UsersDir string
	// HostKeysDir holds the SSH host keys of the service. Only root can read it.
	HostKeysDir string
	// SSHSocketDir holds the sockets of the SSH relay of the agent. The default is SSHSocketDir.
	SSHSocketDir string
	Gvisor       Runtime
}

// Dns is the DNS server of a server with the role "dns": one container, cf-dns, with Knot DNS.
type Dns struct {
	Image string
	// ConfigDir has knot.conf and the zone files. Root owns it, and the container reads it.
	ConfigDir string
	// DataDir has the journal, the timers and the DNSSEC keys of Knot. The DNS user owns it.
	DataDir string
	Gvisor  Runtime
}

// DnsPort is the port of the DNS server on the host, for UDP and TCP. A rootless container
// cannot open port 53, so the firewall redirects port 53 to this port.
const DnsPort = 8053

// DnsUnitName is the Quadlet unit of the DNS server, in the unit directory of the DNS user.
const DnsUnitName = "cf-dns.container"

// DnsUnit gives the unit of the DNS server. The DNS user runs the container, in gVisor. The
// panel sends each zone to each DNS server, so the DNS servers of the panel do not copy zones
// from other servers. The container opens a connection only to send NOTIFY to a secondary DNS
// server outside the panel, which then copies the zones with AXFR or IXFR.
func DnsUnit(d Dns) string {
	return Header + strings.Join([]string{
		"[Unit]",
		"Description=Cloudfactory DNS server",
		"",
		"[Container]",
		"ContainerName=cf-dns",
		"Image=" + d.Image,
		"Pull=never",
		"GlobalArgs=" + d.Gvisor.GlobalArgs(),
		// Knot sees the real client address, which the rate limit of the answers uses.
		"Network=" + PastaNetwork,
		fmt.Sprintf("PublishPort=%d:%d/udp", DnsPort, DnsPort),
		fmt.Sprintf("PublishPort=%d:%d/tcp", DnsPort, DnsPort),
		// The container cannot change its configuration or a zone file.
		"Volume=" + d.ConfigDir + ":/etc/knot:ro",
		"Volume=" + d.DataDir + ":/var/lib/knot:Z",
		"Label=io.cloudfactory.service=dns",
		"NoNewPrivileges=true",
		"DropCapability=all",
		"ReadOnly=true",
		"Tmpfs=/run/knot",
		"Tmpfs=/tmp",
		"",
		"[Service]",
		"Restart=always",
		// The limits are on the cgroup of the service (Runtime.GlobalArgs).
		"MemoryMax=1G",
		"MemorySwapMax=0",
		"TasksMax=1024",
		"",
		"[Install]",
		"WantedBy=default.target",
		"",
	}, "\n")
}

// DefaultSftpPort is the public SFTP port of a server when the settings do not give one.
// Port 22 stays for the SSH service of the host.
const DefaultSftpPort = 2200

// SftpContainerPort is the port of sshd in the container (images/sftp/sshd_config).
const SftpContainerPort = 2200

// SftpUnitName is the file name of the unit of the SFTP service. Root runs it.
const SftpUnitName = "cf-sftp.container"

// SSHSocketDir holds a directory for the UID of each website user with the SSH shell, with the
// socket of the SSH relay of the agent in it (docs/security.md#the-ssh-shell).
const SSHSocketDir = "/run/cloudfactory-ssh"

// SftpUnit gives the container unit of the SFTP service.
//
// Root runs this container, not a rootless user, because each SFTP session must run as the
// Unix user of its website: then a new file has the correct owner on the host and in the
// website container (--userns=keep-id), and the kernel of gVisor keeps each user in its own
// directory. sshd changes to the user after the sign-in, with the capabilities below only.
func SftpUnit(s Sftp) string {
	port := s.Port
	if port == 0 {
		port = DefaultSftpPort
	}
	sockets := s.SSHSocketDir
	if sockets == "" {
		sockets = SSHSocketDir
	}
	return Header + strings.Join([]string{
		"[Unit]",
		"Description=Cloudfactory SFTP service for the websites",
		// Podman adds the rules of the published port to the firewall when the container
		// starts. A start of nftables.service removes all rules ("flush ruleset"), so the
		// container starts after it, and starts again when nftables.service starts again.
		"After=nftables.service",
		"PartOf=nftables.service",
		"",
		"[Container]",
		"ContainerName=cf-sftp",
		"Image=" + s.Image,
		"Pull=never",
		// "dcache=0": gVisor keeps no file of a website open after a session closes it. With
		// its usual cache, the server cannot unmount the disk image of a website that a
		// session used, and the disk space of a removed file stays in use.
		// "host-uds=open": the SSH relay can connect to a socket of the host, but the
		// container cannot make one. The only sockets of the host in the mounts are the
		// sockets of the SSH relay.
		"GlobalArgs=" + s.Gvisor.GlobalArgs() + " --runtime-flag=dcache=0 --runtime-flag=host-uds=open",
		// Audit finding B3: Podman refuses the pasta network for a container that root runs
		// ("pasta networking is only supported for rootless mode"), so the service did not
		// start. The bridge network of Podman also gives the container its own network
		// namespace, and sshd sees the real client address, because the published port is a
		// destination NAT rule. The firewall of the install script drops all traffic from the
		// bridge to the host except to the public ports, so the container has no access to
		// the ports on ServiceAddress. The other containers are not on the bridge.
		"Network=bridge",
		fmt.Sprintf("PublishPort=%d:%d", port, SftpContainerPort),
		// No ":Z": a new SELinux label would change the label of the files of all websites.
		// Only the website directories. The home directories (with the Podman storage of each
		// user) are not in the container.
		// "rslave": the container gets each file system that the server mounts or unmounts
		// below the directory later, for example the disk image of a new website. gVisor
		// refuses "rshared".
		"Volume=" + s.SitesDir + ":/srv/cloudfactory/sites:rslave",
		"Volume=" + s.KeysDir + ":/etc/cloudfactory/sftp:ro",
		// libnss-extrausers reads the website users from this directory.
		"Volume=" + s.UsersDir + ":/var/lib/extrausers:ro",
		"Volume=" + s.HostKeysDir + ":/etc/ssh/keys",
		// The sockets of the SSH relay, in the chroot of the users with the SSH shell. The
		// container cannot remove or make a socket there.
		"Volume=" + sockets + ":/srv/cf-shell/sock:ro",
		"Label=io.cloudfactory.service=sftp",
		"NoNewPrivileges=true",
		"DropCapability=all",
		// sshd locks each session in the directory of the website (chroot), changes to the
		// website user, and stops the processes of its sessions. It gives the terminal of a
		// session of the SSH shell to the website user (chown of /dev/pts/N): without CHOWN,
		// sshd closes each session with a terminal.
		"AddCapability=CHOWN SYS_CHROOT SETUID SETGID KILL",
		"ReadOnly=true",
		"Tmpfs=/run",
		"Tmpfs=/tmp",
		"",
		"[Service]",
		"Restart=always",
		// The unit starts at boot before the agent, and Podman refuses a mount with no source.
		"ExecStartPre=/usr/bin/install -d -m 0711 " + sockets,
		// The limits are on the cgroup of the service (Runtime.GlobalArgs).
		"MemoryMax=512M",
		"MemorySwapMax=0",
		"TasksMax=2048",
		"",
		"[Install]",
		"WantedBy=multi-user.target",
		"",
	}, "\n")
}

// Panel is the input for the units of the panel (FR-1808).
type Panel struct {
	Registry string
	Version  string
	Domain   string
	DataDir  string
	Gvisor   Runtime
	// APIPort and WebPort are the ports on ServiceAddress for the edge proxy.
	APIPort, WebPort int
	// AgentPort is the HTTPS port of the API on ServiceAddress. The agent on the panel server
	// uses it. The API has the certificate of the panel on this port.
	AgentPort int
	// DatabasePort is the port of the PostgreSQL database of the panel on ServiceAddress.
	DatabasePort int
	// TerminalPort is the port of the terminal relay on ServiceAddress (PanelTerminalPort).
	TerminalPort int
}

// The ports of the panel on ServiceAddress.
const (
	PanelAPIPort      = 19080
	PanelWebPort      = 19081
	PanelAgentPort    = 19443
	PanelDatabasePort = 19432
	// PanelTerminalPort is the port of the terminal relay (cf-terminal-relay). The edge proxy
	// sends /api/terminal/* to it, and the agent on the panel server connects to it.
	PanelTerminalPort = 19082
)

// EdgeLogPort is the port on ServiceAddress on which the worker of the agent receives the
// access log of the edge proxy. The host firewall lets only root and the edge user connect
// to it, as to the other ports of ServiceAddress.
const EdgeLogPort = 19514

// EdgeHookPort is the port on ServiceAddress on which the agent answers the calls of the edge
// proxy (edgehooks), for example a purge of the page cache from a website. The host firewall
// lets only root and the edge user connect to it.
const EdgeHookPort = 19515

// PanelDatabaseContainer is the name of the container with the database of the panel.
const PanelDatabaseContainer = "cf-panel-db"

// PanelDatabaseName is the name of the database of the panel and of its database user.
const PanelDatabaseName = "cloudfactory"

// PanelDatabaseDir gives the directory with the data files of the panel database.
func (p Panel) PanelDatabaseDir() string { return p.DataDir + "/db" }

// PanelDatabaseEnv gives the file with the password of the panel database. The database
// container and the API containers read it. Only the user of the panel can read it.
func (p Panel) PanelDatabaseEnv() string { return p.DataDir + "/db.env" }

// CosignPublicKey is the release public key on each server. The install script writes it.
const CosignPublicKey = "/etc/cloudfactory/cosign.pub"

// PanelUnits gives the units of the panel: the database, the API, the queue worker, the
// scheduler, the terminal relay and the web UI. The scheduler checks the registry for new image
// tags (FR-1110). The terminal relay (cf-terminal-relay, in the image of the API) connects the
// browser to the agent of a server for the web terminal (FR-802). It has no database: it needs
// only APP_KEY, for the tickets.
// The API container publishes its ports only on ServiceAddress. Thus only the edge proxy and
// the agent on the panel server can connect to them. The edge proxy uses the HTTP port. The
// agent uses the HTTPS port, and the API identifies it by its client certificate.
//
// The panel keeps its data in PostgreSQL, in a container of its own. The API, the queue worker
// and the scheduler are three containers that write to one database. Each container is a
// gVisor sandbox, and gVisor keeps a file lock in one sandbox. Thus a database in a file that
// the containers share (SQLite) is not safe. A database server is. Each connection needs the
// password, and the firewall lets only root and the user of the panel connect to the port.
func PanelUnits(p Panel) map[string]string {
	api := p.Registry + "/panel-api:" + p.Version
	database := PanelDatabaseContainer + ".service"
	common := []string{
		"Pull=never",
		"GlobalArgs=" + p.Gvisor.GlobalArgs(),
		// pasta maps HostLoopback to the host, so that the API can reach the agent port.
		"Network=" + PastaNetwork,
		"NoNewPrivileges=true",
		"DropCapability=all",
	}
	// RestartSec: a container that stops at once, for example because the database is not
	// ready, must not use all the start attempts that systemd permits in 10 seconds.
	service := []string{"", "[Service]", "Restart=always", "RestartSec=5", "", "[Install]", "WantedBy=default.target", ""}
	unit := func(desc string, after []string, lines ...string) string {
		body := []string{"[Unit]", "Description=" + desc}
		if len(after) > 0 {
			body = append(body, "Wants="+strings.Join(after, " "), "After="+strings.Join(after, " "))
		}
		body = append(body, "", "[Container]")
		body = append(body, lines...)
		body = append(body, common...)
		body = append(body, service...)
		return Header + strings.Join(body, "\n")
	}
	env := []string{
		"Environment=APP_ENV=production",
		"Environment=DB_CONNECTION=pgsql",
		"Environment=DB_HOST=" + ServiceAddress,
		fmt.Sprintf("Environment=DB_PORT=%d", p.DatabasePort),
		"Environment=DB_DATABASE=" + PanelDatabaseName,
		"Environment=DB_USERNAME=" + PanelDatabaseName,
		// The connection stays on the host, on the service address. The password uses SCRAM.
		"Environment=DB_SSLMODE=disable",
		// DB_PASSWORD.
		"EnvironmentFile=" + p.PanelDatabaseEnv(),
		"Environment=QUEUE_CONNECTION=database",
		"Environment=CF_PANEL_DOMAIN=" + p.Domain,
		"Environment=CF_REGISTRY=" + p.Registry,
		"EnvironmentFile=" + p.DataDir + "/panel.env",
		"Volume=" + p.DataDir + ":/data:Z",
		// The parts of the account exports (docs/account-export.md). The API receives them, and
		// the queue worker and the scheduler complete and remove them.
		"Environment=CF_EXPORT_PATH=/data/exports",
		// The panel checks the signatures of new image tags with the release key.
		"Environment=CF_COSIGN_PUBLIC_KEY=/run/cloudfactory/cosign.pub",
		"Volume=" + CosignPublicKey + ":/run/cloudfactory/cosign.pub:ro",
	}
	databaseUnit := []string{
		"[Unit]",
		"Description=Cloudfactory panel database (PostgreSQL)",
		"",
		"[Container]",
		"ContainerName=" + PanelDatabaseContainer,
		"Image=" + p.Registry + "/postgresql:" + p.Version,
		"Pull=never",
		"GlobalArgs=" + p.Gvisor.GlobalArgs(),
		// The database does not connect to the host, so it does not need PastaNetwork.
		"Network=pasta",
		// Only on ServiceAddress: other computers cannot connect.
		fmt.Sprintf("PublishPort=%s:%d:5432", ServiceAddress, p.DatabasePort),
		"NoNewPrivileges=true",
		"DropCapability=all",
		// The entry point of the image sets the owner of the data files, and then changes to
		// the database user.
		"AddCapability=CHOWN DAC_OVERRIDE FOWNER SETUID SETGID",
		"ReadOnly=true",
		"Tmpfs=/tmp",
		// PGDATA is the mount itself, as in DatabaseUnit.
		"Volume=" + p.PanelDatabaseDir() + ":/var/lib/postgresql/data:Z",
		"Tmpfs=/var/run/postgresql",
		"ShmSize=256m",
		// POSTGRES_USER, POSTGRES_DB and POSTGRES_PASSWORD. The entry point uses them only
		// when it makes a new data directory.
		"EnvironmentFile=" + p.PanelDatabaseEnv(),
		// Each TCP connection needs the password. Only "podman exec" can use the socket.
		`Environment="POSTGRES_INITDB_ARGS=--auth-host=scram-sha-256 --auth-local=trust"`,
		"",
		"[Service]",
		"Restart=always",
		"RestartSec=5",
		"TimeoutStartSec=900",
		"",
		"[Install]",
		"WantedBy=default.target",
		"",
	}
	return map[string]string{
		PanelDatabaseContainer + ".container": Header + strings.Join(databaseUnit, "\n"),
		"cf-panel-api.container": unit("Cloudfactory panel API", []string{database},
			append([]string{"ContainerName=cf-panel-api", "Image=" + api,
				fmt.Sprintf("PublishPort=%s:%d:8080", ServiceAddress, p.APIPort),
				fmt.Sprintf("PublishPort=%s:%d:8443", ServiceAddress, p.AgentPort)}, env...)...),
		// The API makes the tables when it starts. The two other containers need them. The
		// worker takes a message to a chat or webhook channel (the queue "notifications") only
		// when the queue "default" is empty, so that a slow address of a customer does not stop
		// the jobs to the agents.
		"cf-panel-queue.container": unit("Cloudfactory panel queue worker", []string{database, "cf-panel-api.service"},
			append([]string{"ContainerName=cf-panel-queue", "Image=" + api, "Exec=php artisan queue:work --queue=default,notifications --tries=5"}, env...)...),
		"cf-panel-scheduler.container": unit("Cloudfactory panel scheduler", []string{database, "cf-panel-api.service"},
			append([]string{"ContainerName=cf-panel-scheduler", "Image=" + api, "Exec=php artisan schedule:work"}, env...)...),
		"cf-panel-terminal.container": unit("Cloudfactory panel terminal relay", nil,
			"ContainerName=cf-panel-terminal", "Image="+api, "Exec=cf-terminal-relay --listen :8090",
			fmt.Sprintf("PublishPort=%s:%d:8090", ServiceAddress, p.TerminalPort),
			"EnvironmentFile="+p.DataDir+"/panel.env", "ReadOnly=true", "Tmpfs=/tmp"),
		"cf-panel-web.container": unit("Cloudfactory panel web UI", nil,
			"ContainerName=cf-panel-web", "Image="+p.Registry+"/panel-web:"+p.Version, fmt.Sprintf("PublishPort=%s:%d:8080", ServiceAddress, p.WebPort), "ReadOnly=true", "Tmpfs=/tmp"),
	}
}

// phpAtLeast compares a PHP version such as "8.10" as numbers, not as text (audit batch 3).
func phpAtLeast(version string, major, minor int) bool {
	a, b, _ := strings.Cut(version, ".")
	x, err1 := strconv.Atoi(a)
	y, err2 := strconv.Atoi(strings.SplitN(b, ".", 2)[0])
	if err1 != nil || err2 != nil {
		return false
	}
	return x > major || (x == major && y >= minor)
}
