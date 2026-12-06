package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// PublishStaticCopy starts the job that makes the static copy of a WordPress site.
func (s *Service) PublishStaticCopy(_ context.Context, r *connect.Request[agentv1.PublishStaticCopyRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.PublishStaticCopy(r.Msg))
}

// PurgeWebsiteCache starts the job that removes the pages of a website from the page cache.
func (s *Service) PurgeWebsiteCache(_ context.Context, r *connect.Request[agentv1.PurgeWebsiteCacheRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.PurgeWebsiteCache(r.Msg))
}

// SetWebsiteEdge starts the job that changes the maintenance mode, the page of a stopped
// website and the page cache in the edge proxy (docs/edge.md).
func (s *Service) SetWebsiteEdge(_ context.Context, r *connect.Request[agentv1.SetWebsiteEdgeRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetWebsiteEdge(r.Msg))
}
