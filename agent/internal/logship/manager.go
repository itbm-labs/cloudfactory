package logship

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// Manager has one shipper for each forwarder that is on. It keeps the forwarders of each
// website in a file of the worker: <Dir>/<website ID>.json, mode 0600. It reads all files when
// it starts.
type Manager struct {
	// Dir is the directory of the files. Only the worker can open it.
	Dir string
	// Hostname is the name of the server in the entries. Empty means the host name of the
	// system.
	Hostname string
	// Follow writes the new lines of the log of the containers of a website to out, as JSON
	// lines (sitelogs.Followed), until ctx ends. The agent starts "cf-agent log-follow" as the
	// Unix user of the website. Nil means no output and no errors.
	Follow func(ctx context.Context, unixUser string, out io.Writer) error

	mu    sync.Mutex
	ctx   context.Context
	sites map[string]*running
	// routes has the shippers of each website and source, for the entries. The receiver of the
	// access log reads it with no lock, so that it never waits.
	routes atomic.Pointer[map[string]map[string][]*shipper]
	// opts are the limits. The zero value means defaultOptions.
	opts options
	// queued is the size of the entries in the queues and the batches of all shippers.
	queued atomic.Int64
}

// running is the log forwarding of one website.
type running struct {
	site     Site
	shippers map[string]*shipper
	// follow stops the reader of the log of the containers. Nil when no forwarder sends the
	// output or the errors.
	follow     context.CancelFunc
	followDone chan struct{}
	followUser string
}

func (m *Manager) options() options {
	if m.opts.queue == 0 {
		return defaultOptions
	}
	return m.opts
}

func (m *Manager) info(s *Site) siteInfo {
	h := m.Hostname
	if h == "" {
		h = hostname()
	}
	return siteInfo{websiteID: s.WebsiteID, websiteName: s.WebsiteName, hostname: h}
}

// Run reads the files and starts the forwarders. It stops all forwarders when ctx ends.
func (m *Manager) Run(ctx context.Context) {
	m.mu.Lock()
	m.ctx = ctx
	sites, err := m.load()
	if err != nil {
		slog.Error("read the log forwarders", "err", err)
	}
	for _, s := range sites {
		m.apply(s)
	}
	m.mu.Unlock()
	<-ctx.Done()
	m.mu.Lock()
	defer m.mu.Unlock()
	for id := range m.sites {
		m.stopSite(id)
	}
	m.publish()
}

// load reads the files of the directory. A file that is not valid does not stop the others.
func (m *Manager) load() ([]Site, error) {
	entries, err := os.ReadDir(m.Dir)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out []Site
	for _, e := range entries {
		id, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok || !e.Type().IsRegular() || validate.ID(id) != nil {
			continue
		}
		b, err := os.ReadFile(filepath.Join(m.Dir, e.Name()))
		var s Site
		if err == nil {
			err = json.Unmarshal(b, &s)
		}
		if err == nil {
			err = s.Check()
		}
		if err == nil && s.WebsiteID != id {
			err = errors.New("the file has the forwarders of a different website")
		}
		if err != nil {
			slog.Warn("a file of the log forwarders is not valid", "file", e.Name(), "err", err)
			continue
		}
		out = append(out, s)
	}
	return out, nil
}

// Set saves the forwarders of a website, and starts, changes and stops its shippers. An empty
// list removes the file.
func (m *Manager) Set(s Site) error {
	if err := s.Check(); err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if len(s.Forwarders) == 0 {
		if err := m.removeFile(s.WebsiteID); err != nil {
			return err
		}
	} else if err := m.write(s); err != nil {
		return err
	}
	if m.ctx != nil {
		m.apply(s)
	}
	return nil
}

// Remove stops the forwarders of a website and removes its file, for example when the agent
// removes the website.
func (m *Manager) Remove(websiteID string) error {
	if err := validate.ID(websiteID); err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	m.stopSite(websiteID)
	m.publish()
	return m.removeFile(websiteID)
}

func (m *Manager) path(websiteID string) string { return filepath.Join(m.Dir, websiteID+".json") }

func (m *Manager) removeFile(websiteID string) error {
	err := os.Remove(m.path(websiteID))
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	return err
}

// write writes the file of a website atomically, with mode 0600: a new file, then a rename.
func (m *Manager) write(s Site) error {
	if err := os.MkdirAll(m.Dir, 0o700); err != nil {
		return err
	}
	b, err := json.Marshal(s)
	if err != nil {
		return err
	}
	f, err := os.CreateTemp(m.Dir, ".tmp-*")
	if err != nil {
		return err
	}
	tmp := f.Name()
	defer os.Remove(tmp)
	err = f.Chmod(0o600)
	if err == nil {
		_, err = f.Write(b)
	}
	if err == nil {
		err = f.Sync()
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return fmt.Errorf("save the log forwarders: %w", err)
	}
	return os.Rename(tmp, m.path(s.WebsiteID))
}

// apply starts, changes and stops the shippers of a website. The caller holds m.mu.
func (m *Manager) apply(s Site) {
	if m.sites == nil {
		m.sites = map[string]*running{}
	}
	r := m.sites[s.WebsiteID]
	if r == nil {
		r = &running{shippers: map[string]*shipper{}}
		m.sites[s.WebsiteID] = r
	}
	info := m.info(&s)
	wanted := map[string]bool{}
	for _, f := range s.Forwarders {
		if !f.Enabled {
			continue
		}
		wanted[f.ID] = true
		if old := r.shippers[f.ID]; old != nil {
			if reflect.DeepEqual(old.fwd, f) && old.site == info {
				continue
			}
			old.stop()
			delete(r.shippers, f.ID)
		}
		sh, err := startShipper(m.ctx, f, info, m.options(), &m.queued)
		if err != nil {
			slog.Warn("start a log forwarder", "website", s.WebsiteID, "forwarder", f.ID, "err", err)
			continue
		}
		r.shippers[f.ID] = sh
	}
	for id, sh := range r.shippers {
		if !wanted[id] {
			sh.stop()
			delete(r.shippers, id)
		}
	}
	r.site = s
	follow := ""
	for _, sh := range r.shippers {
		if sh.fwd.wants(sitelogs.SourceOutput) || sh.fwd.wants(sitelogs.SourceError) {
			follow = s.UnixUser
		}
	}
	if m.Follow == nil {
		follow = ""
	}
	if r.follow != nil && r.followUser != follow {
		r.follow()
		<-r.followDone
		r.follow, r.followDone, r.followUser = nil, nil, ""
	}
	if follow != "" && r.follow == nil {
		ctx, cancel := context.WithCancel(m.ctx)
		r.follow, r.followDone, r.followUser = cancel, make(chan struct{}), follow
		go m.followSite(ctx, s.WebsiteID, follow, r.followDone)
	}
	if len(r.shippers) == 0 && r.follow == nil {
		delete(m.sites, s.WebsiteID)
	}
	m.publish()
}

// stopSite stops the shippers and the reader of a website. The caller holds m.mu.
func (m *Manager) stopSite(websiteID string) {
	r := m.sites[websiteID]
	if r == nil {
		return
	}
	if r.follow != nil {
		r.follow()
		<-r.followDone
	}
	for _, sh := range r.shippers {
		sh.stop()
	}
	delete(m.sites, websiteID)
}

// publish makes the table of the routes again. The caller holds m.mu.
func (m *Manager) publish() {
	routes := map[string]map[string][]*shipper{}
	for id, r := range m.sites {
		bySource := map[string][]*shipper{}
		for _, sh := range r.shippers {
			for _, source := range sh.fwd.Sources {
				bySource[source] = append(bySource[source], sh)
			}
		}
		routes[id] = bySource
	}
	m.routes.Store(&routes)
}

// route gives an entry to each shipper of the website that sends its source. It never waits.
func (m *Manager) route(websiteID string, e Entry) {
	routes := m.routes.Load()
	if routes == nil {
		return
	}
	for _, sh := range (*routes)[websiteID][e.Source] {
		sh.offer(e)
	}
}

// Access gives an entry of the access log to the forwarders of its website. It is a tap of the
// receiver of the access log (sitelogs.Receiver.Taps), so it never waits.
func (m *Manager) Access(website string, a sitelogs.Access) {
	m.route(website, Entry{At: a.At, Source: sitelogs.SourceAccess, Access: &a})
}

// States gives the state of each forwarder of a website that is on.
func (m *Manager) States(websiteID string) []State {
	m.mu.Lock()
	defer m.mu.Unlock()
	r := m.sites[websiteID]
	if r == nil {
		return nil
	}
	var out []State
	for _, f := range r.site.Forwarders {
		if sh := r.shippers[f.ID]; sh != nil {
			out = append(out, sh.state())
		}
	}
	return out
}

// testTimeout is the time limit of a test entry.
const testTimeout = 15 * time.Second

// Test sends one test entry to a forwarder now. The forwarder does not need to be on.
func (m *Manager) Test(ctx context.Context, websiteID, websiteName string, f Forwarder) error {
	if err := errors.Join(validate.ID(websiteID), validate.WebsiteName(websiteName), f.Check()); err != nil {
		return err
	}
	info := m.info(&Site{WebsiteID: websiteID, WebsiteName: websiteName})
	snd, err := newSender(&f, info)
	if err != nil {
		return err
	}
	defer snd.close()
	ctx, cancel := context.WithTimeout(ctx, testTimeout)
	defer cancel()
	entry := Entry{At: time.Now().UTC(), Source: sitelogs.SourceOutput, Text: "Cloudfactory test entry: the log forwarding of " + info.label() + " works."}
	if err := snd.send(ctx, []Entry{entry}); err != nil {
		return errors.New(errorText(err, f.Credentials.secrets()))
	}
	return nil
}
