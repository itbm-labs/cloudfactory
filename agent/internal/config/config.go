// Package config reads the settings of the agent from /etc/cloudfactory/agent.json.
package config

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"

	"github.com/itbm/cloudfactory/agent/internal/gvisor"
	"github.com/itbm/cloudfactory/agent/internal/pki"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// DefaultPath is where "cf-agent join" writes the settings.
const DefaultPath = "/etc/cloudfactory/agent.json"

type Config struct {
	// PanelURL is the address of the panel, for example "https://panel.example.com".
	PanelURL string `json:"panelUrl"`
	// AgentToken authenticates the agent to the panel. The panel gives it at join.
	AgentToken string `json:"agentToken"`
	// ServerID is the ID of this server in the panel.
	ServerID string `json:"serverId"`
	// Listen is the address of the agent port, for example ":7443".
	Listen string `json:"listen"`
	// PanelCertificateSHA256 is the fingerprint of the client certificate of the panel.
	// The agent accepts calls only from a client with this certificate (FR-1706).
	PanelCertificateSHA256 string `json:"panelCertificateSha256"`
	// PanelServerCertificateSHA256 is the fingerprint of the certificate of the HTTPS port of
	// the panel API. Only the agent on the panel server has it: PanelURL is then the service
	// address, which has no public name, and the agent accepts only this certificate. When it
	// is empty, the agent checks the certificate of the panel domain in the usual way.
	PanelServerCertificateSHA256 string `json:"panelServerCertificateSha256,omitempty"`
	// PanelCASHA256 is the fingerprint of the root certificate of the panel CA. The agent then
	// also accepts a certificate of the panel domain from that CA (pki.PinnedCA). It is for a
	// panel that has a certificate from its own CA, not from Let's Encrypt.
	PanelCASHA256 string `json:"panelCaSha256,omitempty"`
	// Registry is the registry of the Cloudfactory images. Set a mirror here (FR-1813).
	Registry string `json:"registry"`
	// GVisorPlatform is "systrap" (the default) or "kvm" on bare metal (FR-310).
	GVisorPlatform string `json:"gvisorPlatform"`
	// GVisorVersion is the gVisor release that the agent installs, for example "20261019.0".
	GVisorVersion string `json:"gvisorVersion"`
	// DataDir holds the state of the agent: certificates and finished jobs.
	DataDir string `json:"dataDir"`
	// SitesDir holds the files of each website, one directory for each Unix user.
	SitesDir string `json:"sitesDir"`
	// CaddyAdmin is the address of the Caddy admin API: a Unix socket (CF-13).
	CaddyAdmin string `json:"caddyAdmin"`
	// ReleaseURL is where the agent downloads new agent binaries.
	ReleaseURL string `json:"releaseUrl"`
	// ReportSeconds is the time between two host reports.
	ReportSeconds int `json:"reportSeconds"`
	// SftpPort is the public port of the SFTP container of the websites. The default is 2200.
	// Port 22 stays for the SSH service of the host. After a change, restart cf-agent.
	SftpPort int `json:"sftpPort,omitempty"`
	// PublicAddresses are the public IP addresses of a server behind NAT, for example on a
	// cloud provider. The DNS check accepts them as addresses of this server.
	PublicAddresses []string `json:"publicAddresses,omitempty"`
	// JobTimeoutMinutes is the maximum time of a job. The default is 30 minutes.
	JobTimeoutMinutes int `json:"jobTimeoutMinutes,omitempty"`
	// LongJobTimeoutMinutes is the maximum time of a backup, a restore, a copy of a website
	// or an installation of host updates. The default is 170 minutes. The panel fails a job
	// that has no result after 3 hours, so a larger value has no effect.
	LongJobTimeoutMinutes int `json:"longJobTimeoutMinutes,omitempty"`
	// ValkeyBackups puts the Valkey databases in the backups of the websites. It is off by
	// default. After a change, restart cf-agent.
	ValkeyBackups bool `json:"valkeyBackups,omitempty"`
	// ManageTrial lets the agent use the management program /cf/manage of an engine image,
	// the trial of the contract cf-database/1. It is off by default. After a change, restart
	// cf-agent.
	ManageTrial bool `json:"manageTrial,omitempty"`
	// GeoIP is the country database of the visitor statistics (docs/visitor-statistics.md):
	// "download" (the default) downloads the DB-IP Country Lite database each month while a
	// website has statistics on, "off" turns the countries off, and an absolute path is a
	// local MaxMind DB file of countries, for example GeoLite2-Country.mmdb. After a change,
	// restart cf-agent.
	GeoIP string `json:"geoip,omitempty"`
}

// Defaults gives the values for the settings that the file does not set.
func Defaults() Config {
	return Config{
		Listen: ":7443",
		// Audit finding S12: the registry of the project. "cf-agent join --registry" and the
		// installation script set the registry of the installation.
		Registry:       "ghcr.io/itbm-labs",
		GVisorPlatform: "systrap",
		GVisorVersion:  gvisor.Version,
		DataDir:        "/var/lib/cloudfactory",
		SitesDir:       "/srv/cloudfactory/sites",
		CaddyAdmin:     "unix:///var/lib/cloudfactory/caddy-admin/admin.sock",
		ReleaseURL:     "https://github.com/itbm-labs/cloudfactory/releases/download",
		ReportSeconds:  60,
		SftpPort:       quadlet.DefaultSftpPort,
	}
}

// Load reads the file and puts the defaults in the empty settings.
func Load(path string) (Config, error) {
	c := Defaults()
	b, err := os.ReadFile(path)
	if err != nil {
		return c, err
	}
	if err := json.Unmarshal(b, &c); err != nil {
		return c, fmt.Errorf("read %s: %w", path, err)
	}
	return c, c.Check()
}

// Check makes sure that the settings that the agent needs are set.
func (c Config) Check() error {
	var errs []error
	if c.PanelURL == "" {
		errs = append(errs, errors.New("panelUrl is not set"))
	}
	if c.AgentToken == "" {
		errs = append(errs, errors.New("agentToken is not set; run cf-agent join"))
	}
	if c.PanelServerCertificateSHA256 != "" {
		if err := pki.CheckFingerprint(c.PanelServerCertificateSHA256); err != nil {
			errs = append(errs, fmt.Errorf("panelServerCertificateSha256: %w", err))
		}
	}
	if c.PanelCASHA256 != "" {
		if err := pki.CheckFingerprint(c.PanelCASHA256); err != nil {
			errs = append(errs, fmt.Errorf("panelCaSha256: %w", err))
		}
	}
	if c.GVisorPlatform != "systrap" && c.GVisorPlatform != "kvm" {
		errs = append(errs, fmt.Errorf("gvisorPlatform must be systrap or kvm, not %q", c.GVisorPlatform))
	}
	if err := validate.SftpPort(c.SftpPort); err != nil {
		errs = append(errs, fmt.Errorf("sftpPort: %w", err))
	}
	if c.JobTimeoutMinutes < 0 || c.LongJobTimeoutMinutes < 0 {
		errs = append(errs, errors.New("jobTimeoutMinutes and longJobTimeoutMinutes must not be negative"))
	}
	if c.GeoIP != "" && c.GeoIP != "download" && c.GeoIP != "off" && !filepath.IsAbs(c.GeoIP) {
		errs = append(errs, fmt.Errorf("geoip must be download, off or the absolute path of a file, not %q", c.GeoIP))
	}
	return errors.Join(errs...)
}

// Save writes the file. It holds the agent token, so only root can read a new file. A file
// that exists keeps its group and its mode: the agent service gives the group of its worker
// the right to read the file.
func Save(path string, c Config) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	b, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	// Each save has its own temporary file (mode 0600). With one fixed name, two saves at
	// the same time could leave a part of a file as the settings (adversarial review,
	// finding G1-09).
	f, err := os.CreateTemp(filepath.Dir(path), filepath.Base(path)+".*.tmp")
	if err != nil {
		return err
	}
	tmp := f.Name()
	_, err = f.Write(append(b, '\n'))
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		os.Remove(tmp)
		return err
	}
	defer os.Remove(tmp)
	if old, err := os.Lstat(path); err == nil && old.Mode().IsRegular() {
		if st, ok := old.Sys().(*syscall.Stat_t); ok && os.Geteuid() == 0 {
			if err := os.Chown(tmp, int(st.Uid), int(st.Gid)); err != nil {
				return err
			}
		}
		// Never more than the owner and the group, and never a write right for the group.
		if err := os.Chmod(tmp, old.Mode().Perm()&0o640); err != nil {
			return err
		}
	}
	return os.Rename(tmp, path)
}

// CertFile is the certificate of the agent port.
func (c Config) CertFile() string { return filepath.Join(c.DataDir, "pki", "agent.crt") }

// KeyFile is the private key of the agent port.
func (c Config) KeyFile() string { return filepath.Join(c.DataDir, "pki", "agent.key") }
