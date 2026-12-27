package actions

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
	"github.com/itbm/cloudfactory/agent/internal/wsock"
)

// The web terminal (FR-802): a user of the panel opens a shell in the container of a website in
// the browser. The shell is a session of the website (sitesession.go), the same as an SSH shell.
//
// The browser and the agent both connect to the terminal relay of the panel (internal/relay).
// The agent connects out, so the server needs no new open port. The worker copies the keys from
// the browser to the shell and the output of the shell to the browser (relayPeer).

const (
	// terminalSiteSlots is the number of terminals of one website that are open at the same time.
	terminalSiteSlots = 2
	// terminalPairWait is the longest time that the job waits for the browser. The relay waits
	// one minute.
	terminalPairWait = 75 * time.Second
	// terminalIdle closes the shell when it waits at the prompt for this time (TMOUT of bash).
	// The relay closes the session after the same time with no input.
	terminalIdle = 30 * time.Minute
	// terminalMax is the longest time of a session. The relay has the same limit.
	terminalMax = 12 * time.Hour
)

// TerminalPanel is the part of the client of the panel for the web terminal (panel.Client).
type TerminalPanel interface {
	SessionLog
	// Dialer gives the TLS settings and the dial function for the connection to the relay.
	Dialer() (*tls.Config, func(ctx context.Context, network, address string) (net.Conn, error))
}

// The texts of the end of a session. The browser shows them.
const (
	terminalShellEnded = "The shell ended."
	terminalStopped    = "The agent of the server stopped. Open the terminal again."
	terminalNoLog      = "The terminal closed, because the panel did not get the command log."
)

// OpenTerminal opens a shell in the container of a website for the web terminal. The job
// succeeds when the browser is connected and the shell started. The session then continues
// apart from the job.
func (d *Deps) OpenTerminal(req *agentv1.OpenTerminalRequest) (jobs.Job, error) {
	var size execx.TerminalSize
	if req.GetCols() > 0 && req.GetRows() > 0 {
		size = execx.TerminalSize{Cols: uint16(min(req.GetCols(), 65535)), Rows: uint16(min(req.GetRows(), 65535))}
	}
	err := errors.Join(validate.ID(req.GetJobId()), validate.ID(req.GetWebsiteId()), validate.ID(req.GetSessionId()), checkRelayURL(req.GetRelayUrl()))
	if err == nil && (req.GetTicket() == "" || len(req.GetTicket()) > 100 || strings.ContainsAny(req.GetTicket(), " \r\n")) {
		err = errors.New("the ticket of the terminal is not valid")
	}
	if err == nil && !size.Valid() {
		err = fmt.Errorf("the terminal size %dx%d is not valid", req.GetCols(), req.GetRows())
	}
	if err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: "terminal:" + req.GetJobId(), Steps: []jobs.Step{
		{Name: "Open the terminal", Do: func(ctx context.Context) error {
			site, err := d.State.Get(req.GetWebsiteId())
			if err != nil {
				return err
			}
			if site == nil {
				return ErrUnknownWebsite
			}
			if site.Stopped {
				return errors.New("the website is stopped; start it first")
			}
			if d.Gate == nil || d.TerminalPanel == nil {
				return errors.New("this agent cannot open a terminal")
			}
			if !d.terminals.start(site.ID, terminalSiteSlots) {
				return fmt.Errorf("%d terminals of this website are open now; close one first", terminalSiteSlots)
			}
			s, peer, err := d.startTerminal(ctx, req, site, size)
			if err != nil {
				d.terminals.end(site.ID)
				return err
			}
			go peer.read(s)
			go s.run()
			return nil
		}},
	}, Result: func() map[string]any {
		return map[string]any{"sessionId": req.GetSessionId()}
	}}, nil
}

// checkRelayURL checks the address of the relay: HTTPS, or HTTP to the relay port on the
// private service address of the panel server.
func checkRelayURL(raw string) error {
	u, err := url.Parse(raw)
	if err != nil || u.User != nil || u.RawQuery != "" || u.Fragment != "" || strings.Trim(u.Path, "/") != "" || u.Hostname() == "" {
		return fmt.Errorf("the address of the terminal relay %q is not valid", raw)
	}
	switch u.Scheme {
	case "https":
		return nil
	case "http":
		if u.Host == net.JoinHostPort(quadlet.ServiceAddress, strconv.Itoa(quadlet.PanelTerminalPort)) {
			return nil
		}
	}
	return fmt.Errorf("the address of the terminal relay %q must use HTTPS", raw)
}

// startTerminal connects to the relay, waits for the browser and starts the shell.
func (d *Deps) startTerminal(ctx context.Context, req *agentv1.OpenTerminalRequest, site *Site, size execx.TerminalSize) (*siteSession, relayPeer, error) {
	tlsConfig, dial := d.TerminalPanel.Dialer()
	address := strings.TrimRight(req.GetRelayUrl(), "/") + "/api/terminal/" + req.GetSessionId() + "/" + "agent"
	conn, err := wsock.Dial(ctx, address, wsock.Options{Header: http.Header{"Authorization": {"Bearer " + req.GetTicket()}}, TLS: tlsConfig, DialContext: dial})
	if err != nil {
		return nil, relayPeer{}, fmt.Errorf("connect to the terminal relay of the panel: %w", err)
	}
	// The relay sends {"type":"paired"} when the browser is connected.
	conn.SetReadDeadline(time.Now().Add(terminalPairWait))
	kind, msg, err := conn.ReadMessage()
	if err == nil && (kind != wsock.Text || string(msg) != `{"type":"paired"}`) {
		err = errors.New("the relay sent an unknown message")
	}
	if err != nil {
		conn.Close()
		var ce *wsock.CloseError
		if errors.As(err, &ce) && ce.Reason != "" {
			return nil, relayPeer{}, errors.New(ce.Reason)
		}
		return nil, relayPeer{}, fmt.Errorf("the browser did not connect to the terminal: %w", err)
	}
	conn.SetReadDeadline(time.Time{})

	peer := relayPeer{conn: conn}
	s, err := d.startSession(ctx, sessionSpec{ID: req.GetSessionId(), Site: site, Kind: "web", Mode: modeWeb,
		PTY: true, Size: size, Term: "xterm-256color", Log: d.TerminalPanel,
		Release: func() { d.terminals.end(site.ID) }, StoppedText: terminalStopped, Max: terminalMax}, peer)
	if err != nil {
		conn.WriteClose(wsock.CloseGoingAway, "The shell did not start.")
		conn.Close()
		return nil, relayPeer{}, fmt.Errorf("start the shell: %w", err)
	}
	return s, peer, nil
}

// relayPeer is the browser of a session of the web terminal, through the relay of the panel.
type relayPeer struct {
	conn *wsock.Conn
}

// Output sends the output of the shell to the browser.
func (p relayPeer) Output(b []byte) error { return p.conn.WriteMessage(wsock.Binary, b) }

// ErrOutput has no use: the shell runs in a pseudo-terminal.
func (p relayPeer) ErrOutput([]byte) error { return nil }

// Finish sends the exit code of the shell, or the reason why the agent closed the terminal.
func (p relayPeer) Finish(reason string, exit *int) {
	if exit != nil {
		p.conn.WriteMessage(wsock.Text, fmt.Appendf(nil, `{"type":"exit","code":%d}`, *exit))
		p.conn.WriteClose(wsock.CloseNormal, reason)
	} else {
		p.conn.WriteClose(wsock.CloseGoingAway, reason)
	}
	p.conn.Close()
}

// read copies the keys of the browser to the shell. A text message is a new size of the
// terminal: {"type":"resize","cols":100,"rows":30}.
func (p relayPeer) read(s *siteSession) {
	for {
		kind, msg, err := p.conn.ReadMessage()
		if err != nil {
			reason := "The browser closed the terminal."
			var ce *wsock.CloseError
			if errors.As(err, &ce) && ce.Reason != "" {
				reason = ce.Reason
			}
			s.end(reason, nil)
			return
		}
		if kind == wsock.Binary {
			if err := s.input(msg); err != nil {
				return
			}
			continue
		}
		var m struct {
			Type string `json:"type"`
			Cols int    `json:"cols"`
			Rows int    `json:"rows"`
		}
		if json.Unmarshal(msg, &m) == nil && m.Type == "resize" && m.Cols > 0 && m.Rows > 0 && m.Cols < 65536 && m.Rows < 65536 {
			s.resize(execx.TerminalSize{Cols: uint16(m.Cols), Rows: uint16(m.Rows)})
		}
	}
}
