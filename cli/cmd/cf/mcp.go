package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"os"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
	"github.com/itbm/cloudfactory/cli/internal/mcp"
)

const mcpUsage = `cf mcp serves the panel API to an AI tool with the Model Context Protocol (MCP). The
AI tool starts cf mcp, and sends JSON-RPC messages on stdin. cf mcp writes the answers on
stdout and its log on stderr. It uses CF_PANEL and CF_TOKEN, or the saved sign-in.

Usage:
  cf mcp [--allow-writes] [--tools NAME,NAME]

Flags:
  --allow-writes   Also offer the tools that change data, for example set_website_power.
                   Without this flag, cf mcp is read-only.
  --tools LIST     Offer only these tools, with commas between them.

cf mcp offers only the tools of the scopes of the token. Use an API token with only read
scopes, for example:
  cf tokens create --name "AI assistant" --scope websites:read,dns:read,backups:read --days 30

Claude Desktop: add the server to claude_desktop_config.json:
  {"mcpServers": {"cloudfactory": {"command": "cf", "args": ["mcp"],
    "env": {"CF_PANEL": "https://panel.example.com", "CF_TOKEN": "TOKEN"}}}}

Claude Code:
  claude mcp add cloudfactory -e CF_PANEL=https://panel.example.com -e CF_TOKEN=TOKEN -- cf mcp

The model can act on what it reads. Logs, files and other content of a website can contain
text that gives instructions to the model. Use --allow-writes only when you need it.
Refer to docs/mcp.md.
`

// mcpServer runs the MCP server on stdin and stdout until the AI tool closes stdin.
func (a *app) mcpServer(ctx context.Context, args []string) error {
	fs := flag.NewFlagSet("mcp", flag.ContinueOnError)
	fs.SetOutput(a.err)
	fs.Usage = func() { fmt.Fprint(a.err, mcpUsage) }
	allowWrites := fs.Bool("allow-writes", false, "also offer the tools that change data")
	tools := fs.String("tools", "", "offer only these tools, with commas between them")
	if err := fs.Parse(args); err != nil {
		if errors.Is(err, flag.ErrHelp) {
			return nil
		}
		return err
	}
	if fs.Arg(0) == "help" {
		fs.Usage()
		return nil
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("cf mcp has no argument %q; see cf mcp --help", fs.Arg(0))
	}
	var only []string
	if *tools != "" {
		only = strings.Split(*tools, ",")
	}
	if a.api == nil {
		s := loadSettings()
		if s.Panel == "" || s.Token == "" {
			return errors.New("give the panel address in CF_PANEL and an API token in CF_TOKEN, or sign in first: cf login --panel URL --email EMAIL")
		}
		if err := checkPanel(s.Panel); err != nil {
			return err
		}
		if s.Session {
			fmt.Fprintln(a.err, "cf mcp: this is the session of cf login, with all the scopes of your team role. Use an API token with only read scopes in CF_TOKEN: refer to docs/mcp.md.")
		}
		a.api = client.New(s.Panel, s.Token)
	}
	server, err := mcp.New(mcp.Options{API: a.api, Version: version, AllowWrites: *allowWrites, Tools: only, Log: a.err})
	if err != nil {
		return err
	}
	in := a.in
	if in == nil {
		in = os.Stdin
	}
	// The JSON on stdout must not change, so it goes to the raw output.
	if err := server.Serve(ctx, in, a.raw); err != nil && !errors.Is(err, context.Canceled) {
		return err
	}
	return nil
}
