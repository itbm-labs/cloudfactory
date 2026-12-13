// Package actions turns each typed request from the panel into a job with steps.
// The step names agree with the steps that the panel shows (api/app/Enums/AgentAction.php).
package actions

import (
	"context"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"os"
	"path/filepath"
	"sync"
	"sync/atomic"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/hostupdate"
	"github.com/itbm/cloudfactory/agent/internal/logship"
	"github.com/itbm/cloudfactory/agent/internal/mesh"
	"github.com/itbm/cloudfactory/agent/internal/packs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/selfupdate"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/visitorstats"
)

// Edge is the part of the Caddy client that the actions use.
type Edge interface {
	EnsureBase(ctx context.Context) error
	Apply(ctx context.Context, s caddy.Site) error
	// ApplyStorage sets the route of the S3 endpoint of the storage server, with the route of
	// each bucket to its storage instance.
	ApplyStorage(ctx context.Context, id, hostname, page string, buckets []caddy.StorageBucket) error
	Remove(ctx context.Context, websiteID string) error
	// Purge removes the pages of some hosts from the page cache.
	Purge(ctx context.Context, hosts []string) error
	// PanelCertificate gives the certificate method of the panel domain, or "" with no panel.
	PanelCertificate(ctx context.Context, domain string) (string, error)
	SetPanelCertificate(ctx context.Context, domain, method string) error
	// ApplyPanel sets the route of the panel domain with its certificate method (G20: after an
	// update of the panel from the panel).
	ApplyPanel(ctx context.Context, domain, method string, apiPort, webPort, terminalPort int) error
	// SetPanelBrands sets the panel domains of the resellers (white label).
	SetPanelBrands(ctx context.Context, domain string, brands []string) error
	// PanelCARoot gives the root certificate of the CA of the panel in PEM format.
	PanelCARoot(ctx context.Context) (string, error)
	// SetCertificates sets the certificates from the panel, and Certificates gives the
	// certificates from the panel that the edge proxy has.
	SetCertificates(ctx context.Context, certs []caddy.Certificate) error
	Certificates(ctx context.Context) ([]caddy.LoadedCertificate, error)
}

// Deps are the parts of the host that the actions change.
type Deps struct {
	Host    *host.Host
	Run     execx.Runner
	Edge    Edge
	Apt     hostupdate.Apt
	Updater *selfupdate.Updater
	// OtherJobs gives the number of jobs that run or wait now, apart from the job with the ID.
	OtherJobs func(id string) int
	// DowngradeFile is the file with which an administrator allows one update of the agent
	// to an older version, for example "/etc/cloudfactory/allow-agent-downgrade". Only the
	// root helper reads it. Empty: the root helper refuses each older version.
	DowngradeFile string
	Gvisor        quadlet.Runtime
	State         *State
	// Images is the shared read-only store of the runtime images. Nil means that each website
	// user pulls its own copy, as for a custom image.
	Images Images
	// Gate is the connection to the root helper. It is set in the worker of the agent, which
	// is not root: each function that needs root then asks the helper (root.go). Nil means
	// that this process is root and does the work itself: the root helper, or a command of an
	// administrator such as "cf-agent panel install".
	Gate gate.Gate
	// Health requests the home page of a website port and gives the HTTP status.
	Health func(ctx context.Context, port int, hostname string) (int, error)
	// AppHealth requests the health path of an app on a website port and gives the HTTP
	// status and the first 64 KiB of the answer (appinstall.go). Nil means a request through
	// DialLocal. Tests replace it.
	AppHealth func(ctx context.Context, port int, hostname, path string) (int, []byte, error)
	// DNSPointsHere reports whether a domain resolves to this server.
	DNSPointsHere func(ctx context.Context, domain string) bool
	// Reboot reboots the host. Restart restarts the agent.
	Reboot  func(ctx context.Context) error
	Restart func()
	// Stopping is closed when the agent gets a stop signal, for example at a shutdown. A nil
	// channel never closes.
	Stopping <-chan struct{}
	// RebootWait is the maximum time between the reboot command and the stop signal. The
	// default is 10 minutes.
	RebootWait time.Duration
	// DomainWait is the time that a status report waits for a check of the domains. DomainLimit
	// is the time limit for one check of all domains. The defaults are 5 seconds and 2 minutes.
	DomainWait  time.Duration
	DomainLimit time.Duration
	Arch        string
	// BlockDevice is the disk for the I/O limits of each website with a directory. A website
	// with a disk image has the mount point of the image for its I/O limits (ioDevice). Empty
	// means that the agent found no block device for the directory of the websites.
	BlockDevice string
	// QuotaMount is the mount point of SitesDir when user quotas are on there. Empty means that
	// the agent cannot apply the disk limit of a website.
	QuotaMount string
	// DBQuotaMount is the mount point of the directory of the database servers (DatabaseDir)
	// when user quotas are on there. The disk limit of a database server is then the user
	// quota of its Unix user. Empty means that a new database server with a disk limit gets a
	// disk image.
	DBQuotaMount string
	// ReadyTimeout is the maximum time for a new container to answer.
	ReadyTimeout time.Duration
	// MaxWatch is the maximum time that the agent watches a website after a runtime change.
	MaxWatch time.Duration
	// Dumps sends the file of a database export to the panel (dbdump.go). Nil means that the
	// agent cannot send a database export.
	Dumps DumpUploader
	// Exports sends the parts of an account export to the panel (export.go). Nil means that
	// the agent cannot send an export, for example a command of an administrator.
	Exports ExportUploader
	// ResticPasswordFile holds the encryption key of the backups.
	ResticPasswordFile string
	// PanelRecoveryKeyFile holds the recovery key of the panel backups (panelbackup.go). Only
	// root can read it. The panel does not have the key.
	PanelRecoveryKeyFile string
	// AgentConfigFile is the settings file of the agent. A backup of the panel has it, so that
	// a restore keeps the identity of the agent of the panel server.
	AgentConfigFile string
	// DataDir holds the state of the agent. Only root can read it. The agent keeps database
	// dumps and restores there, not in the home directory of a website (CF-05, CF-06).
	DataDir string
	// SecretsDir holds short-lived files with passwords for the database clients. The
	// default is "/run/cloudfactory/secrets".
	SecretsDir string
	// ServiceImage gives the image of a service, for example ServiceImage("mariadb").
	ServiceImage func(name string) string
	// DBHome holds the data of the database servers. The default is "/var/lib/cf-db".
	DBHome string
	// LoopControl is the device that makes loop devices. On a file system with no user quotas,
	// a server that has it gives each database server a disk image with the size of its disk
	// limit. The default is "/dev/loop-control". Tests replace it.
	LoopControl string
	// IsMountPoint reports whether a directory is the top directory of a file system, for
	// example the mount point of the disk image of a website. Nil means the kernel. Tests
	// replace it.
	IsMountPoint func(dir string) bool
	// EdgeSocket is the path of the admin socket of the edge proxy. The root helper connects
	// the worker to it (DialEdge).
	EdgeSocket string
	// OneProcess is true when the agent operates as one root process: it has no worker with
	// fewer rights. The status report shows it (helperService).
	OneProcess bool
	// ValkeyDial opens a connection to a Valkey database server on an address and a port
	// ("address:port"). Nil means a TCP connection. Tests replace it.
	ValkeyDial func(ctx context.Context, address string) (net.Conn, error)
	// ValkeyBackups puts the Valkey databases in the backups (valkey_backup.go). It is off by
	// default: then a backup or a restore of a Valkey database fails, as before.
	ValkeyBackups bool
	// ContainerImagePolicy is the signature policy of the pulls of the images of the customers
	// (containerimages.go). The default is DefaultContainerImagePolicy. Tests replace it.
	ContainerImagePolicy string
	// BuilderImage is the image builder (images/builder) of this agent version: Buildah and
	// Git (imagebuilds.go). Empty means no image builds.
	BuilderImage string
	// ManageTrial lets the agent use the management program /cf/manage of an engine image
	// (manage.go). It is off by default.
	ManageTrial bool
	// PacksDir holds the packs of the server (packs.go). The default is DefaultPacksDir.
	// ImagePolicy and PackRegistries are the signature policy of Podman and the file of the
	// agent in registries.d. Tests replace them.
	PacksDir       string
	ImagePolicy    string
	PackRegistries string
	// SftpKeysDir holds the SSH keys of each website user. The default is "/etc/cloudfactory/sftp".
	SftpKeysDir string
	// SftpUsersDir holds the user list of the SFTP container. The default is
	// "/etc/cloudfactory/sftp-users".
	SftpUsersDir string
	// SSHSocketDir holds a directory for the UID of each website user with the SSH shell, with
	// the socket of the SSH relay (ssh.go). The default is quadlet.SSHSocketDir.
	SSHSocketDir string
	// SSHDirOwner is the owner of each directory in SSHSocketDir: the UID of the worker, or 0
	// when the agent operates as one root process. Only the root helper uses it.
	SSHDirOwner int
	// SftpImage is the image of the SFTP container of this agent version.
	SftpImage string
	// MailImage is the image of the mail server of this agent version.
	MailImage string
	// MailDBImage and MailKeepImage are the images of the database node and of the cluster
	// store of a member of a mail cluster.
	MailDBImage   string
	MailKeepImage string
	// WebmailImage is the image of the webmail (Bulwark) of a mail server. Empty means no
	// webmail: the edge proxy then answers the host name of the mail server with a short page.
	WebmailImage string
	// ScanImage is the image of the malware scanner (ClamAV) of this agent version. Empty
	// means no malware scan.
	ScanImage string
	// ScanHome is the home directory of the Unix user of the malware scanner. The default is
	// "/var/lib/cf-scan". Tests replace it.
	ScanHome string
	// VulnScanImage is the image of the vulnerability scanner (Grype) of this agent version.
	// Empty means no image scan.
	VulnScanImage string
	// VulnScanHome is the home directory of the Unix user of the vulnerability database. The
	// default is "/var/lib/cf-vulnscan". Tests replace it.
	VulnScanHome string
	// WebmailHome and WebmailConfigDir are the directories of the webmail. The defaults are
	// "/var/lib/cf-webmail" and "/etc/cloudfactory/webmail". Tests replace them.
	WebmailHome      string
	WebmailConfigDir string
	// WireGuardDir holds the settings of the private network of a mail cluster. The default
	// is "/etc/wireguard". Tests replace it.
	WireGuardDir string
	// MailNodeWait is the maximum time that a job waits for the database node of a mail
	// cluster. The default is 30 minutes. MailNodePoll is the time between two checks.
	MailNodeWait time.Duration
	MailNodePoll time.Duration
	// MailHome is the home directory of the Unix user of the mail server. The default is
	// "/var/lib/cf-mail". MailConfigDir holds the files of root for the mail server. The
	// default is "/etc/cloudfactory/mail". Tests replace them.
	MailHome      string
	MailConfigDir string
	// MailURL is the address of the management API of the mail server. Empty means the port
	// on the private service address, through the root helper. Tests replace it.
	MailURL string
	// MailCertificateWait is the maximum time that a job waits for the certificate of the
	// mail host name. The default is 3 minutes.
	MailCertificateWait time.Duration
	// SftpPort is the public SFTP port of the server. 0 means quadlet.DefaultSftpPort.
	SftpPort int
	// DnsImage is the image of the DNS server of this agent version.
	DnsImage string
	// DnsTest lets a test run Knot on the host, with no container. Nil in the agent.
	DnsTest *DnsTest
	// PublicAddresses are the public IP addresses of the settings, for a server behind NAT.
	PublicAddresses []string
	// InterfaceAddrs gives the addresses of the network interfaces. Nil means net.InterfaceAddrs.
	InterfaceAddrs func() ([]net.Addr, error)
	// CacheToken gives the purge token of a website for the must-use plugin of WordPress
	// (edgehooks.Token). Nil means no plugin.
	CacheToken func(websiteID string) string
	// SftpReady checks that the SFTP container answers on a port. Nil means an SSH connection
	// to quadlet.ServiceAddress. Tests replace it.
	SftpReady func(ctx context.Context, port int) error
	// SystemUnitDir holds the Quadlet units that root runs. The default is "/etc/containers/systemd".
	SystemUnitDir string
	// FirewallFile is the nftables file of the installer. The default is
	// "/etc/nftables.d-cloudfactory.nft".
	FirewallFile string
	// FirewallDir holds the nftables files of the agent, which FirewallFile includes. The
	// default is "/etc/cloudfactory/firewall".
	FirewallDir string
	// AddressUnit is the systemd unit of the installer that adds the private addresses to
	// "lo". The default is "/etc/systemd/system/cloudfactory-address.service".
	AddressUnit string
	// MeshDir holds the tunnel key and the mesh state of this server. Only root can read
	// it. The default is "/etc/cloudfactory/mesh".
	MeshDir string
	// MeshPing sends one echo request from a mesh address to a mesh address and gives the
	// round-trip time. Nil means mesh.Ping. Tests replace it.
	MeshPing func(ctx context.Context, from, to netip.Addr, timeout time.Duration) (time.Duration, error)
	// MeshWait is the maximum time that SetMesh waits for the answers of the peers. The
	// default is 10 seconds.
	MeshWait time.Duration
	// HostSftpConfig is the SSH configuration of the host from release 0.1. The default is
	// "/etc/ssh/sshd_config.d/50-cloudfactory-sftp.conf".
	HostSftpConfig string

	// PanelDownload writes the content of a GET route of the panel to a writer, for example
	// the archive of an import (imports.go). Nil means that the agent cannot download from the
	// panel.
	PanelDownload func(ctx context.Context, path string, w io.Writer) (int64, error)
	// ImportHTTP downloads the archive of an import from a URL. Nil means a client that
	// connects only to public addresses (publicHTTP). Tests replace it.
	ImportHTTP *http.Client
	// AppHTTP downloads the archives of an app (appinstall.go). Nil means a client that
	// connects only to public addresses (publicHTTP). The agent always uses its own rules for
	// the redirects. Tests replace it.
	AppHTTP *http.Client

	// SavePlatform keeps the gVisor platform in the settings of the agent (ConfigureHost).
	SavePlatform func(platform string) error
	// SavePanelCA keeps the fingerprint of the root certificate of the panel CA in the
	// settings of the agent (SavePanelCAPin).
	SavePanelCA func(fingerprint string) error
	// EdgeImage is the image of the edge proxy of this agent version.
	EdgeImage string
	// Registry is the registry of the images of the release, for example "ghcr.io/itbm". The
	// update of the panel pulls the panel images from it (panelupdate.go).
	Registry string
	// PanelEvent sends a "running" event of a job to the panel. The update of the panel uses
	// it to check that the new panel API answers. Nil means no check.
	PanelEvent func(ctx context.Context, jobID string, step int) error
	// PanelUpdatePoll is the time between two checks of the panel after an update. The default
	// is 5 seconds.
	PanelUpdatePoll time.Duration
	// AgentBinary is the path of the program of the agent. The file manager and the search of
	// the logs start it as the Unix user of a website. The default is "/usr/local/bin/cf-agent".
	AgentBinary string
	// AccessLogs keeps the access log of the edge proxy for each website. The worker writes
	// it. nil means no access logs.
	AccessLogs *sitelogs.Store
	// LogShip sends the logs of the websites to the log forwarders of their customers. nil
	// means no log forwarding.
	LogShip *logship.Manager
	// VisitorStats counts the visitors of the websites that have statistics on, and Geo gives
	// the country of a visitor. nil means no visitor statistics.
	VisitorStats *visitorstats.Aggregator
	Geo          *visitorstats.Geo
	// TerminalPanel is the part of the client of the panel for the web terminal. Nil means
	// that the agent cannot open a terminal.
	TerminalPanel TerminalPanel
	// SSHPanel is the part of the client of the panel for the SSH shell. Nil means that the
	// agent does not serve the SSH shell.
	SSHPanel SSHPanel
	// CronLimit is the time limit of the command of a cron job. The default is 1 hour.
	CronLimit time.Duration
	// BuildLimit is the time limit of each step of a deploy that runs commands. The default
	// is 20 minutes.
	BuildLimit time.Duration

	// CgroupRoot is "/sys/fs/cgroup". Tests use a different directory.
	CgroupRoot string
	// Certificate gives the expiry time of the certificate of a domain. Tests replace it.
	Certificate func(ctx context.Context, domain string) (time.Time, error)
	// ServedCertificate gives the certificate chain that the edge proxy serves for a domain.
	// Nil means a TLS connection to the edge proxy. Tests replace it.
	ServedCertificate func(ctx context.Context, domain string) ([]*x509.Certificate, error)
	// PublicRoots are the public certificate authorities for the check of a certificate from
	// Let's Encrypt. Nil means the system roots. Tests replace them.
	PublicRoots *x509.CertPool
	// PanelCertificateWait is the time that the agent waits for a new certificate of the
	// panel, and PanelCertificatePoll is the time between two checks. The defaults are
	// 2 minutes and 2 seconds.
	PanelCertificateWait time.Duration
	PanelCertificatePoll time.Duration

	// dbMu protects dbReady and dbStart, and makes each change of the records of the customers
	// and of their database servers one step.
	dbMu sync.Mutex
	// valkeyMu makes the search for a free Valkey database number and its user one step.
	valkeyMu sync.Mutex
	sftpMu   sync.Mutex
	dnsMu    sync.Mutex
	// dbReady has the database servers that this agent process started and that answered.
	dbReady map[dbServer]bool
	// dbStart has one lock for each database server. The start and the removal of a database
	// server hold it.
	dbStart map[string]*sync.Mutex
	// netMu protects netReady, and makes each change of the firewall one step.
	netMu sync.Mutex
	// netReady is true when this agent process made sure that "lo" has the database network,
	// that the firewall has its rules, and that the user services have the time to stop.
	netReady bool
	// accessMu protects accessLoaded: the content of the database access file that the
	// kernel has.
	accessMu     sync.Mutex
	accessLoaded string
	// firewallMu makes each change of the firewall file of the installer one step. The mesh,
	// the networks, the database servers, the DNS server, the SFTP port and the mail server
	// all change this file (adversarial review, finding G7-04).
	firewallMu sync.Mutex
	// mailScanMu makes each change of the virus scan of incoming mail one step in the worker:
	// the job step "Set virus scan" and the part of RefreshMail for the virus scan.
	mailScanMu sync.Mutex
	// meshMu makes each change of the tunnels one step.
	meshMu sync.Mutex
	// networkMu makes each change of the networks one step in the worker.
	networkMu sync.Mutex
	// networkLoaded is the content of the firewall file of the networks that the kernel
	// has. networkWarned is set after the warning for a server with no firewall file. meshMu
	// protects the two.
	networkLoaded string
	networkWarned bool
	// agentRestarting is true when the previous agent binary is in place and the agent waits for
	// the other jobs before it starts again (G20). The jobs that change the agent or the panel
	// refuse to start in that time: they ran with this agent, and the agent then started again
	// with the previous binary.
	agentRestarting atomic.Bool
	// panelMu makes each change of the panel containers and each dump of the panel database
	// one step in the root helper (panelupdate.go).
	panelMu sync.Mutex
	// backupSlots limits the backups that operate at the same time (BackupSlots).
	backupSlots chan struct{}
	// packsMu protects packs: the packs whose runtimes the agent has loaded.
	packsMu   sync.Mutex
	packs     []packs.Pack
	rtMu      sync.RWMutex
	obs       observer
	cron      cronRuns
	commands  commandRuns
	terminals commandRuns
	// builderRuns is the pull of the builder image for the branch checks (branches.go).
	builderRuns builderRuns
	// sessionsMu protects sessions: the open sessions of the web terminal and of the SSH shell
	// (sitesession.go).
	sessionsMu sync.Mutex
	sessions   map[*siteSession]struct{}
	// sessionRuns counts the sessions that did not report their end.
	sessionRuns sync.WaitGroup
	// sshSlots counts the SSH sessions of each website, and sshOpen the SSH sessions of the
	// server. sshOpens limits the SSH sessions that each website opens each minute.
	// sshHandshaking counts the SSH connections that did not start a session yet.
	sshSlots       commandRuns
	sshOpens       siteRate
	sshOpen        atomic.Int32
	sshHandshaking atomic.Int32
	// sshPeerCred gives the user and the group of the SSH relay at the other end of a
	// connection. Nil means gate.PeerCred. Tests replace it.
	sshPeerCred func(conn net.Conn) (uid, gid uint32, err error)
	// sshMu protects sshListeners, the sockets of the SSH relay for each UID, and sshClosed.
	sshMu        sync.Mutex
	sshListeners map[int]*sshListener
	sshClosed    bool
}

// Images is the part of the shared image store that the actions use (images.Store).
type Images interface {
	Init(ctx context.Context) error
	Ensure(ctx context.Context, ref string) error
	// EnsureService is Ensure for the image of a database engine of this agent version. Only
	// the root helper calls it.
	EnsureService(ctx context.Context, ref string) error
	Prune(inUse []string) error
}

// runtime gives the gVisor settings. ConfigureHost can change the platform.
func (d *Deps) runtime() quadlet.Runtime {
	d.rtMu.RLock()
	defer d.rtMu.RUnlock()
	return d.Gvisor
}

// Site is what the agent knows about one website.
type Site struct {
	ID       string            `json:"id"`
	UnixUser string            `json:"unixUser"`
	Port     int               `json:"port"`
	Suffix   string            `json:"suffix"`
	Website  *agentv1.Website  `json:"-"`
	Raw      json.RawMessage   `json:"website"`
	Extra    map[string]string `json:"extra,omitempty"`
	// Stopped is true when the owner stopped the website. Then a change of the runtime does not
	// start it.
	Stopped bool `json:"stopped,omitempty"`
	// BandwidthBlocked is true while the panel blocks the web traffic of the website, because
	// the website used the bandwidth of its plan in the month (bandwidth.go). The edge route
	// then gives a page, and the container continues to operate.
	BandwidthBlocked bool `json:"bandwidthBlocked,omitempty"`
	// NextPort is the port of the new container while a change of the runtime is in work, or 0.
	// The state keeps it, so that no other website gets the same port in that time.
	NextPort int `json:"nextPort,omitempty"`
}

// State keeps the sites and their ports in a file, so that the agent knows them after a restart.
type State struct {
	Path string
	// Store keeps the state in a different place than the file at Path. The worker of the
	// agent sets it: only root can read the file, so the root helper reads and writes it.
	Store StateStore
	mu    sync.Mutex
	// FirstPort and LastPort are the host ports for the website containers.
	FirstPort, LastPort int
}

// StateStore reads and writes the content of the state file.
type StateStore interface {
	// Read gives the content. exists is false when there is no state.
	Read() (data []byte, exists bool, err error)
	Write(data []byte) error
}

// load gives the content of the state file. exists is false with no file.
func (s *State) load() ([]byte, bool, error) {
	if s.Store != nil {
		return s.Store.Read()
	}
	b, err := os.ReadFile(s.Path)
	if os.IsNotExist(err) {
		return nil, false, nil
	}
	return b, err == nil, err
}

// save writes the content of the state file in one step.
func (s *State) save(b []byte) error {
	if s.Store != nil {
		return s.Store.Write(b)
	}
	_, err := host.WriteFile(s.Path, string(b), 0o600)
	return err
}

type stateFile struct {
	Sites map[string]*Site `json:"sites"`
	// Databases has the record of each customer that has a website or a database server on
	// this server. The key is the ID of the customer in lower case.
	Databases map[string]*DatabaseInstance `json:"databases,omitempty"`
	// Network has the networks of the customers on this server, from the panel (network.go).
	Network *mesh.Network `json:"network,omitempty"`
	// Cron has the cron jobs of each website. The key is the ID of the website.
	Cron map[string][]CronEntry `json:"cron,omitempty"`
	// Storage has the storage host name and the storage instances (storage.go).
	Storage *StorageState `json:"storage,omitempty"`
}

// DatabaseInstance is what the agent knows about the database servers of one customer. The
// record stays while the customer has a website or a database server on this server.
type DatabaseInstance struct {
	// Number is the address number of the customer (quadlet.DatabaseAddress).
	Number int `json:"number"`
	// Websites are the IDs of the websites that can use the database servers of the customer.
	Websites []string `json:"websites"`
	// Servers are the database servers of the customer. The key is the ID of the database
	// server in lower case.
	Servers map[string]*DatabaseServer `json:"servers,omitempty"`
}

// DatabaseServer is what the agent knows about one database server of a customer.
type DatabaseServer struct {
	// Engine is "mariadb", "postgresql", "valkey" or the slug of a database pack.
	Engine string `json:"engine"`
	// Version is the version of a pack engine, for example "8.4". It does not change.
	Version string `json:"version,omitempty"`
	// Port is the port of the database server on the address of its customer.
	Port int `json:"port"`
	// The limits of the container. 0 means no limit.
	VCPUs       float64 `json:"vcpus,omitempty"`
	MemoryBytes int64   `json:"memoryBytes,omitempty"`
	DiskBytes   int64   `json:"diskBytes,omitempty"`
	// Held is true while the database server moves to or from this server. The agent does
	// not start a held database server: not for a job of a website, not for a backup and
	// not after a restart. Before, such a start gave a copy of files that changed, or
	// writes on the old server that the move lost (adversarial review, findings A4-01,
	// G4-02 and G4-07). Only the jobs of the move and SetDatabaseServer change it.
	Held bool `json:"held,omitempty"`
}

func (s *State) read() (stateFile, error) {
	f := stateFile{Sites: map[string]*Site{}}
	b, exists, err := s.load()
	if err != nil || !exists {
		return f, err
	}
	if err := json.Unmarshal(b, &f); err != nil {
		return f, err
	}
	for _, site := range f.Sites {
		site.Website = &agentv1.Website{}
		if len(site.Raw) > 0 {
			if err := unmarshalWebsite(site.Raw, site.Website); err != nil {
				return f, err
			}
		}
	}
	return f, nil
}

func (s *State) write(f stateFile) error {
	for _, site := range f.Sites {
		raw, err := marshalWebsite(site.Website)
		if err != nil {
			return err
		}
		site.Raw = raw
	}
	b, err := json.MarshalIndent(f, "", "  ")
	if err != nil {
		return err
	}
	return s.save(b)
}

// Get gives a copy of a site, or nil.
func (s *State) Get(id string) (*Site, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return nil, err
	}
	return f.Sites[id], nil
}

// All gives all sites.
func (s *State) All() ([]*Site, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return nil, err
	}
	out := make([]*Site, 0, len(f.Sites))
	for _, site := range f.Sites {
		out = append(out, site)
	}
	return out, nil
}

// Put records a site.
func (s *State) Put(site *Site) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	f.Sites[site.ID] = site
	return s.write(f)
}

// Delete removes a site.
func (s *State) Delete(id string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	delete(f.Sites, id)
	delete(f.Cron, id)
	return s.write(f)
}

// freePort gives a port that no site uses and that no change of a runtime has taken. The
// caller holds the lock and records the port before it releases the lock.
func (s *State) freePort(f stateFile) (int, error) {
	used := map[int]bool{}
	for _, site := range f.Sites {
		used[site.Port] = true
		if site.NextPort != 0 {
			used[site.NextPort] = true
		}
	}
	for p := s.FirstPort; p <= s.LastPort; p++ {
		if !used[p] {
			return p, nil
		}
	}
	return 0, fmt.Errorf("actions: no free port from %d to %d", s.FirstPort, s.LastPort)
}

// Reserve records a site and gives its port. A site that the state knows keeps its port. A new
// site gets a free port. The search and the record are one step with one lock. The runner
// starts the jobs of different websites at the same time, and with two steps two websites
// could get the same port (audit finding B6).
func (s *State) Reserve(site *Site) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return 0, err
	}
	if old := f.Sites[site.ID]; old != nil {
		site.Port = old.Port
	} else if site.Port, err = s.freePort(f); err != nil {
		return 0, err
	}
	f.Sites[site.ID] = site
	return site.Port, s.write(f)
}

// ReserveNext takes a second port for a site and records it in the same step. A change of the
// runtime starts the new container on this port while the old container continues. The port
// stays taken until the change is complete (Put) or stops (ReleaseNext). A port from a change
// that did not end, for example because the agent stopped, is used again.
func (s *State) ReserveNext(id string) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return 0, err
	}
	site := f.Sites[id]
	if site == nil {
		return 0, fmt.Errorf("actions: the state does not have the website %s", id)
	}
	if site.NextPort != 0 {
		return site.NextPort, nil
	}
	if site.NextPort, err = s.freePort(f); err != nil {
		return 0, err
	}
	return site.NextPort, s.write(f)
}

// ReleaseNext gives the second port of a site back after a change of the runtime that failed.
func (s *State) ReleaseNext(id string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	site := f.Sites[id]
	if site == nil || site.NextPort == 0 {
		return nil
	}
	site.NextPort = 0
	return s.write(f)
}

// WebsitePortMin and WebsitePortMax are the limits of the host ports of the website
// containers on the private service address.
const (
	WebsitePortMin = 20000
	WebsitePortMax = 29999
)

// NewState gives a State in the data directory.
func NewState(dataDir string) *State {
	return &State{Path: filepath.Join(dataDir, "sites.json"), FirstPort: WebsitePortMin, LastPort: WebsitePortMax}
}
