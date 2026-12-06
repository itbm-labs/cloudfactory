package main

import (
	"context"
	"log/slog"
	"path/filepath"

	"github.com/itbm/cloudfactory/agent/internal/actions"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/config"
	"github.com/itbm/cloudfactory/agent/internal/edgehooks"
)

// edgeHooksDir is the directory of the secret of the purge tokens in the data directory. Only
// the worker can open it.
const edgeHooksDir = "edgehooks"

// startEdgeHooks answers the calls of the edge proxy on the private service address: the purges
// of the page cache (docs/edge.md#page-cache) and the access cookies of the panel-only websites
// (docs/edge.md#panel-users-only). Without the secret of the purge tokens, the agent writes no
// must-use plugin, and the websites cannot purge the page cache. The panel can purge it.
func startEdgeHooks(ctx context.Context, cfg config.Config, deps *actions.Deps) {
	hooks := &edgehooks.Server{Addr: caddy.HookAddress, Purge: deps.PurgeCache, Access: deps.WebsiteAccess}
	key, err := edgehooks.LoadKey(filepath.Join(cfg.DataDir, edgeHooksDir, "key"))
	if err != nil {
		slog.Error("the websites cannot purge the page cache", "err", err)
	} else {
		hooks.Key = key
		deps.CacheToken = func(websiteID string) string { return edgehooks.Token(key, websiteID) }
	}
	go hooks.Run(ctx)
}
