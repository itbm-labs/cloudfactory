package panel

import (
	"context"
	"crypto/tls"
	"errors"
	"net"
	"net/http"
	"time"
)

// TerminalCommand is one command that a user typed in the web terminal of a website.
type TerminalCommand struct {
	Command string    `json:"command"`
	At      time.Time `json:"at"`
}

// TerminalEnd is the end of a session of the web terminal.
type TerminalEnd struct {
	// Reason is the text that the browser showed, for example "The shell ended.".
	Reason string `json:"reason"`
	// ExitCode is the exit code of the shell, or nil when the shell did not end by itself.
	ExitCode *int `json:"exitCode"`
	// Commands are the commands that the panel did not get yet.
	Commands []TerminalCommand `json:"commands"`
	// Recording is the output of the terminal in the asciicast v2 format, and RecordingCut is
	// true when the recording stopped at its maximum size.
	Recording    string    `json:"recording"`
	RecordingCut bool      `json:"recordingCut"`
	StartedAt    time.Time `json:"startedAt"`
	EndedAt      time.Time `json:"endedAt"`
}

// SSHSession is a request for a session of the SSH shell of a website. The panel checks that
// the website can have it, and makes the session and its first log line.
type SSHSession struct {
	WebsiteID string `json:"websiteId"`
	UnixUser  string `json:"unixUser"`
	// Mode is "shell", "command", "exec" or "sftp".
	Mode string `json:"mode"`
	// Command is the log line of the command, or "" when the log has no line at the start.
	Command string `json:"command,omitempty"`
	// Term, Cols and Rows are the terminal type and the size of a session with a terminal.
	Term string `json:"term,omitempty"`
	Cols int    `json:"cols,omitempty"`
	Rows int    `json:"rows,omitempty"`
	// ClientAddress is the IP address of the SSH client.
	ClientAddress string `json:"clientAddress,omitempty"`
}

// OpenSSHSession asks the panel for a session of the SSH shell, and gives the ID of the
// session. The commands and the end of the session then use the routes of the terminal
// sessions. A refusal of the panel is a *StatusError with the reason in Message. The client
// does not try a session again when the panel has too many requests (429): the SSH client
// does not wait, and the next requests of the server do not add to the load.
func (c *Client) OpenSSHSession(ctx context.Context, s SSHSession) (string, error) {
	var resp struct {
		SessionID string `json:"sessionId"`
	}
	if err := c.send(ctx, "/api/agent/v1/ssh-sessions", s, &resp, false); err != nil {
		return "", err
	}
	if resp.SessionID == "" {
		return "", errors.New("panel: /api/agent/v1/ssh-sessions: the answer has no session ID")
	}
	return resp.SessionID, nil
}

// TerminalCommands adds commands to the command log of a session of the web terminal. With no
// command, the report tells the panel that the session is open. The panel refuses a list that
// is null, so the client sends an empty list.
func (c *Client) TerminalCommands(ctx context.Context, sessionID string, commands []TerminalCommand) error {
	if commands == nil {
		commands = []TerminalCommand{}
	}
	return c.post(ctx, "/api/agent/v1/terminal-sessions/"+sessionID+"/commands", map[string]any{"commands": commands}, nil)
}

// TerminalEnd reports the end of a session of the web terminal, with its recording.
func (c *Client) TerminalEnd(ctx context.Context, sessionID string, e TerminalEnd) error {
	if e.Commands == nil {
		e.Commands = []TerminalCommand{}
	}
	return c.post(ctx, "/api/agent/v1/terminal-sessions/"+sessionID+"/end", e, nil)
}

// Dialer gives the TLS settings and the dial function of the client, for a connection that is
// not HTTP, for example the WebSocket of the terminal relay. The connection then has the same
// checks of the certificate of the panel as the reports.
func (c *Client) Dialer() (*tls.Config, func(ctx context.Context, network, address string) (net.Conn, error)) {
	tr, ok := c.HTTP.Transport.(*http.Transport)
	if !ok {
		return nil, nil
	}
	return tr.TLSClientConfig, tr.DialContext
}
